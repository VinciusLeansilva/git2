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
 * Retorno que referencia uma remessa PRÓPRIA (o terceiro não emitiu nota de volta) vira NF-e de entrada 1902/2902 ou 1916/2916:
 * a chave tem de existir no sistema, ser uma remessa autorizada do mesmo tipo, e cada item fica limitado ao saldo a retornar
 * (quantidade) e ao valor unitário da remessa; a autorização baixa o saldo e o cancelamento estorna a baixa.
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
            'remessa' => 'REMESSA_INDUSTRIALIZACAO', 'cfop_entrada' => ['1902', '2902'], 'natureza_entrada' => 'Retorno de mercadoria remetida para industrializacao',
        ],
        'RETORNO_CONSERTO' => [
            'rotulo' => 'Retorno de molde/peça recebido para conserto', 'exemplo' => 'molde do cliente devolvido após a manutenção',
            'cfop' => ['5916', '6916'], 'natureza' => 'Retorno de mercadoria recebida para conserto ou reparo', 'retorno' => true, 'vinculo' => 'ordem',
            'remessa' => 'REMESSA_CONSERTO', 'cfop_entrada' => ['1916', '2916'], 'natureza_entrada' => 'Retorno de mercadoria remetida para conserto ou reparo',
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
            throw Campo::erro('tipo', 'Escolha o tipo de remessa ou retorno.');
        }
        $empresaId = Empresa::id();
        $emit = Configuracao::emitente($empresaId);
        $crt = (int) ($emit['crt'] ?? 0);
        $pend = [];
        $avisos = [];
        $cert = Previa::verificarEmitente($emit, $pend, $avisos);

        // Chave referenciada (retornos): nota de terceiro só confere o DV; nota do próprio CNPJ tem de ser uma remessa nossa com saldo.
        $refs = [];
        $remessa = null;
        $disponivel = [];
        $chaveRef = Texto::digitos((string) ($in['chave_referenciada'] ?? ''));
        if ($t['retorno']) {
            if (!Chave::valida($chaveRef)) {
                $e['chave_referenciada'] = 'Informe a chave de acesso (44 dígitos) da NF-e com que o material foi enviado — confira o dígito verificador.';
            } else {
                $refs[] = $chaveRef;
                if (Chave::partes($chaveRef)['cnpj'] === Texto::digitos((string) ($emit['cnpj'] ?? ''))) {
                    $remessa = self::remessaPropria($chaveRef, $t, (int) ($in['nfe_atual'] ?? 0), $e, $disponivel);
                } else {
                    $avisos[] = ['texto' => 'Chave de NF-e de terceiro (CNPJ ' . doc_fmt(Chave::partes($chaveRef)['cnpj']) . '): o sistema confere só o dígito verificador. Confira na consulta pública da SEFAZ se a nota existe e se as quantidades batem.'];
                }
            }
        } elseif ($chaveRef !== '') {
            $e['chave_referenciada'] = 'Remessa não referencia outra nota.';
        }
        $entrada = $remessa !== null;

        $destId = (int) ($in['destinatario_id'] ?? 0);
        if ($entrada && $destId <= 0) {
            $destId = (int) $remessa['destinatario_id'];
        } elseif ($entrada && $destId !== (int) $remessa['destinatario_id']) {
            $e['destinatario_id'] = 'O material volta de quem o recebeu na remessa nº ' . (int) $remessa['numero'] . ': escolha o mesmo destinatário dela.';
        }
        $dest = $destId > 0 ? DB::one('SELECT * FROM parceiros WHERE id = ? AND ativo = 1', [$destId]) : null;
        if ($dest === null) {
            $e['destinatario_id'] = $t['retorno'] ? 'Escolha o cliente dono do material.' : 'Escolha para quem o material vai (ex.: a empresa de tratamento térmico).';
        }
        $destInfo = $dest ? Previa::destinatario($dest, $pend, $avisos) : null;
        $ufEmit = (string) ($emit['uf'] ?? '');
        $idDest = $destInfo !== null && $destInfo['uf'] !== '' && $destInfo['uf'] !== $ufEmit ? 2 : 1;
        $cfop = ($entrada ? $t['cfop_entrada'] : $t['cfop'])[$idDest === 2 ? 1 : 0];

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

        // Itens (sem valor comercial: o valor serve de base para o seguro e para a suspensão)
        $itens = [];
        $linhas = is_array($in['itens'] ?? null) ? array_slice(array_values($in['itens']), 0, self::MAX_ITENS) : [];
        if ($entrada) {
            $linhas = self::linhasDaRemessa($linhas, $disponivel, $e);
        }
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
                'xPed' => '', 'nItemPed' => null, 'infAdProd' => '', 'total' => $vProd, 'remessa_item_id' => isset($l['remessa_item_id']) ? (int) $l['remessa_item_id'] : null,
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
            $entrada ? 'Retorno do material da NF-e própria nº ' . (int) $remessa['numero'] . ' (o destinatário não emitiu nota de retorno).' : null,
            $refs ? 'Referente à NF-e de remessa ' . Chave::formatar($refs[0]) . '.' : null,
            'Operação sem valor comercial.',
            trim(Settings::get('fiscal_info_remessa')) ?: null,
        ])));
        $transportadora = null;
        $trId = (int) ($o['transportadora_id'] ?? 0);
        if ($trId > 0) {
            $transportadora = DB::one('SELECT * FROM parceiros WHERE id = ? AND transportadora = 1 AND ativo = 1', [$trId]);
        }
        $natPadrao = $entrada ? $t['natureza_entrada'] : $t['natureza'];
        $natInformada = Texto::limpar((string) ($o['natureza_operacao'] ?? ''), 60);
        // Natureza padrão de outro tipo (ex.: o formulário veio com a de saída) é trocada pela correta.
        $natureza = $natInformada !== '' && !in_array($natInformada, array_merge(array_column(self::TIPOS, 'natureza'), array_filter(array_column(self::TIPOS, 'natureza_entrada'))), true)
            ? $natInformada : $natPadrao;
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
            'tpNF' => $entrada ? 0 : 1, 'finNFe' => 1, 'refs' => $refs, 'ordem' => $ordem, 'bem' => $bem, 'remessa' => $remessa,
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
            $itens[] = ['remessa_item_id' => $it['remessa_item_id'], 'produto_id' => $it['produto_id'], 'codigo' => $it['codigo'], 'descricao' => $it['descricao'], 'ncm' => $it['ncm'], 'unidade' => $it['unidade'],
                'quantidade' => str_replace('.', ',', (string) $it['quantidade']), 'valor_unitario' => str_replace('.', ',', Dec::fromScaled(Dec::toScaled((string) $it['valor_unitario'], 2), 2)), 'origem' => $it['origem']];
        }
        $p = self::previa($op + [
            'tipo' => $n['operacao'], 'destinatario_id' => $n['destinatario_id'], 'ordem_id' => $n['ordem_id'], 'bem_id' => $n['bem_id'],
            'retorno_previsto' => $n['retorno_previsto'] && $n['retorno_previsto'] >= date('Y-m-d') ? $n['retorno_previsto'] : date('Y-m-d', strtotime('+30 days')),
            'chave_referenciada' => $n['chave_referenciada'], 'itens' => $itens, 'transportadora_id' => $n['transportadora_id'],
            'modalidade_frete' => $n['modalidade_frete'], 'informacoes_complementares' => $n['informacoes_complementares'], 'nfe_atual' => (int) $n['id'],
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

    /**
     * Remessa própria referenciada por um retorno: precisa existir, ser do tipo certo, estar autorizada e ter saldo.
     * @param array<string,mixed> $t tipo do retorno
     * @param array<string,string> $e erros (por referência)
     * @param array<int,array<string,mixed>> $disponivel itens da remessa com o saldo disponível (por referência)
     * @return ?array<string,mixed>
     */
    private static function remessaPropria(string $chave, array $t, int $nfeAtual, array &$e, array &$disponivel): ?array
    {
        $r = DB::one('SELECT * FROM nfes WHERE chave = ? AND empresa_id = ?', [$chave, Empresa::id()]);
        if ($r === null) {
            $e['chave_referenciada'] = 'Esta chave é do seu CNPJ, mas não há NF-e com ela no sistema. Copie a chave da ficha da remessa (Notas fiscais › Remessas e retornos).';
            return null;
        }
        $qual = 'A NF-e nº ' . (int) $r['numero'];
        if ($r['operacao'] !== $t['remessa']) {
            $e['chave_referenciada'] = $qual . ' não é uma ' . mb_strtolower(self::TIPOS[$t['remessa']]['rotulo']) . '. Escolha a remessa certa ou o outro tipo de retorno.';
            return null;
        }
        if ($r['status'] !== 'AUTORIZADA') {
            $e['chave_referenciada'] = $qual . ' não está autorizada (' . Emissor::rotulo((string) $r['status']) . '): não há o que retornar.';
            return null;
        }
        $pendente = [];
        foreach (DB::all("SELECT ni.remessa_item_id, SUM(ni.quantidade) AS q FROM nfes_itens ni JOIN nfes n ON n.id = ni.nfe_id
                WHERE ni.remessa_item_id IN (SELECT id FROM nfes_itens WHERE nfe_id = ?) AND n.status IN ('RASCUNHO','ASSINADA','ENVIADA') AND n.id <> ?
                GROUP BY ni.remessa_item_id", [(int) $r['id'], $nfeAtual]) as $p) {
            $pendente[(int) $p['remessa_item_id']] = Dec::milli((string) $p['q']);
        }
        $itens = [];
        foreach (DB::all('SELECT * FROM nfes_itens WHERE nfe_id = ? ORDER BY numero_item', [(int) $r['id']]) as $it) {
            $itens[(int) $it['id']] = $it;
        }
        foreach (self::saldo((int) $r['id']) as $s) {
            $livre = $s['saldo'] - ($pendente[$s['item_id']] ?? 0);
            if ($livre > 0) {
                $disponivel[$s['item_id']] = $itens[$s['item_id']] + ['livre' => $livre];
            }
        }
        if (!$disponivel) {
            $e['chave_referenciada'] = $qual . ' não tem saldo a retornar: todo o material já voltou' . ($pendente ? ' ou está em outra nota de retorno ainda não autorizada' : '') . '.';
            return null;
        }
        return $r;
    }

    /**
     * Linhas do retorno de remessa própria: cada uma aponta para um item da remessa (pelo id, código ou descrição); descrição, NCM,
     * unidade e valor unitário vêm da remessa; a quantidade fica limitada ao saldo. Sem linhas, retorna todo o saldo.
     * @param list<mixed> $linhas
     * @param array<int,array<string,mixed>> $disponivel
     * @param array<string,string> $e
     * @return list<array<string,mixed>>
     */
    private static function linhasDaRemessa(array $linhas, array $disponivel, array &$e): array
    {
        $preenchidas = array_filter($linhas, static fn (mixed $l): bool => is_array($l)
            && (trim((string) ($l['descricao'] ?? '')) !== '' || trim((string) ($l['quantidade'] ?? '')) !== '' || (int) ($l['remessa_item_id'] ?? 0) > 0));
        if (!$preenchidas) {
            $linhas = array_map(static fn (array $it): array => ['remessa_item_id' => $it['id'], 'quantidade' => str_replace('.', ',', Dec::qty($it['livre']))], array_values($disponivel));
            $preenchidas = $linhas;
        }
        $norm = static fn (string $x): string => mb_strtolower(Texto::limpar($x, 120));
        $usado = [];
        $out = [];
        foreach ($linhas as $i => $l) {
            if (!isset($preenchidas[$i])) {
                $out[$i] = [];
                continue;
            }
            $alvo = null;
            $rid = (int) ($l['remessa_item_id'] ?? 0);
            foreach ($disponivel as $id => $it) {
                if ($rid > 0 ? $id === $rid : (($l['codigo'] ?? '') !== '' && $norm((string) $l['codigo']) === $norm((string) $it['codigo']))
                    || $norm((string) ($l['descricao'] ?? '')) === $norm((string) $it['descricao'])) {
                    $alvo = $it;
                    break;
                }
            }
            if ($alvo === null) {
                $e["itens.$i.descricao"] = 'Este item não está na remessa (ou já voltou todo). Itens com saldo: '
                    . implode('; ', array_map(static fn (array $it): string => $it['descricao'] . ' (' . qty($it['livre']) . ' ' . $it['unidade'] . ')', $disponivel)) . '.';
                $out[$i] = [];
                continue;
            }
            $id = (int) $alvo['id'];
            $vUn = Dec::toScaled((string) $alvo['valor_unitario'], 2);
            $qtd = Dec::parse(trim((string) ($l['quantidade'] ?? '')), 3);
            $livre = (int) $alvo['livre'] - ($usado[$id] ?? 0);
            if ($qtd !== null && $qtd > $livre) {
                $e["itens.$i.quantidade"] = 'Maior que o saldo a retornar da remessa: ' . qty($livre) . ' ' . $alvo['unidade'] . '.';
            }
            $unTxt = trim((string) ($l['valor_unitario'] ?? ''));
            $un = $unTxt === '' ? $vUn : Dec::parse($unTxt, 2);
            if ($un !== null && $un !== $vUn) {
                $e["itens.$i.valor_unitario"] = 'Use o valor unitário da remessa: R$ ' . money(Dec::money($vUn), false) . ' (o retorno não pode valer mais nem menos do que saiu).';
            }
            $usado[$id] = ($usado[$id] ?? 0) + max(0, (int) $qtd);
            $out[$i] = ['remessa_item_id' => $id, 'produto_id' => $alvo['produto_id'], 'codigo' => $alvo['codigo'], 'descricao' => $alvo['descricao'], 'ncm' => $alvo['ncm'],
                'unidade' => $alvo['unidade'], 'quantidade' => trim((string) ($l['quantidade'] ?? '')), 'valor_unitario' => str_replace('.', ',', Dec::money($vUn)), 'origem' => $alvo['origem']];
        }
        return $out;
    }

    /** Autorização de retorno próprio (entrada): baixa o saldo da remessa. Chamado dentro da transação do Emissor. @param array<string,mixed> $n */
    public static function baixarPorRetorno(array $n): void
    {
        if (!str_starts_with((string) ($n['operacao'] ?? ''), 'RETORNO_')) {
            return;
        }
        $itens = DB::all('SELECT ni.remessa_item_id, ni.quantidade, r.nfe_id AS remessa_id FROM nfes_itens ni JOIN nfes_itens r ON r.id = ni.remessa_item_id
            WHERE ni.nfe_id = ? AND ni.remessa_item_id IS NOT NULL', [(int) $n['id']]);
        foreach ($itens as $it) {
            DB::insert('nfes_retornos', [
                'empresa_id' => (int) $n['empresa_id'], 'nfe_id' => (int) $it['remessa_id'], 'nfe_item_id' => (int) $it['remessa_item_id'], 'retorno_nfe_id' => (int) $n['id'],
                'data_retorno' => date('Y-m-d'), 'quantidade' => $it['quantidade'], 'chave_nfe_retorno' => $n['chave'], 'numero_nfe_retorno' => (string) $n['numero'],
                'observacao' => 'Baixa automática pela NF-e de entrada própria nº ' . (int) $n['numero'] . '.', 'criado_por' => Auth::id(),
            ]);
        }
        foreach (array_unique(array_column($itens, 'remessa_id')) as $rid) {
            Audit::record('nfes', (int) $rid, 'RETORNO', null, ['nfe_retorno' => $n['chave'], 'automatico' => true], null, (int) $n['empresa_id']);
        }
    }

    /** Cancelamento do retorno próprio: estorna a baixa do saldo da remessa. @param array<string,mixed> $n */
    public static function estornarRetorno(array $n): void
    {
        $rems = DB::all('SELECT DISTINCT nfe_id FROM nfes_retornos WHERE retorno_nfe_id = ?', [(int) $n['id']]);
        if (!$rems) {
            return;
        }
        DB::exec('DELETE FROM nfes_retornos WHERE retorno_nfe_id = ?', [(int) $n['id']]);
        foreach ($rems as $r) {
            Audit::record('nfes', (int) $r['nfe_id'], 'ESTORNAR_RETORNO', ['nfe_retorno' => $n['chave']], null, 'NF-e de retorno cancelada', (int) $n['empresa_id']);
        }
    }
}
