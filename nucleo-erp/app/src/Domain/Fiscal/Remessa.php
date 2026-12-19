<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Domain\Producao\Ordens;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * NF-e de remessa e retorno sem valor comercial (ICMS suspenso / não tributado no Simples):
 * - remessa para industrialização (tratamento térmico, nitretação, galvanoplastia) — 5901/6901, vinculada à OP;
 * - remessa para conserto ou reparo — 5915/6915, vinculada ao bem (máquina, dispositivo) ou à OP;
 * - retorno de material recebido para industrialização (5902/6902) ou conserto (5916/6916), referenciando a NF-e do cliente.
 * As remessas controlam o saldo a retornar por item (retornos registrados com a NF-e de retorno do terceiro).
 */
final class Remessa
{
    public const TIPOS = [
        'REMESSA_INDUSTRIALIZACAO' => [
            'rotulo' => 'Remessa para industrialização', 'exemplo' => 'tratamento térmico, nitretação, têmpera, galvanoplastia',
            'cfop' => ['5901', '6901'], 'natureza' => 'Remessa para industrializacao por encomenda', 'retorno' => false, 'vinculo' => 'ordem',
        ],
        'REMESSA_CONSERTO' => [
            'rotulo' => 'Remessa para conserto ou reparo', 'exemplo' => 'cabeçote, motor, dispositivo ou molde enviado para reparo',
            'cfop' => ['5915', '6915'], 'natureza' => 'Remessa para conserto ou reparo', 'retorno' => false, 'vinculo' => 'bem',
        ],
        'RETORNO_INDUSTRIALIZACAO' => [
            'rotulo' => 'Retorno de material recebido para industrialização', 'exemplo' => 'aço/inserto do cliente devolvido após a usinagem',
            'cfop' => ['5902', '6902'], 'natureza' => 'Retorno de mercadoria utilizada na industrializacao por encomenda', 'retorno' => true, 'vinculo' => 'ordem',
        ],
        'RETORNO_CONSERTO' => [
            'rotulo' => 'Retorno de molde/peça recebido para conserto', 'exemplo' => 'molde do cliente devolvido após a manutenção',
            'cfop' => ['5916', '6916'], 'natureza' => 'Retorno de mercadoria recebida para conserto ou reparo', 'retorno' => true, 'vinculo' => 'ordem',
        ],
    ];
    public const MAX_ITENS = 8;
    public const PRAZO_SUSPENSAO_DIAS = 180;

