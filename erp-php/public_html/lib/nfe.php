<?php
/**
 * Emissao de NF-e modelo 55 (layout 4.00) em homologacao, SEM assinatura e SEM transmissao.
 * Fora de escopo: assinatura digital (XMLDSig), comunicacao com a SEFAZ, NFC-e, ST/DIFAL/IPI.
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

const NFE_NS = 'http://www.portalfiscal.inf.br/nfe';
const UF_CODIGO = ['RO' => 11, 'AC' => 12, 'AM' => 13, 'RR' => 14, 'PA' => 15, 'AP' => 16, 'TO' => 17, 'MA' => 21,
    'PI' => 22, 'CE' => 23, 'RN' => 24, 'PB' => 25, 'PE' => 26, 'AL' => 27, 'SE' => 28, 'BA' => 29, 'MG' => 31,
    'ES' => 32, 'RJ' => 33, 'SP' => 35, 'PR' => 41, 'SC' => 42, 'RS' => 43, 'MS' => 50, 'MT' => 51, 'GO' => 52,
    'DF' => 53];
const TP_AMB = 2; // homologacao
const XNOME_DEST_HOMOLOG = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';
const NOTA_ESCOPO = ' Documento gerado em homologacao (tpAmb=2). Assinatura digital e transmissao a SEFAZ '
    . 'estao fora do escopo deste sistema. ';

/** Ganchos de falha apenas para a suite de testes (ERP_TEST_FAULTS=1 no ambiente do servidor de testes). */
function test_fault(string $ponto): void
{
    if (getenv('ERP_TEST_FAULTS') === '1' && ($_SERVER['HTTP_X_TEST_FAULT'] ?? '') === $ponto) {
        throw new RuntimeException('falha simulada: segredo interno /etc/passwd');
    }
}

function _empresa_configurada(array $e): bool
{
    return $e['cnpj'] !== '' && $e['razao_social'] !== '' && isset(UF_CODIGO[$e['uf']])
        && strlen($e['cod_municipio']) === 7;
}

function _validar_codigos_crt(array $prod, int $crt): void
{
    $cst = $prod['cst_icms'];
    if ($crt === 3 && !in_array($cst, ICMS_CST, true)) {
        throw new ApiError(422, "produto {$prod['codigo']}: CSOSN $cst incompativel com CRT 3; use CST "
            . implode(', ', ICMS_CST));
    }
    if (($crt === 1 || $crt === 2) && !in_array($cst, ICMS_CSOSN, true)) {
        throw new ApiError(422, "produto {$prod['codigo']}: CST $cst incompativel com CRT $crt; use CSOSN "
            . implode(', ', ICMS_CSOSN));
    }
}

/**
 * Tributos do item (modelo simplificado: aliquota ad valorem sobre vProd).
 * Grupos sem valor (ICMS 40/41/50, ICMSSN, PIS/COFINS NT) tem base, aliquota e valor zerados.
 */
function _impostos(array $prod, int $base, int $crt): array
{
    $cst = $prod['cst_icms'];
    if ($crt === 3) {
        $icms = ['grupo' => 'CST', 'cod' => $cst];
        if ($cst === '00') {
            $icms += ['base' => $base, 'aliq' => (float)$prod['aliq_icms'],
                'valor' => calc_aliquota($base, (float)$prod['aliq_icms'])];
        } else {
            $icms += ['base' => 0, 'aliq' => 0.0, 'valor' => 0];
        }
    } else {
        $icms = ['grupo' => 'CSOSN', 'cod' => $cst, 'base' => 0, 'aliq' => 0.0, 'valor' => 0];
    }
    $pc = function (string $cod, float $aliq) use ($base): array {
        if (in_array($cod, PIS_COFINS_NT, true)) {
            return ['cod' => $cod, 'base' => 0, 'aliq' => 0.0, 'valor' => 0];
        }
        return ['cod' => $cod, 'base' => $base, 'aliq' => $aliq, 'valor' => calc_aliquota($base, $aliq)];
    };
    return ['icms' => $icms, 'pis' => $pc($prod['cst_pis'], (float)$prod['aliq_pis']),
        'cofins' => $pc($prod['cst_cofins'], (float)$prod['aliq_cofins'])];
}

function _p4(float $aliq): string
{
    return sprintf('%.4f', $aliq);
}

