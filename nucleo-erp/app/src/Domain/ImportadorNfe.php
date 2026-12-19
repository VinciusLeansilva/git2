<?php

declare(strict_types=1);

namespace Erp\Domain;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Erp\Core\App;
use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Cadastros\ProdutosCadastro;
use Erp\Domain\Fiscal\Assinador;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Importação do XML da NF-e do fornecedor (nfeProc): leitura segura, validações fiscais, fila de conferência,
 * vínculo dos itens aos produtos (aprendido em produtos_fornecedores) e confirmação como compra RECEBIDA
 * (entrada no estoque ou despesa de serviço + títulos a pagar pelas duplicatas).
 */
final class ImportadorNfe
{
    public const LIMITE_BYTES = 3_145_728;
    public const NS = 'http://www.portalfiscal.inf.br/nfe';
    public const STATUS = ['PENDENTE' => 'Aguardando conferência', 'IMPORTADA' => 'Importada', 'DESCARTADA' => 'Descartada'];
    /** NCM de aços ligados (capítulo 72): o vínculo pelo NCM procura o grau do aço (P20, H13…) na descrição. */
    public const NCM_ACOS = ['7224', '7225', '7226'];
    public const VINCULOS = [
        'aprendido' => 'Vínculo aprendido com este fornecedor', 'ean' => 'Encontrado pelo código de barras (EAN)',
        'codigo' => 'Mesmo código interno', 'ncm' => 'Sugerido pelo NCM e pela descrição — confira',
    ];
    /** Formas de pagamento da NF-e (tPag) → tipo da forma de pagamento do ERP. */
    private const TPAG = ['01' => 'DINHEIRO', '02' => 'CHEQUE', '03' => 'CARTAO_CREDITO', '04' => 'CARTAO_DEBITO', '05' => 'CREDIARIO',
        '15' => 'BOLETO', '16' => 'TRANSFERENCIA', '17' => 'PIX', '18' => 'TRANSFERENCIA'];
    private const UNIDADES = ['KGS' => 'KG', 'KILO' => 'KG', 'QUILO' => 'KG', 'KGM' => 'KG', 'UND' => 'UN', 'UNID' => 'UN', 'UNIDADE' => 'UN',
        'UNI' => 'UN', 'U' => 'UN', 'PCS' => 'PC', 'PECA' => 'PC', 'PÇ' => 'PC', 'MT' => 'M', 'MTS' => 'M', 'METRO' => 'M', 'LT' => 'L',
        'LTS' => 'L', 'HR' => 'H', 'HRS' => 'H', 'HORA' => 'H', 'CXA' => 'CX', 'CAIXA' => 'CX', 'JOGO' => 'JG', 'CONJ' => 'CJ'];