    /**
     * Prévia no mesmo formato da prévia de venda (para o Emissor).
     * @param array<string,mixed> $in tipo, destinatario_id, ordem_id, bem_id, retorno_previsto, chave_referenciada, itens[], opções da emissão
     * @return array<string,mixed>
     */
    public static function previa(array $in): array
    {
        $tipo = (string) ($in['tipo'] ?? '');
        $t = self::TIPOS[$tipo] ?? null;
        $e = [];
        if ($t === null) {
            throw ValidationException::one('tipo', 'Escolha o tipo de remessa ou retorno.');
        }
        $empresaId = Empresa::id();
        $emit = Configuracao::emitente($empresaId);
        $crt = (int) ($emit['crt'] ?? 0);
        $pend = [];
        $avisos = [];
        $cert = Previa::verificarEmitente($emit, $pend, $avisos);

        $destId = (int) ($in['destinatario_id'] ?? 0);
        $dest = $destId > 0 ? DB::one('SELECT * FROM parceiros WHERE id = ? AND ativo = 1', [$destId]) : null;
        if ($dest === null) {
            $e['destinatario_id'] = $t['retorno'] ? 'Escolha o cliente dono do material.' : 'Escolha para quem o material vai (ex.: a empresa de tratamento térmico).';
        }
        $destInfo = $dest ? Previa::destinatario($dest, $pend, $avisos) : null;
        $ufEmit = (string) ($emit['uf'] ?? '');
        $idDest = $destInfo !== null && $destInfo['uf'] !== '' && $destInfo['uf'] !== $ufEmit ? 2 : 1;
        $cfop = $t['cfop'][$idDest === 2 ? 1 : 0];

        $ordem = null;
        $ordemId = (int) ($in['ordem_id'] ?? 0);
        if ($ordemId > 0) {
            $ordem = Ordens::leitura($ordemId);
            if ($ordem === null) {
                $e['ordem_id'] = 'Ordem de produção não encontrada nesta empresa.';
            }
        }
        $bem = null;
        $bemId = (int) ($in['bem_id'] ?? 0);
        if ($bemId > 0) {
            $bem = DB::one('SELECT id, codigo, nome, numero_serie FROM bens WHERE id = ? AND empresa_id IN (?, ?)', [$bemId, Empresa::id(), Empresa::raiz()]);
            if ($bem === null) {
                $e['bem_id'] = 'Bem não encontrado no patrimônio.';
            }
        }
        if (!$t['retorno'] && $ordemId <= 0 && $bemId <= 0) {
            $e[$t['vinculo'] === 'bem' ? 'bem_id' : 'ordem_id'] = 'Vincule a remessa a uma ordem de produção ou a um bem do patrimônio, para controlar o retorno.';
        }

        $previsto = trim((string) ($in['retorno_previsto'] ?? ''));
        if (!$t['retorno']) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $previsto) || strtotime($previsto) === false) {
                $e['retorno_previsto'] = 'Informe a data prevista de retorno.';
            } elseif ($previsto < date('Y-m-d')) {
                $e['retorno_previsto'] = 'O retorno previsto não pode ser no passado.';
            } elseif (strtotime($previsto) > strtotime('+' . self::PRAZO_SUSPENSAO_DIAS . ' days')) {
                $avisos[] = ['texto' => 'Retorno previsto para mais de ' . self::PRAZO_SUSPENSAO_DIAS . ' dias: na maioria das UFs a suspensão do ICMS vale por 180 dias (prorrogáveis). Confirme com o contador.'];
            }
        } else {
            $previsto = '';
        }

        $refs = [];
        $chaveRef = Texto::digitos((string) ($in['chave_referenciada'] ?? ''));
        if ($t['retorno']) {
            if (!Chave::valida($chaveRef)) {
                $e['chave_referenciada'] = 'Informe a chave de acesso (44 dígitos) da NF-e com que o cliente enviou o material.';
            } else {
                $refs[] = $chaveRef;
            }
        } elseif ($chaveRef !== '') {
            $e['chave_referenciada'] = 'Remessa não referencia outra nota.';
        }

        // Itens (sem valor comercial: o valor serve de base para o seguro e para a suspensão)
        $itens = [];
        $linhas = is_array($in['itens'] ?? null) ? array_slice(array_values($in['itens']), 0, self::MAX_ITENS) : [];
        $grupo = ['icms_cst' => in_array($crt, [1, 4], true) ? '400' : '50', 'pis_cst' => '49', 'cofins_cst' => '49'];
        foreach ($linhas as $i => $l) {
            if (!is_array($l)) {
                continue;
            }
            $desc = Texto::limpar((string) ($l['descricao'] ?? ''), 120);
            $qTxt = trim((string) ($l['quantidade'] ?? ''));
            if ($desc === '' && $qTxt === '') {
                continue;
            }
            $k = "itens.$i";
            $qtd = Dec::parse($qTxt, 3);
            $unit = Dec::parse(trim((string) ($l['valor_unitario'] ?? '')), 2);
            $ncm = Texto::digitos((string) ($l['ncm'] ?? ''));
            $un = strtoupper(Texto::limpar((string) ($l['unidade'] ?? 'UN'), 6)) ?: 'UN';
            if ($desc === '') {
                $e["$k.descricao"] = 'Descreva o item (ex.: Molde 2 cavidades tampa 38 mm - placa porta-cavidade).';
            }
            if ($qtd === null || $qtd <= 0) {
                $e["$k.quantidade"] = 'Quantidade maior que zero.';
            }
            if ($unit === null || $unit <= 0) {
                $e["$k.valor_unitario"] = 'Informe o valor unitário (custo ou valor de mercado; a nota não cobra nada).';
            }
            if (!preg_match('/^\d{8}$/', $ncm)) {
                $e["$k.ncm"] = 'NCM com 8 dígitos (ex.: 8480.71.00 molde, 7326.90.90 peça de aço).';
            }
            if (isset($e["$k.descricao"]) || isset($e["$k.quantidade"]) || isset($e["$k.valor_unitario"]) || isset($e["$k.ncm"])) {
                continue;
            }
            $vProd = Dec::lineTotal((int) $qtd, (int) $unit);
            $trib = Tributos::item($grupo, $crt, $vProd, 0, 0, 0, (int) ($l['origem'] ?? 0));
            $codigo = Texto::limpar((string) ($l['codigo'] ?? ''), 60) ?: sprintf('REM-%02d', $i + 1);
            $itens[] = [
                'produto_id' => ((int) ($l['produto_id'] ?? 0)) ?: null, 'grupo' => 'Remessa/retorno', 'cProd' => $codigo, 'cEAN' => 'SEM GTIN', 'xProd' => $desc,
                'NCM' => $ncm, 'CEST' => '', 'CFOP' => $cfop, 'uCom' => $un, 'uTrib' => '', 'fatorTrib' => 1_000_000, 'qCom' => (int) $qtd, 'vUnCom' => (int) $unit,
                'vProd' => $vProd, 'vDesc' => 0, 'vFrete' => 0, 'vOutro' => 0, 'icms' => $trib['icms'], 'pis' => $trib['pis'], 'cofins' => $trib['cofins'], 'ipi' => null,
                'xPed' => '', 'nItemPed' => null, 'infAdProd' => '', 'total' => $vProd,
            ];
        }
        if (!$itens && !array_filter(array_keys($e), static fn (string $k): bool => str_starts_with($k, 'itens.'))) {
            $e['itens'] = 'Inclua ao menos um item.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }

        $totais = MontadorNfe::totais($itens);
        $o = $in;
        $consumidor = ($destInfo['indIEDest'] ?? 9) === 9 ? 1 : 0;
        $mod = isset($o['modalidade_frete']) && isset(Tabelas::MODALIDADE_FRETE[(int) $o['modalidade_frete']]) ? (int) $o['modalidade_frete'] : 0;
        $vinculo = $ordem ? 'OP nº ' . $ordem['numero'] . ($ordem['descricao'] ? ' (' . $ordem['descricao'] . ')' : '') : ($bem ? 'bem ' . $bem['codigo'] . ' - ' . $bem['nome'] : '');
        $infPadrao = trim(implode(' ', array_filter([
            $t['rotulo'] . ($vinculo !== '' ? ' vinculada a ' . $vinculo : '') . '.',
            $previsto !== '' ? 'Retorno previsto até ' . date('d/m/Y', (int) strtotime($previsto)) . '.' : null,
            $refs ? 'Referente à NF-e de remessa ' . Chave::formatar($refs[0]) . '.' : null,
            'Operação sem valor comercial.',
            trim(Settings::get('fiscal_info_remessa')) ?: null,
        ])));
        $transportadora = null;
        $trId = (int) ($o['transportadora_id'] ?? 0);
        if ($trId > 0) {
            $transportadora = DB::one('SELECT * FROM parceiros WHERE id = ? AND transportadora = 1 AND ativo = 1', [$trId]);
        }
        $natureza = Texto::limpar((string) ($o['natureza_operacao'] ?? ''), 60) ?: $t['natureza'];
        $pesoB = Dec::parse((string) ($o['peso_bruto'] ?? ''), 3) ?? 0;
        $pesoL = Dec::parse((string) ($o['peso_liquido'] ?? ''), 3) ?? 0;

        return [
            'tipo' => $tipo, 'operacao' => $t, 'emitente' => $emit, 'crt' => $crt, 'destinatario' => $dest, 'dest' => $destInfo, 'certificado' => $cert,
            'ambiente' => Configuracao::ambiente(), 'serie' => Configuracao::serie(), 'proximo' => Configuracao::proximoNumero($empresaId),
            'transporte' => Configuracao::transporte(), 'existente' => null, 'id_dest' => $idDest, 'ind_pres' => 9,
            'itens' => $itens, 'servicos' => [], 'valor_servicos' => 0, 'totais' => $totais,
            'pagamentos' => ['pag' => [['indPag' => 0, 'tPag' => '90', 'xPag' => '', 'vPag' => 0, 'rotulo' => 'Sem pagamento', 'parcelas' => []]], 'cobr' => null, 'avisos' => []],
            'opcoes' => [
                'natureza_operacao' => $natureza, 'consumidor_final' => $consumidor, 'modalidade_frete' => $mod, 'transportadora_id' => $transportadora ? $trId : null,
                'volumes' => max(0, (int) ($o['volumes'] ?? 1)), 'especie' => Texto::limpar((string) ($o['especie'] ?? 'VOLUME'), 60), 'peso_bruto' => $pesoB, 'peso_liquido' => $pesoL,
                'informacoes_complementares' => trim((string) ($o['informacoes_complementares'] ?? '')) ?: $infPadrao,
            ],
            'transportadora' => $transportadora, 'pendencias' => $pend, 'avisos' => $avisos,
            'tpNF' => 1, 'finNFe' => 1, 'refs' => $refs, 'ordem' => $ordem, 'bem' => $bem,
            'colunas' => ['operacao' => $tipo, 'ordem_id' => $ordem['id'] ?? null, 'bem_id' => $bem['id'] ?? null, 'retorno_previsto' => $previsto ?: null,
                'chave_referenciada' => $refs[0] ?? null],
        ];
    }

    /** @param array<string,mixed> $in @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string} */
    public static function emitir(array $in): array
    {
        $p = self::previa($in);
        return Emissor::emitirPrevia($p, null, $p['colunas']);
    }

    /**
     * Reconstrói a prévia de uma remessa/retorno já gravada (reemissão após rejeição).
     * @param array<string,mixed> $n
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    public static function previaDaNota(array $n, array $op): array
    {
        $itens = [];
        foreach (DB::all('SELECT * FROM nfes_itens WHERE nfe_id = ? ORDER BY numero_item', [(int) $n['id']]) as $it) {
            $itens[] = ['produto_id' => $it['produto_id'], 'codigo' => $it['codigo'], 'descricao' => $it['descricao'], 'ncm' => $it['ncm'], 'unidade' => $it['unidade'],
                'quantidade' => $it['quantidade'], 'valor_unitario' => Dec::fromScaled(Dec::toScaled((string) $it['valor_unitario'], 2), 2), 'origem' => $it['origem']];
        }
        $p = self::previa($op + [
            'tipo' => $n['operacao'], 'destinatario_id' => $n['destinatario_id'], 'ordem_id' => $n['ordem_id'], 'bem_id' => $n['bem_id'],
            'retorno_previsto' => $n['retorno_previsto'] && $n['retorno_previsto'] >= date('Y-m-d') ? $n['retorno_previsto'] : date('Y-m-d', strtotime('+30 days')),
            'chave_referenciada' => $n['chave_referenciada'], 'itens' => $itens, 'transportadora_id' => $n['transportadora_id'],
            'modalidade_frete' => $n['modalidade_frete'], 'informacoes_complementares' => $n['informacoes_complementares'],
        ]);
        return $p;
    }

    /**
     * Saldo a retornar por item de uma remessa.
     * @return list<array{item_id:int,descricao:string,unidade:string,enviado:int,retornado:int,saldo:int}>
     */
    public static function saldo(int $nfeId): array
    {
        $out = [];
        foreach (DB::all('SELECT i.id, i.descricao, i.unidade, i.quantidade, COALESCE(SUM(r.quantidade), 0) AS retornado
                FROM nfes_itens i LEFT JOIN nfes_retornos r ON r.nfe_item_id = i.id WHERE i.nfe_id = ? GROUP BY i.id ORDER BY i.numero_item', [$nfeId]) as $r) {
            $env = Dec::milli((string) $r['quantidade']);
            $ret = Dec::milli((string) $r['retornado']);
            $out[] = ['item_id' => (int) $r['id'], 'descricao' => (string) $r['descricao'], 'unidade' => (string) $r['unidade'], 'enviado' => $env, 'retornado' => $ret, 'saldo' => $env - $ret];
        }
        return $out;
    }

    /**
     * Registra o retorno (total ou parcial) do material enviado, com a NF-e de retorno emitida pelo terceiro.
     * @param array<string,mixed> $in data_retorno, chave_nfe_retorno, numero_nfe_retorno, observacao, quantidades[item_id]
     */
    public static function registrarRetorno(int $nfeId, array $in): int
    {
        if (!Auth::sistema() && !Auth::can('fiscal.emitir')) {
            throw new HttpException(403, 'Seu perfil não pode registrar retornos.');
        }
        $n = Emissor::nota($nfeId);
        if (!in_array($n['operacao'], ['REMESSA_INDUSTRIALIZACAO', 'REMESSA_CONSERTO'], true)) {
            throw new HttpException(409, 'Só remessas têm retorno a registrar.');
        }
        if ($n['status'] !== 'AUTORIZADA') {
            throw new HttpException(409, 'A remessa precisa estar autorizada para registrar o retorno.');
        }
        $e = [];
        $data = trim((string) ($in['data_retorno'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || $data > date('Y-m-d')) {
            $e['data_retorno'] = 'Data de chegada do material (hoje ou antes).';
        } elseif ($data < substr((string) $n['data_emissao'], 0, 10)) {
            $e['data_retorno'] = 'O retorno não pode ser anterior à remessa (' . date('d/m/Y', (int) strtotime((string) $n['data_emissao'])) . ').';
        }
        $chave = Texto::digitos((string) ($in['chave_nfe_retorno'] ?? ''));
        if ($chave !== '' && !Chave::valida($chave)) {
            $e['chave_nfe_retorno'] = 'Chave de acesso inválida (44 dígitos com o dígito verificador correto).';
        }
        $numero = mb_substr(trim((string) ($in['numero_nfe_retorno'] ?? '')), 0, 20);
        if ($chave === '' && $numero === '') {
            $e['chave_nfe_retorno'] = 'Informe a chave (ou ao menos o número) da NF-e de retorno emitida pelo fornecedor.';
        }
        $qtds = is_array($in['quantidades'] ?? null) ? $in['quantidades'] : [];
        $saldos = [];
        foreach (self::saldo($nfeId) as $s) {
            $saldos[$s['item_id']] = $s;
        }
        $linhas = [];
        foreach ($qtds as $itemId => $q) {
            $q = trim((string) $q);
            if ($q === '') {
                continue;
            }
            $itemId = (int) $itemId;
            $m = Dec::parse($q, 3);
            if (!isset($saldos[$itemId])) {
                continue;
            }
            if ($m === null || $m <= 0) {
                $e["quantidades.$itemId"] = 'Quantidade inválida.';
            } elseif ($m > $saldos[$itemId]['saldo']) {
                $e["quantidades.$itemId"] = 'Maior que o saldo a retornar (' . qty($saldos[$itemId]['saldo']) . ' ' . $saldos[$itemId]['unidade'] . ').';
            } else {
                $linhas[$itemId] = $m;
            }
        }
        if (!$linhas && !$e) {
            $e['quantidades'] = 'Informe a quantidade que voltou de ao menos um item.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        $obs = mb_substr(trim((string) ($in['observacao'] ?? '')), 0, 500);
        return DB::tx(static function () use ($n, $linhas, $data, $chave, $numero, $obs): int {
            DB::one('SELECT id FROM nfes WHERE id = ? FOR UPDATE', [(int) $n['id']]);
            $id = 0;
            foreach ($linhas as $itemId => $m) {
                $id = DB::insert('nfes_retornos', [
                    'empresa_id' => (int) $n['empresa_id'], 'nfe_id' => (int) $n['id'], 'nfe_item_id' => $itemId, 'data_retorno' => $data, 'quantidade' => Dec::qty($m),
                    'chave_nfe_retorno' => $chave ?: null, 'numero_nfe_retorno' => $numero ?: null, 'observacao' => $obs ?: null, 'criado_por' => Auth::id(),
                ]);
            }
            $restante = array_sum(array_column(self::saldo((int) $n['id']), 'saldo'));
            Audit::record('nfes', (int) $n['id'], 'RETORNO', null, ['data' => $data, 'nfe_retorno' => $chave ?: $numero, 'itens' => count($linhas),
                'saldo_restante' => Dec::qty($restante)], $obs ?: null, (int) $n['empresa_id']);
            return $id;
        });
    }
}