/** Construtor de XML com namespace padrao da NF-e. */
final class NfeXml
{
    public DOMDocument $doc;

    public function __construct()
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
    }

    public function el(?DOMElement $parent, string $tag, string|int|null $text = null, array $attrs = []): DOMElement
    {
        $e = $this->doc->createElementNS(NFE_NS, $tag);
        foreach ($attrs as $k => $v) {
            $e->setAttribute($k, (string)$v);
        }
        if ($text !== null) {
            $e->appendChild($this->doc->createTextNode((string)$text));
        }
        ($parent ?? $this->doc)->appendChild($e);
        return $e;
    }
}

function _xml_icms(NfeXml $x, DOMElement $imposto, array $icms): void
{
    $g = $x->el($imposto, 'ICMS');
    if ($icms['grupo'] === 'CST') {
        if ($icms['cod'] === '00') {
            $e = $x->el($g, 'ICMS00');
            $x->el($e, 'orig', 0);
            $x->el($e, 'CST', '00');
            $x->el($e, 'modBC', 3);
            $x->el($e, 'vBC', money($icms['base']));
            $x->el($e, 'pICMS', _p4($icms['aliq']));
            $x->el($e, 'vICMS', money($icms['valor']));
        } else {
            $e = $x->el($g, 'ICMS40');
            $x->el($e, 'orig', 0);
            $x->el($e, 'CST', $icms['cod']);
        }
    } else {
        $e = $x->el($g, 'ICMSSN102');
        $x->el($e, 'orig', 0);
        $x->el($e, 'CSOSN', $icms['cod']);
    }
}

function _xml_pis_cofins(NfeXml $x, DOMElement $imposto, string $nome, array $t): void
{
    $g = $x->el($imposto, $nome);
    $cod = $t['cod'];
    if ($cod === '01' || $cod === '02') {
        $e = $x->el($g, "{$nome}Aliq");
        $x->el($e, 'CST', $cod);
        $x->el($e, 'vBC', money($t['base']));
        $x->el($e, "p$nome", _p4($t['aliq']));
        $x->el($e, "v$nome", money($t['valor']));
    } elseif (in_array($cod, PIS_COFINS_NT, true)) {
        $e = $x->el($g, "{$nome}NT");
        $x->el($e, 'CST', $cod);
    } else {
        $e = $x->el($g, "{$nome}Outr");
        $x->el($e, 'CST', $cod);
        $x->el($e, 'vBC', money($t['base']));
        $x->el($e, "p$nome", _p4($t['aliq']));
        $x->el($e, "v$nome", money($t['valor']));
    }
}