    /**
     * Lê e valida o XML. Recusa DOCTYPE/entidades, XML sem assinatura válida ou sem protocolo de autorização.
     * @return array<string,mixed>
     */
    public static function ler(string $xml): array
    {
        $erro = static fn (string $m): ValidationException => ValidationException::one('arquivo', $m);
        if (strlen($xml) > self::LIMITE_BYTES) {
            throw $erro('Arquivo grande demais para um XML de NF-e (limite de 3 MB).');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw $erro('XML recusado por segurança: contém declaração DOCTYPE/ENTITY, que não existe em NF-e verdadeira.');
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null || $doc->doctype !== null) {
            throw $erro('Arquivo não é um XML válido. Confira se baixou o XML (e não o PDF/DANFE) da nota.');
        }
        $raiz = $doc->documentElement;
        if ($raiz->namespaceURI !== self::NS || !in_array($raiz->localName, ['nfeProc', 'NFe'], true)) {
            throw $erro('Este XML não é de NF-e (modelo 55). Envie o arquivo nfeProc recebido do fornecedor.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', self::NS);
        $t = static function (string $q, ?DOMElement $ctx = null) use ($xp): string {
            $n = $xp->query($q, $ctx)?->item(0);
            return $n ? trim((string) $n->textContent) : '';
        };

        $inf = $xp->query('//n:NFe/n:infNFe')?->item(0);
        if (!$inf instanceof DOMElement) {
            throw $erro('XML sem o grupo infNFe: não é uma NF-e completa.');
        }
        $chave = preg_match('/^NFe(\d{44})$/', $inf->getAttribute('Id'), $m) ? $m[1] : '';
        if ($chave === '' || !Compras::chaveValida($chave)) {
            throw $erro('Chave de acesso ausente ou com dígito verificador inválido.');
        }
        if ($raiz->localName !== 'nfeProc' || $t('/n:nfeProc/n:protNFe/n:infProt/n:chNFe') === '') {
            throw $erro('XML sem o protocolo de autorização da SEFAZ. Peça ao fornecedor o XML autorizado (nfeProc), que vem no e-mail da nota.');
        }
        if ($t('/n:nfeProc/n:protNFe/n:infProt/n:chNFe') !== $chave) {
            throw $erro('O protocolo de autorização é de outra chave de acesso: arquivo adulterado ou montado errado.');
        }
        $cStat = $t('/n:nfeProc/n:protNFe/n:infProt/n:cStat');
        if (!in_array($cStat, ['100', '150'], true)) {
            throw $erro(sprintf('A NF-e não está autorizada (situação %s: %s).', $cStat, $t('/n:nfeProc/n:protNFe/n:infProt/n:xMotivo')));
        }
        $assin = Assinador::verificar($xml, 'infNFe');
        if (!$assin['ok']) {
            throw $erro('Assinatura digital inválida: ' . $assin['erro']);
        }
        $ide = static fn (string $c): string => $t('n:ide/n:' . $c, $inf);
        if ($ide('mod') !== '55') {
            throw $erro('Só notas modelo 55 (NF-e) podem ser importadas.');
        }
        if ($ide('tpAmb') !== '1') {
            throw $erro('Nota emitida em homologação (ambiente de testes da SEFAZ): não tem valor fiscal.');
        }
        if ($ide('tpNF') !== '1') {
            throw $erro('Esta é uma nota de entrada emitida pelo próprio fornecedor (tpNF 0): não é uma venda para a empresa.');
        }
        if ($ide('finNFe') !== '1') {
            throw $erro('Só notas normais podem ser importadas como compra (esta é complementar, de ajuste ou de devolução).');
        }

        $cents = static fn (string $v): int => $v === '' ? 0 : self::num($v, 2);
        $itens = [];
        foreach ($xp->query('n:det', $inf) ?: [] as $det) {
            assert($det instanceof DOMElement);
            $p = static fn (string $c): string => $t('n:prod/n:' . $c, $det);
            $itens[] = [
                'n' => (int) $det->getAttribute('nItem'), 'codigo' => mb_substr($p('cProd'), 0, 60), 'ean' => self::ean($p('cEAN')),
                'ean_trib' => self::ean($p('cEANTrib')), 'descricao' => mb_substr($p('xProd'), 0, 160), 'ncm' => $p('NCM'), 'cfop' => $p('CFOP'),
                'ucom' => mb_strtoupper($p('uCom')), 'qcom' => self::num($p('qCom'), 4), 'vuncom' => self::num($p('vUnCom'), 4),
                'utrib' => mb_strtoupper($p('uTrib')), 'qtrib' => $p('qTrib') !== '' ? self::num($p('qTrib'), 4) : self::num($p('qCom'), 4),
                'vprod' => $cents($p('vProd')), 'frete' => $cents($p('vFrete')), 'seguro' => $cents($p('vSeg')), 'desconto' => $cents($p('vDesc')),
                'outras' => $cents($p('vOutro')), 'ipi' => $cents($t('n:imposto/n:IPI/n:IPITrib/n:vIPI', $det)),
                'icms_st' => $cents($t('n:imposto/n:ICMS/*/n:vICMSST', $det)), 'pedido' => mb_substr($p('xPed'), 0, 60),
            ];
        }
        if ($itens === []) {
            throw $erro('A nota não tem itens.');
        }
        $tot = static fn (string $c): int => $cents($t('n:total/n:ICMSTot/n:' . $c, $inf));
        $dups = [];
        foreach ($xp->query('n:cobr/n:dup', $inf) ?: [] as $d) {
            assert($d instanceof DOMElement);
            $dups[] = ['numero' => $t('n:nDup', $d), 'vencimento' => $t('n:dVenc', $d), 'valor' => $cents($t('n:vDup', $d))];
        }
        $emit = static fn (string $c): string => $t('n:emit/' . $c, $inf);
        $emissao = substr($ide('dhEmi') ?: $ide('dEmi'), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $emissao)) {
            throw $erro('Data de emissão ausente ou inválida no XML.');
        }
        return [
            'chave' => $chave, 'numero' => (int) $ide('nNF'), 'serie' => (int) $ide('serie'), 'emissao' => $emissao,
            'emissao_hora' => str_replace('T', ' ', substr($ide('dhEmi'), 0, 19)) ?: $emissao . ' 00:00:00',
            'natureza' => $ide('natOp'), 'protocolo' => $t('/n:nfeProc/n:protNFe/n:infProt/n:nProt'),
            'emitente' => [
                'documento' => $emit('n:CNPJ') ?: $emit('n:CPF'), 'nome' => mb_substr($emit('n:xNome'), 0, 160), 'fantasia' => mb_substr($emit('n:xFant'), 0, 120),
                'ie' => $emit('n:IE'), 'logradouro' => $emit('n:enderEmit/n:xLgr'), 'numero' => $emit('n:enderEmit/n:nro'),
                'bairro' => $emit('n:enderEmit/n:xBairro'), 'cidade' => $emit('n:enderEmit/n:xMun'), 'uf' => $emit('n:enderEmit/n:UF'),
                'cep' => $emit('n:enderEmit/n:CEP'), 'codigo_municipio' => $emit('n:enderEmit/n:cMun'), 'telefone' => $emit('n:enderEmit/n:fone'),
            ],
            'destinatario' => $t('n:dest/n:CNPJ', $inf) ?: $t('n:dest/n:CPF', $inf),
            'itens' => $itens,
            'totais' => [
                'produtos' => $tot('vProd'), 'frete' => $tot('vFrete'), 'seguro' => $tot('vSeg'), 'desconto' => $tot('vDesc'),
                'outras' => $tot('vOutro'), 'ipi' => $tot('vIPI'), 'icms_st' => $tot('vST'), 'nota' => $tot('vNF'),
            ],
            'duplicatas' => $dups, 'tpag' => $t('n:pag/n:detPag/n:tPag', $inf), 'info' => mb_substr($t('n:infAdic/n:infCpl', $inf), 0, 2000),
        ];
    }

