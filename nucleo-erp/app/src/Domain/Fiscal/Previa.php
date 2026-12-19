<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\Validator;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Pré-visualização da NF-e de uma venda faturada: reúne emitente, destinatário, itens com NCM/CFOP/CSOSN do
 * grupo tributário, rateio de desconto/frete, tributos, totais, pagamentos e transporte, e lista as pendências
 * que bloqueiam a emissão (com o link para corrigir) e os avisos que não bloqueiam.
 * Serviços (usinagem por hora, manutenção de molde, projeto) ficam fora da NF-e de produtos (vão na NFS-e).
 */
final class Previa
{
    public const ATIVAS = ['RASCUNHO', 'ASSINADA', 'ENVIADA', 'AUTORIZADA', 'REJEITADA'];

    /** Conversões de CFOP para venda interestadual a não contribuinte do ICMS. */
    private const CFOP_NAO_CONTRIBUINTE = ['6101' => '6107', '6102' => '6108'];

    /**
     * @param array<string,mixed> $op opções da tela (natureza_operacao, consumidor_final, modalidade_frete, transportadora_id,
     *   volumes, especie, peso_bruto, peso_liquido, informacoes_complementares)
     * @param array<string,mixed>|null $nota nota existente (reemissão): suas opções valem quando a tela não manda outras
     * @return array<string,mixed>
     */
    public static function montar(int $vendaId, array $op = [], ?array $nota = null): array
    {
        $venda = DB::one('SELECT * FROM vendas WHERE id = ? AND empresa_id = ?', [$vendaId, Empresa::id()]);
        if (!$venda) {
            throw new HttpException(404, 'Venda não encontrada nesta empresa.');
        }
        $empresaId = (int) $venda['empresa_id'];
        $emit = Configuracao::emitente($empresaId);
        $crt = (int) ($emit['crt'] ?? 0);
        $ambiente = Configuracao::ambiente();
        $pend = [];
        $avisos = [];
        $linkVenda = '/vendas/' . $vendaId;

        if (!in_array($venda['status'], ['FATURADO', 'ENTREGUE'], true)) {
            $pend[] = ['texto' => 'A venda nº ' . $venda['numero'] . ' ainda não foi faturada. A NF-e sai da venda faturada.', 'link' => $linkVenda, 'acao' => 'Abrir a venda'];
        }
        $existente = DB::one("SELECT * FROM nfes WHERE venda_id = ? AND operacao = 'VENDA' AND status IN (" . DB::in(self::ATIVAS) . ') ORDER BY id DESC LIMIT 1', array_merge([$vendaId], self::ATIVAS));

        $cert = self::verificarEmitente($emit, $pend, $avisos);

        // Destinatário
        $dest = $venda['cliente_id'] ? DB::one('SELECT * FROM parceiros WHERE id = ?', [(int) $venda['cliente_id']]) : null;
        $destInfo = null;
        $ufEmit = (string) ($emit['uf'] ?? '');
        if ($dest === null) {
            $pend[] = ['texto' => 'Venda sem cliente cadastrado: a NF-e modelo 55 exige destinatário com CNPJ/CPF e endereço.', 'link' => $linkVenda, 'acao' => 'Abrir a venda'];
        } else {
            $destInfo = self::destinatario($dest, $pend, $avisos);
        }
        $idDest = $destInfo !== null && $ufEmit !== '' && $destInfo['uf'] !== '' && $destInfo['uf'] !== $ufEmit ? 2 : 1;
        $indIE = $destInfo['indIEDest'] ?? 9;

        // Itens: rateio do desconto geral (todos os itens) e do frete/outras despesas (só mercadorias)
        $linhas = DB::all(
            'SELECT vi.*, p.tipo AS produto_tipo, p.codigo, p.gtin, p.ncm, p.cest, p.origem, p.peso_bruto_kg, p.peso_liquido_kg, p.grupo_tributario_id, p.unidade_tributavel, p.fator_tributavel,
                    gt.nome AS gt_nome, gt.icms_cst, gt.icms_aliquota, gt.icms_reducao_bc, gt.pis_cst, gt.pis_aliquota, gt.cofins_cst, gt.cofins_aliquota,
                    gt.ipi_cst, gt.ipi_enquadramento, gt.ipi_aliquota, gt.cfop_interno, gt.cfop_interestadual
             FROM vendas_itens vi JOIN produtos p ON p.id = vi.produto_id LEFT JOIN grupos_tributarios gt ON gt.id = p.grupo_tributario_id
             WHERE vi.venda_id = ? ORDER BY vi.ordem, vi.id',
            [$vendaId]
        );
        $liq = array_map(static fn (array $l): int => Dec::cents((string) $l['total']), $linhas);
        $descGeral = Dec::cents((string) $venda['desconto']);
        $partesDesc = $descGeral > 0 && array_sum($liq) > 0 ? Dec::allocate($descGeral, $liq) : array_fill(0, count($linhas), 0);
        $prodIdx = array_keys(array_filter($linhas, static fn (array $l): bool => $l['produto_tipo'] !== 'SERVICO'));
        $pesosProd = array_map(static fn (int $i): int => max(0, $liq[$i] - $partesDesc[$i]), $prodIdx);
        $rateia = static function (int $valor) use ($prodIdx, $pesosProd): array {
            if ($valor <= 0 || !$prodIdx) {
                return [];
            }
            $partes = array_sum($pesosProd) > 0 ? Dec::allocate($valor, $pesosProd) : Dec::allocate($valor, array_fill(0, count($prodIdx), 1));
            return array_combine($prodIdx, array_values($partes));
        };
        $fretes = $rateia(Dec::cents((string) $venda['frete']));
        $outros = $rateia(Dec::cents((string) $venda['outras_despesas']));

        $itens = [];
        $servicos = [];
        $valorServicos = 0;
        $pesoB = 0;
        $pesoL = 0;
        $ajustouCfop = false;
        $semGrupo = [];
        foreach ($linhas as $i => $l) {
            if ($l['produto_tipo'] === 'SERVICO') {
                $v = $liq[$i] - $partesDesc[$i];
                $valorServicos += $v;
                $servicos[] = ['codigo' => $l['codigo'], 'descricao' => $l['descricao'], 'quantidade' => Dec::milli((string) $l['quantidade']), 'unidade' => $l['unidade'], 'total' => $v];
                continue;
            }
            $qtd = Dec::milli((string) $l['quantidade']);
            $unit = Dec::cents((string) $l['preco_unitario']);
            $vProd = Dec::lineTotal($qtd, $unit);
            $vDesc = max(0, $vProd - $liq[$i]) + $partesDesc[$i];
            $vFrete = $fretes[$i] ?? 0;
            $vOutro = $outros[$i] ?? 0;
            $grupo = $l['grupo_tributario_id'] ? $l : null;
            $cfop = (string) ($grupo ? ($idDest === 2 ? $l['cfop_interestadual'] : $l['cfop_interno'])
                : Settings::get($idDest === 2 ? 'fiscal_cfop_interestadual' : 'fiscal_cfop_interno'));
            if ($idDest === 2 && $indIE === 9 && isset(self::CFOP_NAO_CONTRIBUINTE[$cfop])) {
                $cfop = self::CFOP_NAO_CONTRIBUINTE[$cfop];
                $ajustouCfop = true;
            }
            $t = Tributos::item($grupo, $crt ?: 1, $vProd, $vDesc, $vFrete, $vOutro, (int) $l['origem']);
            $linkProd = '/cadastros/produtos/' . (int) $l['produto_id'] . '/editar';
            $nome = $l['codigo'] . ' — ' . $l['descricao'];
            foreach ($t['erros'] as $erro) {
                $pend[] = ['texto' => "Produto $nome: $erro.", 'link' => $linkProd, 'acao' => 'Corrigir o produto'];
            }
            if (!$grupo) {
                $semGrupo[] = $l['codigo'];
            }
            $ncm = (string) $l['ncm'];
            $cap = (int) substr($ncm, 0, 2);
            if (!preg_match('/^\d{8}$/', $ncm)) {
                $pend[] = ['texto' => "Produto $nome sem NCM. Ex.: 8480.71.00 molde para injeção, 8207.30.00 estampo, 9031.80.99 dispositivo de controle.", 'link' => $linkProd, 'acao' => 'Informar o NCM'];
            } elseif ($cap < 1 || $cap > 97 || $cap === 77) {
                $pend[] = ['texto' => "Produto $nome com NCM " . self::ncmFmt($ncm) . ' inexistente (capítulo ' . substr($ncm, 0, 2) . ').', 'link' => $linkProd, 'acao' => 'Corrigir o NCM'];
            }
            $gtin = (string) $l['gtin'];
            if ($gtin !== '' && !SefazSimulada::gtinValido($gtin)) {
                $pend[] = ['texto' => "Produto $nome com código de barras (GTIN) $gtin inválido.", 'link' => $linkProd, 'acao' => 'Corrigir o GTIN'];
            }
            if (in_array($t['icms']['cst'], ['500', '60'], true) && !preg_match('/^\d{7}$/', (string) $l['cest'])) {
                $pend[] = ['texto' => "Produto $nome com substituição tributária sem CEST.", 'link' => $linkProd, 'acao' => 'Informar o CEST'];
            }
            if (!preg_match('/^\d{4}$/', $cfop)) {
                $pend[] = ['texto' => "Produto $nome sem CFOP no grupo tributário.", 'link' => $linkProd, 'acao' => 'Corrigir o produto'];
            }
            if ($l['peso_bruto_kg'] !== null) {
                $pesoB += Dec::mulDiv($qtd, Dec::milli((string) $l['peso_bruto_kg']), 1000);
            }
            if ($l['peso_liquido_kg'] !== null) {
                $pesoL += Dec::mulDiv($qtd, Dec::milli((string) $l['peso_liquido_kg']), 1000);
            }
            $itens[] = [
                'produto_id' => (int) $l['produto_id'], 'grupo' => $l['gt_nome'], 'cProd' => (string) $l['codigo'],
                'cEAN' => $gtin !== '' && SefazSimulada::gtinValido($gtin) ? $gtin : 'SEM GTIN', 'xProd' => (string) $l['descricao'], 'NCM' => $ncm,
                'CEST' => preg_match('/^\d{7}$/', (string) $l['cest']) ? (string) $l['cest'] : '', 'CFOP' => $cfop, 'uCom' => (string) $l['unidade'],
                'uTrib' => trim((string) $l['unidade_tributavel']), 'fatorTrib' => $l['fator_tributavel'] !== null && Dec::toScaled((string) $l['fator_tributavel'], 6) > 0
                    ? Dec::toScaled((string) $l['fator_tributavel'], 6) : 1_000_000,
                'qCom' => $qtd, 'vUnCom' => $unit, 'vProd' => $vProd, 'vDesc' => $vDesc, 'vFrete' => $vFrete, 'vOutro' => $vOutro,
                'icms' => $t['icms'], 'pis' => $t['pis'], 'cofins' => $t['cofins'], 'ipi' => $t['ipi'],
                'xPed' => $venda['referencia_cliente'] ?? null, 'nItemPed' => count($itens) + 1,
                'total' => $vProd - $vDesc + $vFrete + $vOutro + (int) ($t['ipi']['v'] ?? 0),
            ];
        }
        if (!$itens) {
            $pend[] = ['texto' => 'A venda só tem serviços. Serviços (usinagem, eletroerosão, manutenção de molde, projeto) não entram na NF-e de produtos: emita a NFS-e na prefeitura.', 'link' => $linkVenda, 'acao' => 'Abrir a venda'];
        } elseif ($servicos) {
            $avisos[] = ['texto' => sprintf('%s de serviço (%s) %s fora desta NF-e: serviços são tributados pelo ISS e saem na NFS-e da prefeitura. A nota cobre só as mercadorias.',
                plural(count($servicos), 'item', 'itens'), money($valorServicos), count($servicos) > 1 ? 'ficam' : 'fica')];
        }
        if ($semGrupo) {
            $avisos[] = ['texto' => 'Sem grupo tributário (' . implode(', ', $semGrupo) . '): usados o CFOP padrão das configurações e o CSOSN 102.'];
        }
        if ($ajustouCfop) {
            $avisos[] = ['texto' => 'Venda para não contribuinte de outra UF: CFOP ajustado para 6107/6108.'];
        }
        $totais = MontadorNfe::totais($itens);

        // Opções da emissão (tela > nota anterior > padrões)
        $pick = static fn (string $k, mixed $padrao): mixed => array_key_exists($k, $op) ? $op[$k] : $padrao;
        $cfops = array_unique(array_column($itens, 'CFOP'));
        $consumidor = $indIE === 9 ? 1 : (int) (bool) $pick('consumidor_final', $nota['consumidor_final'] ?? 0);
        $mod = (int) $pick('modalidade_frete', $nota['modalidade_frete'] ?? (Dec::cents((string) $venda['frete']) > 0 ? 0 : 9));
        $opcoes = [
            'natureza_operacao' => Texto::limpar((string) $pick('natureza_operacao', $nota['natureza_operacao'] ?? self::natureza($cfops))),
            'consumidor_final' => $consumidor,
            'modalidade_frete' => isset(Tabelas::MODALIDADE_FRETE[$mod]) ? $mod : 9,
            'transportadora_id' => (int) $pick('transportadora_id', $nota['transportadora_id'] ?? 0) ?: null,
            'volumes' => (int) $pick('volumes', $itens ? 1 : 0),
            'especie' => Texto::limpar((string) $pick('especie', 'VOLUME'), 60),
            'peso_bruto' => array_key_exists('peso_bruto', $op) ? (Dec::parse((string) $op['peso_bruto'], 3) ?? 0) : $pesoB,
            'peso_liquido' => array_key_exists('peso_liquido', $op) ? (Dec::parse((string) $op['peso_liquido'], 3) ?? 0) : $pesoL,
            'informacoes_complementares' => trim((string) $pick('informacoes_complementares', $nota['informacoes_complementares'] ?? self::infPadrao($venda))),
        ];
        $transportadora = null;
        if ($opcoes['transportadora_id']) {
            $transportadora = DB::one('SELECT * FROM parceiros WHERE id = ? AND transportadora = 1 AND ativo = 1', [$opcoes['transportadora_id']]);
            if (!$transportadora) {
                $pend[] = ['texto' => 'A transportadora escolhida não está ativa no cadastro.', 'link' => null, 'acao' => null];
            }
        }

        return [
            'venda' => $venda, 'emitente' => $emit, 'crt' => $crt, 'destinatario' => $dest, 'dest' => $destInfo, 'certificado' => $cert,
            'ambiente' => $ambiente, 'serie' => Configuracao::serie(), 'proximo' => Configuracao::proximoNumero($empresaId), 'transporte' => Configuracao::transporte(),
            'existente' => $existente, 'id_dest' => $idDest, 'ind_pres' => $venda['caixa_id'] ? 1 : 9,
            'itens' => $itens, 'servicos' => $servicos, 'valor_servicos' => $valorServicos, 'totais' => $totais,
            'pagamentos' => $itens ? self::pagamentos($vendaId, $totais['vNF'], (string) $venda['numero']) : ['pag' => [], 'cobr' => null, 'avisos' => []],
            'opcoes' => $opcoes, 'transportadora' => $transportadora, 'pendencias' => $pend, 'avisos' => $avisos,
        ];
    }