/** Monta o XML 4.00 (mesma ordem de elementos da versao Python). */
function montar_xml(array $emp, array $parc, array $itens, string $chave, int $numero, string $dhEmi,
                    string $naturezaOp, string $formaPag, int $total): string
{
    $x = new NfeXml();
    $root = $x->el(null, 'NFe');
    $inf = $x->el($root, 'infNFe', null, ['versao' => '4.00', 'Id' => 'NFe' . $chave]);
    $ide = $x->el($inf, 'ide');
    $x->el($ide, 'cUF', UF_CODIGO[$emp['uf']]);
    $x->el($ide, 'cNF', substr($chave, 35, 8));
    $x->el($ide, 'natOp', $naturezaOp);
    $x->el($ide, 'mod', 55);
    $x->el($ide, 'serie', $emp['serie_nfe']);
    $x->el($ide, 'nNF', $numero);
    $x->el($ide, 'dhEmi', $dhEmi);
    $x->el($ide, 'tpNF', 1);
    $x->el($ide, 'idDest', ($parc['uf'] === '' || $parc['uf'] === $emp['uf']) ? 1 : 2);
    $x->el($ide, 'cMunFG', $emp['cod_municipio']);
    $x->el($ide, 'tpImp', 1);
    $x->el($ide, 'tpEmis', 1);
    $x->el($ide, 'cDV', $chave[43]);
    $x->el($ide, 'tpAmb', TP_AMB);
    $x->el($ide, 'finNFe', 1);
    $x->el($ide, 'indFinal', 1);
    $x->el($ide, 'indPres', 1);
    $x->el($ide, 'procEmi', 0);
    $x->el($ide, 'verProc', 'ERP-Controladoria 1.0');

    $emit = $x->el($inf, 'emit');
    $x->el($emit, 'CNPJ', $emp['cnpj']);
    $x->el($emit, 'xNome', $emp['razao_social']);
    if ($emp['nome_fantasia'] !== '') {
        $x->el($emit, 'xFant', $emp['nome_fantasia']);
    }
    $en = $x->el($emit, 'enderEmit');
    $x->el($en, 'xLgr', $emp['logradouro'] ?: 'NAO INFORMADO');
    $x->el($en, 'nro', $emp['numero'] ?: 'S/N');
    $x->el($en, 'xBairro', $emp['bairro'] ?: 'NAO INFORMADO');
    $x->el($en, 'cMun', $emp['cod_municipio']);
    $x->el($en, 'xMun', $emp['municipio'] ?: 'NAO INFORMADO');
    $x->el($en, 'UF', $emp['uf']);
    if ($emp['cep'] !== '') {
        $x->el($en, 'CEP', $emp['cep']);
    }
    $x->el($emit, 'IE', $emp['ie']); // obrigatoria (validada em emitir); "ISENTO" apenas se informado
    $x->el($emit, 'CRT', $emp['crt']);

    $dest = $x->el($inf, 'dest');
    $x->el($dest, strlen($parc['cpf_cnpj']) === 11 ? 'CPF' : 'CNPJ', $parc['cpf_cnpj']);
    $x->el($dest, 'xNome', TP_AMB === 2 ? XNOME_DEST_HOMOLOG : $parc['nome']);
    $ed = $x->el($dest, 'enderDest');
    $x->el($ed, 'xLgr', $parc['logradouro'] ?: 'NAO INFORMADO');
    $x->el($ed, 'nro', $parc['numero'] ?: 'S/N');
    $x->el($ed, 'xBairro', $parc['bairro'] ?: 'NAO INFORMADO');
    $x->el($ed, 'cMun', $parc['cod_municipio'] ?: $emp['cod_municipio']);
    $x->el($ed, 'xMun', $parc['municipio'] ?: ($emp['municipio'] ?: 'NAO INFORMADO'));
    $x->el($ed, 'UF', $parc['uf'] ?: $emp['uf']);
    if ($parc['cep'] !== '') {
        $x->el($ed, 'CEP', $parc['cep']);
    }
    $x->el($dest, 'indIEDest', $parc['ind_ie_dest']);
    if ((int)$parc['ind_ie_dest'] === 1) {
        $x->el($dest, 'IE', $parc['ie']);
    }
    if ($parc['email'] !== '') {
        $x->el($dest, 'email', $parc['email']);
    }

    $tot = ['vBC' => 0, 'vICMS' => 0, 'vProd' => 0, 'vPIS' => 0, 'vCOFINS' => 0];
    foreach ($itens as $i => $it) {
        $p = $it['produto'];
        $t = $it['impostos'];
        $det = $x->el($inf, 'det', null, ['nItem' => $i + 1]);
        $pr = $x->el($det, 'prod');
        $x->el($pr, 'cProd', $p['codigo']);
        $x->el($pr, 'cEAN', 'SEM GTIN');
        $x->el($pr, 'xProd', $p['descricao']);
        $x->el($pr, 'NCM', $p['ncm']);
        $x->el($pr, 'CFOP', $p['cfop']);
        $x->el($pr, 'uCom', $p['unidade']);
        $x->el($pr, 'qCom', fmt4($it['qtd4']));
        $x->el($pr, 'vUnCom', money($it['valor_unit_cents']));
        $x->el($pr, 'vProd', money($it['valor_cents']));
        $x->el($pr, 'cEANTrib', 'SEM GTIN');
        $x->el($pr, 'uTrib', $p['unidade']);
        $x->el($pr, 'qTrib', fmt4($it['qtd4']));
        $x->el($pr, 'vUnTrib', money($it['valor_unit_cents']));
        $x->el($pr, 'indTot', 1);
        $imp = $x->el($det, 'imposto');
        _xml_icms($x, $imp, $t['icms']);
        _xml_pis_cofins($x, $imp, 'PIS', $t['pis']);
        _xml_pis_cofins($x, $imp, 'COFINS', $t['cofins']);
        $tot['vBC'] += $t['icms']['base'];
        $tot['vICMS'] += $t['icms']['valor'];
        $tot['vProd'] += $it['valor_cents'];
        $tot['vPIS'] += $t['pis']['valor'];
        $tot['vCOFINS'] += $t['cofins']['valor'];
    }

    $icmstot = $x->el($x->el($inf, 'total'), 'ICMSTot');
    foreach (['vBC', 'vICMS'] as $tag) {
        $x->el($icmstot, $tag, money($tot[$tag]));
    }
    foreach (['vICMSDeson', 'vFCP', 'vBCST', 'vST', 'vFCPST', 'vFCPSTRet'] as $tag) {
        $x->el($icmstot, $tag, '0.00');
    }
    $x->el($icmstot, 'vProd', money($tot['vProd']));
    foreach (['vFrete', 'vSeg', 'vDesc', 'vII', 'vIPI', 'vIPIDevol'] as $tag) {
        $x->el($icmstot, $tag, '0.00');
    }
    $x->el($icmstot, 'vPIS', money($tot['vPIS']));
    $x->el($icmstot, 'vCOFINS', money($tot['vCOFINS']));
    $x->el($icmstot, 'vOutro', '0.00');
    $x->el($icmstot, 'vNF', money($total));

    $x->el($x->el($inf, 'transp'), 'modFrete', 9);
    $dp = $x->el($x->el($inf, 'pag'), 'detPag');
    $x->el($dp, 'tPag', $formaPag);
    $x->el($dp, 'vPag', money($total));

    // O comentario fica fora de <NFe> (apos a declaracao XML) para nao alterar o conteudo do documento.
    return '<?xml version="1.0" encoding="UTF-8"?>' . '<!--' . NOTA_ESCOPO . '-->' . $x->doc->saveXML($root);
}