    /**
     * Recebe um arquivo: valida, recusa duplicidade, guarda o XML e põe na fila de conferência.
     * @return array{id:int,nota:array<string,mixed>}
     */
    public static function registrar(string $xml): array
    {
        $nota = self::ler($xml);
        $empresaId = Empresa::id();
        $cnpj = self::cnpjEmpresa($empresaId);
        if ($cnpj === null) {
            throw ValidationException::one('arquivo', 'Cadastre o CNPJ da empresa (Administração › Empresas) para conferir o destinatário das notas.');
        }
        if ($nota['destinatario'] !== $cnpj) {
            throw ValidationException::one('arquivo', sprintf('Nota %d emitida para outro destinatário (%s), não para esta empresa (%s).',
                $nota['numero'], doc_fmt($nota['destinatario']), doc_fmt($cnpj)));
        }
        return DB::tx(static function () use ($nota, $xml, $empresaId): array {
            $compra = DB::one("SELECT id, numero FROM compras WHERE empresa_id = ? AND nfe_chave = ? AND status <> 'CANCELADO'", [$empresaId, $nota['chave']]);
            if ($compra) {
                throw ValidationException::one('arquivo', sprintf('Nota %d duplicada: já foi lançada na compra #%d.', $nota['numero'], $compra['numero']));
            }
            $ja = DB::one('SELECT id, status, compra_id FROM nfe_importacoes WHERE empresa_id = ? AND chave = ? FOR UPDATE', [$empresaId, $nota['chave']]);
            if ($ja && $ja['status'] === 'PENDENTE') {
                throw ValidationException::one('arquivo', sprintf('Nota %d já foi enviada e aguarda conferência na fila.', $nota['numero']));
            }
            if ($ja && $ja['status'] === 'IMPORTADA') {
                throw ValidationException::one('arquivo', sprintf('Nota %d duplicada: já foi importada.', $nota['numero']));
            }
            $rel = $empresaId . '/' . $nota['chave'] . '.xml';
            $dir = App::storagePath('private/nfe-fornecedor/' . $empresaId);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new \RuntimeException('Não foi possível criar a pasta dos XMLs de fornecedor.');
            }
            file_put_contents($dir . '/' . $nota['chave'] . '.xml', $xml, LOCK_EX);
            $dados = [
                'emitente_documento' => $nota['emitente']['documento'], 'emitente_nome' => $nota['emitente']['nome'], 'numero' => $nota['numero'],
                'serie' => $nota['serie'], 'data_emissao' => $nota['emissao_hora'], 'valor_total' => Dec::money($nota['totais']['nota']),
                'arquivo' => $rel, 'status' => 'PENDENTE', 'compra_id' => null,
            ];
            if ($ja) {
                DB::update('nfe_importacoes', $dados + ['criado_em' => DB::now(), 'criado_por' => Auth::id()], 'id = ?', [(int) $ja['id']]);
                $id = (int) $ja['id'];
            } else {
                $id = DB::insert('nfe_importacoes', $dados + ['empresa_id' => $empresaId, 'chave' => $nota['chave'], 'criado_por' => Auth::id()]);
            }
            Audit::record('nfe_importacoes', $id, 'RECEBER_XML', null, ['chave' => $nota['chave'], 'numero' => $nota['numero'], 'emitente' => $nota['emitente']['documento']], null, $empresaId);
            return ['id' => $id, 'nota' => $nota];
        });
    }

    /**
     * Dados para a tela de conferência: a nota, o fornecedor (cadastrado ou a cadastrar) e a sugestão de vínculo de cada item.
     * @return array<string,mixed>
     */
    public static function conferencia(int $id): array
    {
        $imp = Repo::findOrFail('nfe_importacoes', $id);
        $nota = self::ler(self::arquivo($imp));
        $forn = DB::one('SELECT id, nome, fornecedor, ativo FROM parceiros WHERE documento = ? ORDER BY ativo DESC, id LIMIT 1', [$nota['emitente']['documento']]);
        $fornId = $forn ? (int) $forn['id'] : null;
        foreach ($nota['itens'] as $k => $it) {
            $nota['itens'][$k]['sugestao'] = self::sugerir($it, $fornId);
        }
        $conta = $fornId ? DB::val(
            "SELECT c.plano_conta_id FROM compras c JOIN plano_contas pc ON pc.id = c.plano_conta_id
             WHERE c.fornecedor_id = ? AND c.empresa_id = ? AND c.status = 'RECEBIDO' ORDER BY c.id DESC LIMIT 1",
            [$fornId, Empresa::id()]
        ) : null;
        return ['importacao' => $imp, 'nota' => $nota, 'fornecedor' => $forn, 'conta_sugerida' => $conta !== null ? (int) $conta : null,
            'forma_sugerida' => self::forma($nota['tpag'])];
    }

    /**
     * Confirma a importação: cadastra o fornecedor (se preciso) e os produtos novos, grava a compra e dá o recebimento,
     * aprende o vínculo de cada item. Campos: deposito_id, plano_conta_id, centro_custo_id, data, forma_pagamento_id,
     * itens[n] = {produto_id | novo=1 + novo_codigo/novo_nome/novo_unidade/novo_tipo, base (com|trib), fator}.
     * @param array<string,mixed> $in
     */
    public static function confirmar(int $id, array $in): int
    {
        return DB::tx(static function () use ($id, $in): int {
            $imp = Repo::findOrFail('nfe_importacoes', $id);
            $imp = DB::one('SELECT * FROM nfe_importacoes WHERE id = ? FOR UPDATE', [(int) $imp['id']]) ?? $imp;
            if ($imp['status'] !== 'PENDENTE') {
                throw ValidationException::one('status', $imp['status'] === 'IMPORTADA' ? 'Esta nota já foi importada.' : 'Esta nota foi descartada.');
            }
            $nota = self::ler(self::arquivo($imp));
            $e = [];
            $entradas = (array) ($in['itens'] ?? []);
            $linhas = [];
            $novos = [];
            foreach ($nota['itens'] as $k => $it) {
                $l = is_array($entradas[$k] ?? null) ? $entradas[$k] : [];
                $pref = "itens.$k.";
                $prod = null;
                if (!empty($l['novo'])) {
                    $novos[$k] = $l;
                } else {
                    $pid = (int) ($l['produto_id'] ?? 0);
                    $prod = $pid > 0 ? DB::one('SELECT id, codigo, nome, unidade, tipo, controla_estoque, ativo FROM produtos WHERE id = ?', [$pid]) : null;
                    if (!$prod) {
                        $e[$pref . 'produto_id'] = sprintf('Item %d (%s): escolha o produto ou cadastre um novo.', $it['n'], $it['codigo']);
                    } elseif (!(int) $prod['ativo']) {
                        $e[$pref . 'produto_id'] = sprintf('Item %d: o produto %s está inativo.', $it['n'], $prod['codigo']);
                    }
                }
                $base = ($l['base'] ?? 'com') === 'trib' ? 'trib' : 'com';
                $fator = Dec::parse(trim((string) ($l['fator'] ?? '1')), 4);
                if ($fator === null || $fator <= 0) {
                    $e[$pref . 'fator'] = 'Informe o fator de conversão (maior que zero).';
                    $fator = 10_000;
                }
                $linhas[$k] = ['item' => $it, 'produto' => $prod, 'base' => $base, 'fator' => $fator];
            }
            foreach ($novos as $k => $l) {
                try {
                    $linhas[$k]['produto'] = self::criarProduto($nota['itens'][$k], $l);
                } catch (ValidationException $ex) {
                    foreach ($ex->errors as $campo => $msg) {
                        $e["itens.$k." . (in_array($campo, ['codigo', 'nome', 'unidade', 'tipo'], true) ? 'novo_' . $campo : 'novo_codigo')] = $msg;
                    }
                }
            }
            if ($e) {
                throw new ValidationException($e, 'Confira os itens destacados.');
            }

            $estoque = array_filter($linhas, static fn ($l) => $l['produto']['tipo'] === 'PRODUTO' && (int) $l['produto']['controla_estoque']);
            if ($estoque && count($estoque) !== count($linhas)) {
                foreach (array_diff_key($linhas, $estoque) as $k => $l) {
                    $e["itens.$k.produto_id"] = sprintf('Item %d: "%s" não controla estoque e a nota tem itens de estoque. Vincule a um produto de estoque ou lance o serviço numa compra separada.',
                        $l['item']['n'], $l['produto']['codigo']);
                }
                throw new ValidationException($e, 'Confira os itens destacados.');
            }
            $fornId = self::fornecedor($nota['emitente']);

            $itens = [];
            foreach ($linhas as $k => $l) {
                $it = $l['item'];
                $q = $l['base'] === 'trib' ? $it['qtrib'] : $it['qcom'];
                $milli = Dec::mulDiv($q, $l['fator'], 100_000);
                if ($milli <= 0) {
                    throw ValidationException::one("itens.$k.fator", sprintf('Item %d: a quantidade convertida ficou zerada. Confira o fator.', $it['n']));
                }
                $itens[] = [
                    'produto_id' => (int) $l['produto']['id'], 'quantidade' => $milli, 'custo_unitario' => Dec::mulDiv($it['vprod'] * 100, 1000, $milli),
                    'desconto' => $it['desconto'], 'ipi' => $it['ipi'], 'icms_st' => $it['icms_st'], 'descricao' => $it['descricao'], 'codigo_fornecedor' => $it['codigo'],
                ];
            }
            $tt = $nota['totais'];
            $cab = [
                'fornecedor_id' => $fornId, 'data_emissao' => min($nota['emissao'], date('Y-m-d')),
                'deposito_id' => (int) ($in['deposito_id'] ?? 0) ?: Estoque::depositoPadrao(),
                'plano_conta_id' => $estoque ? null : ((int) ($in['plano_conta_id'] ?? 0) ?: null),
                'centro_custo_id' => $estoque ? null : ((int) ($in['centro_custo_id'] ?? 0) ?: null),
                'frete' => array_sum(array_column($nota['itens'], 'frete')) ?: $tt['frete'],
                'seguro' => array_sum(array_column($nota['itens'], 'seguro')) ?: $tt['seguro'],
                'outras_despesas' => array_sum(array_column($nota['itens'], 'outras')) ?: $tt['outras'],
                'desconto_extra' => 0, 'itens' => $itens,
            ];
            if (!$estoque && !$cab['plano_conta_id']) {
                throw ValidationException::one('plano_conta_id', 'Nota de serviço/consumo: escolha a conta da despesa (ex.: serviços de terceiros na produção).');
            }
            // Arredondamento do custo unitário (4 casas) pode mudar o total em centavos: a diferença vai para despesas/desconto.
            $dif = $tt['nota'] - Compras::calcular($cab)['total'];
            if ($dif > 0) {
                $cab['outras_despesas'] += $dif;
            } elseif ($dif < 0) {
                $cab['desconto_extra'] = -$dif;
            }
            $forma = (int) ($in['forma_pagamento_id'] ?? 0) ?: self::forma($nota['tpag']);
            $parcelas = [];
            foreach ($nota['duplicatas'] as $d) {
                $parcelas[] = ['vencimento' => $d['vencimento'], 'valor' => $d['valor'], 'forma_pagamento_id' => $forma];
            }
            $soma = array_sum(array_column($parcelas, 'valor'));
            if ($parcelas === [] || $soma !== $tt['nota']) {
                $resto = $tt['nota'] - $soma;
                if ($resto > 0) {
                    array_unshift($parcelas, ['vencimento' => $nota['emissao'], 'valor' => $resto, 'forma_pagamento_id' => $forma]);
                } elseif ($resto < 0) {
                    $parcelas = [['vencimento' => $nota['emissao'], 'valor' => $tt['nota'], 'forma_pagamento_id' => $forma]];
                }
            }
            $cab['parcelas'] = $parcelas;
            $cab['condicao_pagamento'] = count($parcelas) > 1 ? count($parcelas) . ' duplicatas da NF-e' : 'Conforme NF-e';
            $cab['observacoes'] = trim(sprintf("Importada do XML da NF-e %d série %d (chave %s, protocolo %s).\n%s",
                $nota['numero'], $nota['serie'], $nota['chave'], $nota['protocolo'], $nota['info']));

            $compraId = Compras::salvar(null, $cab);
            Compras::aprovar($compraId);
            Compras::receber($compraId, trim((string) ($in['data'] ?? '')) ?: null, ['chave' => $nota['chave'], 'numero' => (string) $nota['numero'], 'serie' => (string) $nota['serie']]);

            foreach ($linhas as $l) {
                self::aprender($fornId, $l, $nota['emissao']);
            }
            DB::update('nfe_importacoes', ['status' => 'IMPORTADA', 'compra_id' => $compraId], 'id = ?', [(int) $imp['id']]);
            Audit::record('nfe_importacoes', (int) $imp['id'], 'IMPORTAR', ['status' => 'PENDENTE'], ['status' => 'IMPORTADA', 'compra_id' => $compraId], null, (int) $imp['empresa_id']);
            return $compraId;
        });
    }

    public static function descartar(int $id, string $motivo): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw ValidationException::one('motivo', 'Explique por que a nota será descartada (mínimo 10 caracteres).');
        }
        DB::tx(static function () use ($id, $motivo): void {
            $imp = Repo::findOrFail('nfe_importacoes', $id);
            if ($imp['status'] !== 'PENDENTE') {
                throw ValidationException::one('status', 'Só notas aguardando conferência podem ser descartadas.');
            }
            DB::update('nfe_importacoes', ['status' => 'DESCARTADA'], 'id = ?', [$id]);
            Audit::record('nfe_importacoes', $id, 'DESCARTAR', ['status' => 'PENDENTE'], ['status' => 'DESCARTADA'], $motivo, (int) $imp['empresa_id']);
        });
    }

    /** @param array<string,mixed> $imp */
    public static function arquivo(array $imp): string
    {
        $path = App::storagePath('private/nfe-fornecedor/' . basename(dirname((string) $imp['arquivo'])) . '/' . basename((string) $imp['arquivo']));
        $xml = is_file($path) ? file_get_contents($path) : false;
        if ($xml === false) {
            throw ValidationException::one('arquivo', 'O XML desta nota não está mais no servidor. Descarte e envie o arquivo de novo.');
        }
        return $xml;
    }

    public static function unidade(string $u): string
    {
        $u = mb_strtoupper(trim($u));
        return self::UNIDADES[$u] ?? $u;
    }

    /**
     * Sugestão de vínculo: aprendido (código do fornecedor) → EAN → código interno → NCM + grau do aço na descrição.
     * @param array<string,mixed> $it
     * @return array{produto:?array<string,mixed>,como:?string,base:string,fator:string,candidatos:list<array<string,mixed>>,conferir_unidade:bool}
     */
    public static function sugerir(array $it, ?int $fornecedorId): array
    {
        $cols = 'p.id, p.codigo, p.nome, p.unidade, p.tipo, p.controla_estoque, p.ncm';
        $prod = null;
        $como = null;
        $base = null;
        $fator = 10_000;
        if ($fornecedorId && $it['codigo'] !== '') {
            $pf = DB::one("SELECT $cols, pf.unidade_fornecedor, pf.fator_conversao FROM produtos_fornecedores pf JOIN produtos p ON p.id = pf.produto_id
                WHERE pf.parceiro_id = ? AND pf.codigo_fornecedor = ? AND p.ativo = 1", [$fornecedorId, $it['codigo']]);
            if ($pf) {
                $prod = $pf;
                $como = 'aprendido';
                $fator = Dec::e4((string) $pf['fator_conversao']);
                $uf = self::unidade((string) $pf['unidade_fornecedor']);
                $base = $uf !== '' && $uf === self::unidade($it['utrib']) && $uf !== self::unidade($it['ucom']) ? 'trib' : 'com';
            }
        }
        foreach (array_unique(array_filter([$it['ean'], $it['ean_trib']])) as $ean) {
            if (!$prod && ($p = DB::one("SELECT $cols FROM produtos p WHERE p.gtin = ? AND p.ativo = 1 LIMIT 1", [$ean]))) {
                [$prod, $como] = [$p, 'ean'];
            }
        }
        if (!$prod && $it['codigo'] !== '' && ($p = DB::one("SELECT $cols FROM produtos p WHERE p.codigo = ? AND p.ativo = 1", [mb_strtoupper($it['codigo'])]))) {
            [$prod, $como] = [$p, 'codigo'];
        }
        $candidatos = [];
        if (!$prod && preg_match('/^\d{8}$/', $it['ncm'])) {
            $candidatos = DB::all("SELECT $cols FROM produtos p WHERE p.ncm = ? AND p.ativo = 1 ORDER BY p.codigo LIMIT 8", [$it['ncm']]);
            if (!$candidatos && in_array(substr($it['ncm'], 0, 4), self::NCM_ACOS, true)) {
                $candidatos = DB::all("SELECT $cols FROM produtos p WHERE LEFT(p.ncm, 4) IN ('7224','7225','7226') AND p.ativo = 1 ORDER BY p.codigo LIMIT 8");
            }
            $prod = self::melhorPorDescricao($it['descricao'], $candidatos);
            $como = $prod ? 'ncm' : null;
        }
        if ($prod && $base === null) {
            $un = (string) $prod['unidade'];
            $base = self::unidade($it['ucom']) !== $un && self::unidade($it['utrib']) === $un ? 'trib' : 'com';
        }
        $base ??= 'com';
        $conferir = $prod !== null && self::unidade($base === 'trib' ? $it['utrib'] : $it['ucom']) !== (string) $prod['unidade'] && $fator === 10_000;
        return ['produto' => $prod, 'como' => $como, 'base' => $base, 'fator' => Dec::format($fator, 4, 0, 4), 'candidatos' => $candidatos, 'conferir_unidade' => $conferir];
    }

    /**
     * Grau do aço/material (P20, H13, VP50, 2711, 1045…) presente na descrição do fornecedor e no nome do produto.
     * Só sugere quando há um único candidato ou um vencedor claro.
     * @param list<array<string,mixed>> $candidatos
     * @return array<string,mixed>|null
     */
    private static function melhorPorDescricao(string $descricao, array $candidatos): ?array
    {
        $tokens = static function (string $s): array {
            $s = mb_strtoupper(strtr($s, ['Ç' => 'C', 'ç' => 'c']));
            preg_match_all('/[A-Z0-9]+/u', $s, $m);
            return array_values(array_filter(array_unique($m[0]), static fn (string $w): bool => strlen($w) >= 2 && preg_match('/\d/', $w) && !preg_match('/^\d+X\d+/', $w) && !preg_match('/^\d+MM$/', $w)));
        };
        $alvo = $tokens($descricao);
        $pontos = [];
        foreach ($candidatos as $i => $c) {
            $pontos[$i] = count(array_intersect($alvo, $tokens((string) $c['nome'])));
        }
        if ($pontos === []) {
            return null;
        }
        arsort($pontos);
        $ordem = array_keys($pontos);
        $melhor = $pontos[$ordem[0]];
        if ($melhor > 0 && (count($ordem) === 1 || $pontos[$ordem[1]] < $melhor)) {
            return $candidatos[$ordem[0]];
        }
        return null;
    }

    /** @param array<string,mixed> $emit */
    private static function fornecedor(array $emit): int
    {
        $p = DB::one('SELECT id, fornecedor, ativo FROM parceiros WHERE documento = ? ORDER BY ativo DESC, id LIMIT 1', [$emit['documento']]);
        if ($p) {
            if (!(int) $p['fornecedor'] || !(int) $p['ativo']) {
                DB::update('parceiros', ['fornecedor' => 1, 'ativo' => 1, 'motivo_inativacao' => null, 'inativado_em' => null, 'inativado_por' => null], 'id = ?', [(int) $p['id']]);
                Audit::record('parceiros', (int) $p['id'], 'EDITAR', ['fornecedor' => $p['fornecedor'], 'ativo' => $p['ativo']], ['fornecedor' => 1, 'ativo' => 1], 'Fornecedor de NF-e importada');
            }
            return (int) $p['id'];
        }
        return Parceiros::salvar(null, [
            'tipo_pessoa' => strlen((string) $emit['documento']) === 11 ? 'F' : 'J', 'nome' => $emit['nome'], 'fantasia' => $emit['fantasia'],
            'documento' => $emit['documento'], 'ie' => $emit['ie'], 'ie_indicador' => $emit['ie'] !== '' ? '1' : '9', 'fornecedor' => 1,
            'logradouro' => $emit['logradouro'], 'numero' => $emit['numero'], 'bairro' => $emit['bairro'], 'cidade' => $emit['cidade'],
            'uf' => $emit['uf'], 'cep' => $emit['cep'], 'codigo_municipio' => $emit['codigo_municipio'], 'telefone' => $emit['telefone'],
            'origem' => 'Importação de NF-e',
        ]);
    }

    /**
     * Cadastro rápido de produto a partir do item da nota (NCM e EAN do fornecedor; grupo tributário e categoria
     * de produtos com o mesmo NCM).
     * @param array<string,mixed> $it
     * @param array<string,mixed> $l
     * @return array<string,mixed>
     */
    private static function criarProduto(array $it, array $l): array
    {
        $tipo = ($l['novo_tipo'] ?? 'PRODUTO') === 'SERVICO' ? 'SERVICO' : 'PRODUTO';
        $ref = DB::one('SELECT categoria_id, grupo_tributario_id FROM produtos WHERE ncm = ? AND tipo = ? AND ativo = 1 ORDER BY grupo_tributario_id IS NULL, id LIMIT 1', [$it['ncm'], $tipo]) ?? [];
        if ($tipo === 'PRODUTO' && empty($ref['grupo_tributario_id'])) {
            $ref['grupo_tributario_id'] = DB::val("SELECT grupo_tributario_id FROM produtos WHERE tipo = 'PRODUTO' AND ativo = 1 AND grupo_tributario_id IS NOT NULL
                GROUP BY grupo_tributario_id ORDER BY COUNT(*) DESC LIMIT 1") ?? DB::val('SELECT id FROM grupos_tributarios WHERE ativo = 1 ORDER BY id LIMIT 1');
        }
        $unidade = mb_strtoupper(trim((string) ($l['novo_unidade'] ?? ''))) ?: self::unidade($it['ucom']);
        $id = ProdutosCadastro::salvar(null, [
            'tipo' => $tipo, 'codigo' => (string) ($l['novo_codigo'] ?? ''), 'nome' => trim((string) ($l['novo_nome'] ?? '')) ?: $it['descricao'],
            'unidade' => $unidade, 'ncm' => $tipo === 'PRODUTO' ? $it['ncm'] : '', 'gtin' => $it['ean'] ?? '', 'origem' => '0',
            'categoria_id' => $ref['categoria_id'] ?? null, 'grupo_tributario_id' => $ref['grupo_tributario_id'] ?? null,
            'controla_estoque' => $tipo === 'PRODUTO' ? '1' : '0',
        ], null, 'Cadastrado na importação da NF-e do fornecedor');
        return DB::one('SELECT id, codigo, nome, unidade, tipo, controla_estoque, ativo FROM produtos WHERE id = ?', [$id]) ?? [];
    }

    /** @param array<string,mixed> $l */
    private static function aprender(int $fornId, array $l, string $data): void
    {
        $it = $l['item'];
        if ($it['codigo'] === '') {
            return;
        }
        $un = $l['base'] === 'trib' ? $it['utrib'] : $it['ucom'];
        $q = $l['base'] === 'trib' ? $it['qtrib'] : $it['qcom'];
        $custo = Dec::mulDiv($it['vprod'] * 10_000, 100, max(1, $q));
        $ant = DB::one('SELECT id, produto_id, fator_conversao, unidade_fornecedor FROM produtos_fornecedores WHERE parceiro_id = ? AND codigo_fornecedor = ?', [$fornId, $it['codigo']]);
        $novo = ['produto_id' => (int) $l['produto']['id'], 'unidade_fornecedor' => mb_substr($un, 0, 6), 'fator_conversao' => Dec::fromE4($l['fator']),
            'ultimo_custo' => Dec::fromE4(Dec::mulDiv($custo, 10_000, $l['fator'])), 'ultima_compra_em' => $data];
        if ($ant) {
            DB::update('produtos_fornecedores', $novo, 'id = ?', [(int) $ant['id']]);
        } else {
            DB::insert('produtos_fornecedores', $novo + ['parceiro_id' => $fornId, 'codigo_fornecedor' => $it['codigo']]);
        }
        if (!$ant || (int) $ant['produto_id'] !== (int) $l['produto']['id'] || Dec::e4((string) $ant['fator_conversao']) !== $l['fator']) {
            Audit::record('produtos', (int) $l['produto']['id'], 'VINCULAR_FORNECEDOR', $ant ? ['produto_id' => $ant['produto_id'], 'fator' => $ant['fator_conversao']] : null,
                ['fornecedor_id' => $fornId, 'codigo_fornecedor' => $it['codigo'], 'unidade' => $un, 'fator' => Dec::fromE4($l['fator'])], 'Aprendido na importação de NF-e');
        }
    }

    private static function forma(string $tpag): ?int
    {
        // Formas que nascem pagas (dinheiro/PIX no caixa) não servem para duplicatas a pagar: ficam no boleto.
        $id = DB::val('SELECT id FROM formas_pagamento WHERE meio_nfe = ? AND ativo = 1 AND liquidacao_imediata = 0 ORDER BY ordem, id LIMIT 1', [$tpag])
            ?? DB::val('SELECT id FROM formas_pagamento WHERE tipo = ? AND ativo = 1 AND liquidacao_imediata = 0 ORDER BY ordem, id LIMIT 1', [self::TPAG[$tpag] ?? 'BOLETO'])
            ?? DB::val("SELECT id FROM formas_pagamento WHERE tipo = 'BOLETO' AND ativo = 1 ORDER BY id LIMIT 1");
        return $id !== null ? (int) $id : null;
    }

    private static function cnpjEmpresa(int $empresaId): ?string
    {
        $c = DB::val('SELECT cnpj FROM empresas_unidades WHERE id = ?', [$empresaId]) ?: DB::val('SELECT cnpj FROM empresas_unidades WHERE id = ?', [Empresa::raiz($empresaId)]);
        return $c ? (string) $c : null;
    }

    private static function ean(string $v): string
    {
        return preg_match('/^\d{8}$|^\d{12,14}$/', $v) ? $v : '';
    }

    /** Número do XML (ponto decimal) na escala informada, sem passar por float. */
    private static function num(string $v, int $scale): int
    {
        try {
            return Dec::toScaled(trim($v), $scale);
        } catch (\InvalidArgumentException|\OverflowException) {
            throw ValidationException::one('arquivo', sprintf('Valor numérico inválido no XML: "%s".', mb_substr($v, 0, 30)));
        }
    }
}