    /**
     * Pagamentos da venda proporcionais ao valor da nota (quando há serviços, a nota cobre só as mercadorias).
     * @return array{pag:list<array<string,mixed>>,cobr:?array<string,mixed>,avisos:list<string>}
     */
    private static function pagamentos(int $vendaId, int $vNF, string $numeroVenda): array
    {
        $parc = DB::all('SELECT vp.*, f.nome AS forma_nome, f.meio_nfe, f.liquidacao_imediata, l.status AS titulo_status, l.data_vencimento AS titulo_vencimento
                         FROM vendas_parcelas vp JOIN formas_pagamento f ON f.id = vp.forma_pagamento_id LEFT JOIN lancamentos l ON l.id = vp.lancamento_id
                         WHERE vp.venda_id = ? ORDER BY vp.numero, vp.id', [$vendaId]);
        if (!$parc || $vNF <= 0) {
            return ['pag' => [['indPag' => 0, 'tPag' => '99', 'xPag' => 'A combinar', 'vPag' => $vNF, 'rotulo' => 'A combinar', 'parcelas' => []]], 'cobr' => null, 'avisos' => []];
        }
        // Valores da nota rateados pelas parcelas (a nota pode cobrir só as mercadorias de uma venda com serviços).
        $partes = array_values(Dec::allocate($vNF, array_map(static fn (array $p): int => Dec::cents((string) $p['valor']), $parc)));
        $hoje = date('Y-m-d');
        $grupos = [];
        $dups = [];
        $avisos = [];
        $pagas = 0;
        $pagasValor = 0;
        foreach ($parc as $i => $p) {
            $tPag = isset(Tabelas::MEIO_PAGAMENTO[(string) $p['meio_nfe']]) ? (string) $p['meio_nfe'] : '99';
            // A prazo = forma que gera título a receber. Parcela já quitada antes da emissão entra como pagamento à vista;
            // as demais (vencidas ou não) são o que ainda é cobrado e viram duplicatas.
            $prazo = !(int) $p['liquidacao_imediata'];
            $quitada = $prazo && $p['titulo_status'] === 'LIQUIDADO';
            $indPag = $prazo && !$quitada ? 1 : 0;
            $k = $tPag . '|' . $indPag . '|' . (int) $p['forma_pagamento_id'];
            $grupos[$k] ??= ['indPag' => $indPag, 'tPag' => $tPag, 'xPag' => (string) $p['forma_nome'], 'vPag' => 0,
                'rotulo' => (string) $p['forma_nome'] . ($quitada ? ' (já recebido)' : ''), 'parcelas' => []];
            $grupos[$k]['vPag'] += $partes[$i];
            $venc = (string) ($p['titulo_vencimento'] ?: $p['vencimento']);
            $grupos[$k]['parcelas'][] = ['vencimento' => $venc, 'valor' => $partes[$i], 'descricao' => $p['descricao'] ?? null];
            if ($quitada) {
                $pagas++;
                $pagasValor += $partes[$i];
            } elseif ($indPag === 1 && $partes[$i] > 0) {
                $nDup = sprintf('%03d', count($dups) + 1);
                if ($venc < $hoje) {
                    // A SEFAZ não aceita duplicata vencendo antes da emissão: a parcela em atraso sai com vencimento hoje.
                    $avisos[] = sprintf('A parcela %s (%s) venceu em %s e não foi paga: na duplicata %s ela sai com vencimento hoje, pois a SEFAZ não aceita vencimento anterior à emissão.',
                        (int) $p['numero'], money(Dec::money($partes[$i])), date('d/m/Y', (int) strtotime($venc)), $nDup);
                    $venc = $hoje;
                }
                $dups[] = ['nDup' => $nDup, 'dVenc' => $venc, 'vDup' => $partes[$i]];
            }
        }
        if ($pagas) {
            $avisos[] = sprintf('%s já %s (%s) e %s como pagamento à vista; a fatura da nota cobre só o que ainda está em aberto.',
                plural($pagas, 'parcela', 'parcelas'), $pagas > 1 ? 'foram recebidas' : 'foi recebida', money(Dec::money($pagasValor)), $pagas > 1 ? 'entram' : 'entra');
        }
        $soma = array_sum(array_column($dups, 'vDup'));
        return [
            'pag' => array_values($grupos),
            'cobr' => $dups ? ['fat' => ['nFat' => $numeroVenda, 'vOrig' => $soma, 'vDesc' => 0, 'vLiq' => $soma], 'dup' => $dups] : null,
            'avisos' => $avisos,
        ];
    }

    /**
     * Pendências/avisos do emitente, do certificado e da transmissão (comuns a venda e remessa).
     * @param array<string,mixed> $emit
     * @param list<array<string,mixed>> $pend
     * @param list<array<string,mixed>> $avisos
     * @return array<string,mixed>|null informações do certificado
     */
    public static function verificarEmitente(array $emit, array &$pend, array &$avisos): ?array
    {
        $podeConfig = Auth::can('fiscal.configurar');
        $ambiente = Configuracao::ambiente();
        $faltaEmit = array_column(Configuracao::pendenciasEmitente($emit), 'texto');
        if ($faltaEmit) {
            $pend[] = ['texto' => 'Complete os dados do emitente: ' . implode(', ', $faltaEmit) . '.', 'link' => $podeConfig ? '/fiscal/configuracoes#emitente' : null,
                'acao' => $podeConfig ? 'Completar emitente' : 'Peça a quem configura o fiscal'];
        }
        $cert = Certificado::info();
        if ($cert !== null) {
            if ($cert['vencido']) {
                $pend[] = ['texto' => 'O certificado digital venceu em ' . date('d/m/Y', (int) strtotime($cert['valido_ate'])) . '.', 'link' => '/fiscal/configuracoes#certificado', 'acao' => 'Instalar o certificado renovado'];
            } elseif (!empty($emit['cnpj']) && substr((string) $cert['cnpj'], 0, 8) !== substr((string) $emit['cnpj'], 0, 8)) {
                $pend[] = ['texto' => 'O certificado instalado é de outro CNPJ (' . doc_fmt($cert['cnpj']) . ').', 'link' => '/fiscal/configuracoes#certificado', 'acao' => 'Trocar o certificado'];
            } elseif ($cert['dias'] <= 30) {
                $avisos[] = ['texto' => 'O certificado digital vence em ' . plural(max(0, $cert['dias']), 'dia', 'dias') . '. Providencie a renovação.', 'link' => '/fiscal/configuracoes#certificado'];
            }
        } else {
            $avisos[] = ['texto' => 'Sem certificado digital: a nota será gerada e validada no leiaute 4.00 e ficará "pronta para transmitir". Instale o A1 para assinar e enviar à SEFAZ.',
                'link' => $podeConfig ? '/fiscal/configuracoes#certificado' : null];
        }
        if ($ambiente === 1 && Configuracao::transporte() === 'simulado') {
            $pend[] = ['texto' => 'Em produção a transmissão precisa ser real.', 'link' => '/fiscal/configuracoes', 'acao' => 'Ajustar a transmissão'];
        }
        return $cert;
    }

    /**
     * Destinatário no formato do montador, com pendências do cadastro.
     * @param array<string,mixed> $dest linha de parceiros
     * @param list<array<string,mixed>> $pend
     * @param list<array<string,mixed>> $avisos
     * @return array<string,mixed>
     */
    public static function destinatario(array $dest, array &$pend, array &$avisos): array
    {
        $link = '/cadastros/parceiros/' . (int) $dest['id'] . '/editar';
        $falta = [];
        $doc = Texto::digitos((string) $dest['documento']);
        if ($dest['tipo_pessoa'] === 'E') {
            $pend[] = ['texto' => 'Cliente estrangeiro: NF-e de exportação ainda não é emitida por aqui.', 'link' => null, 'acao' => null];
        } elseif ($doc === '') {
            $pend[] = ['texto' => 'Falta o CNPJ/CPF do destinatário (' . $dest['nome'] . '). A NF-e não sai sem o documento real do cliente; não use números inventados.',
                'link' => $link, 'acao' => 'Informar o CNPJ/CPF'];
        } elseif (!(strlen($doc) === 14 ? Validator::cnpj($doc) : (strlen($doc) === 11 && Validator::cpf($doc)))) {
            $falta[] = 'CNPJ/CPF válido (' . $doc . ' não confere)';
        }
        foreach (['logradouro' => 'logradouro', 'bairro' => 'bairro', 'cidade' => 'cidade'] as $c => $rot) {
            if (trim((string) $dest[$c]) === '') {
                $falta[] = $rot;
            }
        }
        $ufDest = strtoupper((string) $dest['uf']);
        if (!Validator::uf($ufDest)) {
            $falta[] = 'UF';
        }
        if (!preg_match('/^\d{8}$/', (string) $dest['cep'])) {
            $falta[] = 'CEP';
        }
        $ibge = (string) $dest['codigo_municipio'];
        if (!Municipios::valido($ibge, $ufDest)) {
            $ibge = (string) Municipios::codigo((string) $dest['cidade'], $ufDest);
            if ($ibge !== '') {
                $avisos[] = ['texto' => 'Código IBGE do município do cliente obtido pela tabela do IBGE: ' . $ibge . ' (' . Municipios::nome($ibge) . '/' . $ufDest . ').'];
            } elseif (trim((string) $dest['cidade']) !== '' && Validator::uf($ufDest)) {
                $falta[] = 'cidade válida (' . $dest['cidade'] . '/' . $ufDest . ' não está na tabela do IBGE)';
            }
        }
        $indIE = in_array((int) $dest['ie_indicador'], [1, 2, 9], true) ? (int) $dest['ie_indicador'] : 9;
        $ie = Texto::digitos((string) $dest['ie']);
        if ($indIE === 1 && !preg_match('/^\d{2,14}$/', $ie)) {
            $falta[] = 'inscrição estadual (cliente marcado como contribuinte do ICMS)';
        } elseif ($indIE === 9 && $ie !== '') {
            $avisos[] = ['texto' => 'O cliente está como não contribuinte, mas tem IE ' . $ie . ' no cadastro: a IE não vai na nota e o CFOP/consumidor final seguem a regra de não contribuinte. Se ele é contribuinte do ICMS, corrija o cadastro antes de emitir.',
                'link' => $link];
        }
        if ($falta) {
            $pend[] = ['texto' => 'Complete o cadastro do cliente ' . $dest['nome'] . ': ' . implode(', ', $falta) . '.', 'link' => $link, 'acao' => 'Corrigir o cliente'];
        }
        $email = trim((string) ($dest['email_nfe'] ?: $dest['email']));
        $destInfo = [
            'id' => (int) $dest['id'], 'doc' => $doc, 'xNome' => (string) $dest['nome'], 'indIEDest' => $indIE, 'IE' => $ie, 'uf' => $ufDest, 'ibge' => $ibge,
            'email' => Validator::email($email) ? $email : '',
            'ender' => ['xLgr' => (string) $dest['logradouro'], 'nro' => (string) $dest['numero'], 'xCpl' => (string) $dest['complemento'], 'xBairro' => (string) $dest['bairro'],
                'cMun' => $ibge, 'xMun' => Municipios::nome($ibge) ?? (string) $dest['cidade'], 'UF' => $ufDest, 'CEP' => (string) $dest['cep'],
                'fone' => (string) ($dest['telefone'] ?: $dest['celular'])],
        ];
        return $destInfo;
    }

    /** Natureza da operação sugerida pelos CFOPs dos itens. @param list<string> $cfops */
    private static function natureza(array $cfops): string
    {
        $tipos = array_unique(array_map(static fn (string $c): string => substr($c, 1), $cfops));
        if (count($tipos) === 1) {
            return match ($tipos[0]) {
                '101', '107' => 'Venda de produção do estabelecimento',
                '102', '108' => 'Venda de mercadoria adquirida de terceiros',
                '124' => 'Industrialização efetuada para outra empresa',
                '405', '404' => 'Venda de mercadoria sujeita a ST',
                default => Settings::get('fiscal_natureza_operacao') ?: 'Venda de produção do estabelecimento',
            };
        }
        return Settings::get('fiscal_natureza_operacao') ?: 'Venda de produção do estabelecimento';
    }

    /** @param array<string,mixed> $venda */
    private static function infPadrao(array $venda): string
    {
        $partes = [];
        $cfg = trim(Settings::get('fiscal_info_complementar'));
        if ($cfg !== '') {
            $partes[] = $cfg;
        }
        $ref = 'Pedido nº ' . $venda['numero'];
        if (!empty($venda['referencia_cliente'])) {
            $ref .= ' — seu pedido/RFQ ' . $venda['referencia_cliente'];
        }
        $partes[] = $ref . '.';
        return implode(' ', $partes);
    }

    public static function ncmFmt(string $ncm): string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})$/', $ncm, $m) ? "$m[1].$m[2].$m[3]" : $ncm;
    }
}