function _gerar_chave(array $emp, int $numero, DateTimeInterface $agora): string
{
    $base = sprintf('%02d', UF_CODIGO[$emp['uf']]) . $agora->format('ym') . $emp['cnpj'] . '55'
        . sprintf('%03d', $emp['serie_nfe']) . sprintf('%09d', $numero) . '1'
        . sprintf('%08d', random_int(0, 99_999_999));
    return $base . chave_dv($base);
}

/** Emissao atomica (a transacao BEGIN IMMEDIATE da requisicao serializa numeracao entre processos). */
function emitir_nfe(array $d): array
{
    $emp = obter_empresa();
    if (!_empresa_configurada($emp)) {
        throw new ApiError(409, 'empresa nao configurada: preencha PUT /api/empresa antes de emitir');
    }
    if ($emp['ie'] === '') {
        throw new ApiError(422, "IE da empresa obrigatoria para emitir NF-e (informe a IE ou 'ISENTO')");
    }
    $crt = (int)$emp['crt'];
    $parc = get_or_404('parceiros', $d['parceiro_id'], 'parceiro');
    if ((int)$parc['ind_ie_dest'] === 1 && $parc['ie'] === '') {
        throw new ApiError(422, 'destinatario contribuinte (ind_ie_dest=1) exige IE no cadastro do parceiro');
    }
    $itens = [];
    foreach ($d['itens'] as $it) {
        $prod = get_or_404('produtos', $it['produto_id'], 'produto');
        _validar_codigos_crt($prod, $crt);
        $unit = $it['valor_unit_cents'] ?? (int)$prod['preco_cents'];
        if ($unit <= 0) {
            throw new ApiError(422, "produto {$prod['codigo']} sem preco; informe valor_unit_cents");
        }
        [$mant, $exp] = dec_parse($it['qtd']);
        if ($exp < -4) {
            throw new ApiError(422, 'qtd admite no maximo 4 casas decimais');
        }
        $qtd4s = big_scale_round($mant, $exp + 4); // qtd * 10^4 (exato)
        $valorS = big_scale_round(big_mul($qtd4s, (string)$unit), -4);
        if ($valorS === '0') {
            throw new ApiError(422, 'valor do item deve ser positivo');
        }
        if (big_gt($valorS, MAX_CENTS)) {
            throw new ApiError(422, "valor do item {$prod['codigo']} excede o limite permitido");
        }
        $valor = (int)$valorS;
        $qtd4 = (int)$qtd4s;
        $itens[] = ['produto' => $prod, 'qtd4' => $qtd4, 'qtd' => $qtd4 / 10000, 'valor_unit_cents' => $unit,
            'valor_cents' => $valor, 'impostos' => _impostos($prod, $valor, $crt)];
    }
    $total = 0;
    foreach ($itens as $i) {
        $total += $i['valor_cents'];
    }
    if ($total > MAX_CENTS) {
        throw new ApiError(422, 'valor total da NF-e excede o limite permitido');
    }

    $numero = (int)$emp['prox_numero_nfe'];
    q('UPDATE empresa SET prox_numero_nfe = prox_numero_nfe + 1 WHERE id = 1');
    $agora = new DateTimeImmutable('now', new DateTimeZone('-03:00'));
    $chave = _gerar_chave($emp, $numero, $agora);
    $dhEmi = $agora->format('Y-m-d\TH:i:sP');
    $xml = montar_xml($emp, $parc, $itens, $chave, $numero, $dhEmi, $d['natureza_op'], $d['forma_pag'], $total);

    try {
        q("INSERT INTO nfes (numero, serie, chave, dh_emi, parceiro_id, natureza_op, valor_total_cents, status, xml)"
            . " VALUES (?,?,?,?,?,?,?,'GERADA',?)",
            [$numero, $emp['serie_nfe'], $chave, $dhEmi, $parc['id'], $d['natureza_op'], $total, $xml]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, "numero $numero/serie {$emp['serie_nfe']} ja utilizado; ajuste o proximo numero");
    }
    $nfeId = last_id();
    $impostoTotal = 0;
    $st = db()->prepare('INSERT INTO nfe_itens (nfe_id, produto_id, qtd, valor_unit_cents, valor_cents, icms_base_cents,'
        . ' icms_valor_cents, pis_base_cents, pis_valor_cents, cofins_base_cents, cofins_valor_cents)'
        . ' VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($itens as $it) {
        $t = $it['impostos'];
        $st->execute([$nfeId, $it['produto']['id'], float_repr($it['qtd']), $it['valor_unit_cents'], $it['valor_cents'],
            $t['icms']['base'], $t['icms']['valor'], $t['pis']['base'], $t['pis']['valor'],
            $t['cofins']['base'], $t['cofins']['valor']]);
        $impostoTotal += $t['icms']['valor'] + $t['pis']['valor'] + $t['cofins']['valor'];
    }

    q("INSERT INTO titulos (tipo, parceiro_id, descricao, valor_cents, vencimento, nfe_id) VALUES ('RECEBER',?,?,?,?,?)",
        [$parc['id'], "NF-e $numero/{$emp['serie_nfe']}", $total, $d['vencimento'], $nfeId]);

    $dataEmi = substr($dhEmi, 0, 10);
    criar_lancamento($dataEmi, "Venda NF-e $numero", 'NFE', $nfeId, [
        ['conta_id' => conta_por_codigo(COD_CLIENTES), 'tipo' => 'D', 'valor_cents' => $total],
        ['conta_id' => conta_por_codigo(COD_RECEITA), 'tipo' => 'C', 'valor_cents' => $total]]);
    test_fault('nfe_lancamento_2');
    if ($impostoTotal > 0) {
        criar_lancamento($dataEmi, "Tributos NF-e $numero", 'NFE', $nfeId, [
            ['conta_id' => conta_por_codigo(COD_DEDUCOES), 'tipo' => 'D', 'valor_cents' => $impostoTotal],
            ['conta_id' => conta_por_codigo(COD_IMPOSTOS), 'tipo' => 'C', 'valor_cents' => $impostoTotal]]);
    }
    return obter_nfe($nfeId);
}

function obter_nfe(int $id): array
{
    $n = get_or_404('nfes', $id, 'nfe');
    unset($n['xml']);
    $n['itens'] = q_all('SELECT * FROM nfe_itens WHERE nfe_id = ? ORDER BY id', [$id]);
    $t = q_val('SELECT id FROM titulos WHERE nfe_id = ?', [$id]);
    $n['titulo_id'] = $t === null ? null : (int)$t;
    return $n;
}

function listar_nfes(): array
{
    return q_all('SELECT id, numero, serie, chave, dh_emi, parceiro_id, natureza_op, valor_total_cents, status'
        . ' FROM nfes ORDER BY id');
}

/** @return array{0:string,1:string} [xml, chave] */
function obter_xml_nfe(int $id): array
{
    $n = get_or_404('nfes', $id, 'nfe');
    return [$n['xml'], $n['chave']];
}
