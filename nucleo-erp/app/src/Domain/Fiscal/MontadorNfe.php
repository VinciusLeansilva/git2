<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DOMDocument;
use DOMElement;
use DOMNode;
use Erp\Support\Dec;

/**
 * Monta o XML da NF-e modelo 55, leiaute 4.00 (PL_009_V4), a partir da nota já calculada pelo Emissor.
 * Só serializa: nenhum cálculo de negócio acontece aqui além da soma dos totais (MontadorNfe::totais),
 * que é a mesma usada para gravar a nota. Valores em centavos, quantidades em milésimos, alíquotas em escala 4.
 */
final class MontadorNfe
{
    public const NS = 'http://www.portalfiscal.inf.br/nfe';
    public const VERSAO = '4.00';
    public const VER_PROC = 'Nucleo ERP 1.0';

    /**
     * Totais da nota (grupo ICMSTot) somados dos itens.
     * @param list<array<string,mixed>> $itens
     * @return array{vBC:int,vICMS:int,vProd:int,vFrete:int,vDesc:int,vIPI:int,vPIS:int,vCOFINS:int,vOutro:int,vNF:int}
     */
    public static function totais(array $itens): array
    {
        $t = ['vBC' => 0, 'vICMS' => 0, 'vProd' => 0, 'vFrete' => 0, 'vDesc' => 0, 'vIPI' => 0, 'vPIS' => 0, 'vCOFINS' => 0, 'vOutro' => 0, 'vNF' => 0];
        foreach ($itens as $it) {
            $t['vBC'] += (int) $it['icms']['vBC'];
            $t['vICMS'] += (int) $it['icms']['vICMS'];
            $t['vProd'] += (int) $it['vProd'];
            $t['vFrete'] += (int) $it['vFrete'];
            $t['vDesc'] += (int) $it['vDesc'];
            $t['vOutro'] += (int) $it['vOutro'];
            $t['vIPI'] += (int) ($it['ipi']['v'] ?? 0);
            $t['vPIS'] += (int) $it['pis']['v'];
            $t['vCOFINS'] += (int) $it['cofins']['v'];
        }
        $t['vNF'] = $t['vProd'] - $t['vDesc'] + $t['vFrete'] + $t['vOutro'] + $t['vIPI'];
        return $t;
    }

    /** @param array<string,mixed> $n nota normalizada (Emissor) */
    public static function xml(array $n): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;
        $nfe = self::el($doc, $doc, 'NFe');
        $inf = self::el($doc, $nfe, 'infNFe', null, ['versao' => self::VERSAO, 'Id' => 'NFe' . $n['chave']]);

        $ide = self::el($doc, $inf, 'ide');
        self::campos($doc, $ide, [
            'cUF' => $n['cUF'], 'cNF' => $n['cNF'], 'natOp' => Texto::limpar($n['natOp'], 60), 'mod' => 55, 'serie' => $n['serie'],
            'nNF' => $n['nNF'], 'dhEmi' => $n['dhEmi'], 'tpNF' => (int) ($n['tpNF'] ?? 1), 'idDest' => $n['idDest'], 'cMunFG' => $n['cMunFG'], 'tpImp' => 1,
            'tpEmis' => 1, 'cDV' => substr((string) $n['chave'], -1), 'tpAmb' => $n['tpAmb'], 'finNFe' => (int) ($n['finNFe'] ?? 1), 'indFinal' => $n['indFinal'],
            'indPres' => $n['indPres'], 'indIntermed' => in_array((int) $n['indPres'], [2, 3, 4, 9], true) ? 0 : null,
            'procEmi' => 0, 'verProc' => self::VER_PROC,
        ]);
        foreach ($n['NFref'] ?? [] as $ref) {
            // Retorno de industrialização/conserto: referencia a NF-e de remessa recebida.
            self::el($doc, self::el($doc, $ide, 'NFref'), 'refNFe', (string) $ref);
        }

        $e = $n['emit'];
        $emit = self::el($doc, $inf, 'emit');
        self::el($doc, $emit, 'CNPJ', $e['CNPJ']);
        self::el($doc, $emit, 'xNome', Texto::limpar($e['xNome'], 60));
        self::opcional($doc, $emit, 'xFant', Texto::limpar($e['xFant'] ?? '', 60));
        self::endereco($doc, self::el($doc, $emit, 'enderEmit'), $e['ender'], true);
        self::el($doc, $emit, 'IE', $e['IE']);
        if (!empty($e['IM']) && !empty($e['CNAE'])) {
            self::el($doc, $emit, 'IM', Texto::limpar($e['IM'], 15));
            self::el($doc, $emit, 'CNAE', $e['CNAE']);
        }
        self::el($doc, $emit, 'CRT', $e['CRT']);

        $d = $n['dest'];
        $dest = self::el($doc, $inf, 'dest');
        self::el($doc, $dest, strlen((string) $d['doc']) === 11 ? 'CPF' : 'CNPJ', $d['doc']);
        self::el($doc, $dest, 'xNome', (int) $n['tpAmb'] === 2 ? Tabelas::DEST_HOMOLOGACAO : Texto::limpar($d['xNome'], 60));
        self::endereco($doc, self::el($doc, $dest, 'enderDest'), $d['ender'], false);
        self::el($doc, $dest, 'indIEDest', $d['indIEDest']);
        if ((int) $d['indIEDest'] === 1) {
            self::el($doc, $dest, 'IE', $d['IE']);
        }
        self::opcional($doc, $dest, 'email', Texto::limpar($d['email'] ?? '', 60));

        foreach ((array) ($n['autXML'] ?? []) as $doc2) {
            self::el($doc, self::el($doc, $inf, 'autXML'), strlen((string) $doc2) === 11 ? 'CPF' : 'CNPJ', $doc2);
        }

        foreach ($n['itens'] as $i => $it) {
            self::item($doc, self::el($doc, $inf, 'det', null, ['nItem' => (string) ($i + 1)]), $it);
        }

        $t = self::totais($n['itens']);
        $tot = self::el($doc, self::el($doc, $inf, 'total'), 'ICMSTot');
        self::campos($doc, $tot, [
            'vBC' => self::m($t['vBC']), 'vICMS' => self::m($t['vICMS']), 'vICMSDeson' => '0.00', 'vFCP' => '0.00', 'vBCST' => '0.00',
            'vST' => '0.00', 'vFCPST' => '0.00', 'vFCPSTRet' => '0.00', 'vProd' => self::m($t['vProd']), 'vFrete' => self::m($t['vFrete']),
            'vSeg' => '0.00', 'vDesc' => self::m($t['vDesc']), 'vII' => '0.00', 'vIPI' => self::m($t['vIPI']), 'vIPIDevol' => '0.00',
            'vPIS' => self::m($t['vPIS']), 'vCOFINS' => self::m($t['vCOFINS']), 'vOutro' => self::m($t['vOutro']), 'vNF' => self::m($t['vNF']),
        ]);

        self::transporte($doc, $inf, (array) $n['transp']);

        if (!empty($n['cobr']['dup'])) {
            $cobr = self::el($doc, $inf, 'cobr');
            $f = $n['cobr']['fat'];
            self::campos($doc, self::el($doc, $cobr, 'fat'), [
                'nFat' => Texto::limpar($f['nFat'], 60), 'vOrig' => self::m($f['vOrig']), 'vDesc' => self::m($f['vDesc']), 'vLiq' => self::m($f['vLiq']),
            ]);
            foreach ($n['cobr']['dup'] as $dup) {
                self::campos($doc, self::el($doc, $cobr, 'dup'), ['nDup' => $dup['nDup'], 'dVenc' => $dup['dVenc'], 'vDup' => self::m($dup['vDup'])]);
            }
        }

        $pag = self::el($doc, $inf, 'pag');
        foreach ($n['pag'] as $p) {
            $dp = self::el($doc, $pag, 'detPag');
            self::el($doc, $dp, 'indPag', $p['indPag']);
            self::el($doc, $dp, 'tPag', $p['tPag']);
            if ($p['tPag'] === '99') {
                self::el($doc, $dp, 'xPag', Texto::limpar($p['xPag'] ?? 'Outros', 60) ?: 'Outros');
            }
            self::el($doc, $dp, 'vPag', self::m($p['vPag']));
            if (in_array($p['tPag'], ['03', '04'], true)) {
                self::el($doc, self::el($doc, $dp, 'card'), 'tpIntegra', 2);
            }
        }

        $fisco = Texto::limpar($n['infAdic']['infAdFisco'] ?? '', 2000);
        $cpl = Texto::limpar($n['infAdic']['infCpl'] ?? '', 5000);
        if ($fisco !== '' || $cpl !== '') {
            $adic = self::el($doc, $inf, 'infAdic');
            self::opcional($doc, $adic, 'infAdFisco', $fisco);
            self::opcional($doc, $adic, 'infCpl', $cpl);
        }

        if (!empty($n['infRespTec']['CNPJ'])) {
            $r = $n['infRespTec'];
            self::campos($doc, self::el($doc, $inf, 'infRespTec'), [
                'CNPJ' => $r['CNPJ'], 'xContato' => Texto::limpar($r['xContato'], 60), 'email' => Texto::limpar($r['email'], 60), 'fone' => $r['fone'],
            ]);
        }
        return (string) $doc->saveXML($doc->documentElement);
    }

    /** @param array<string,mixed> $it */
    private static function item(DOMDocument $doc, DOMElement $det, array $it): void
    {
        $prod = self::el($doc, $det, 'prod');
        $qCom = Dec::fromScaled((int) $it['qCom'] * 10, 4);
        $vUn = Dec::fromScaled((int) $it['vUnCom'], 2);
        // Unidade tributável (ex.: venda em CJ, tributação em UN; chapa em PC, tributação em KG): qTrib = qCom × fator.
        $fator = (int) ($it['fatorTrib'] ?? 1_000_000);
        $uTrib = Texto::limpar((string) (($it['uTrib'] ?? '') ?: $it['uCom']), 6);
        if ($fator === 1_000_000 && $uTrib === Texto::limpar($it['uCom'], 6)) {
            [$qTrib, $vUnTrib] = [$qCom, $vUn];
        } else {
            $q4 = self::qTrib4((int) $it['qCom'], $fator);
            $qTrib = Dec::fromScaled($q4, 4);
            $vUnTrib = self::divisao((int) $it['vProd'] * 100, $q4, 10);
        }
        self::campos($doc, $prod, [
            'cProd' => Texto::limpar($it['cProd'], 60), 'cEAN' => $it['cEAN'], 'xProd' => Texto::limpar($it['xProd'], 120), 'NCM' => $it['NCM'],
            'CEST' => $it['CEST'] ?: null, 'CFOP' => $it['CFOP'], 'uCom' => Texto::limpar($it['uCom'], 6), 'qCom' => $qCom, 'vUnCom' => $vUn,
            'vProd' => self::m($it['vProd']), 'cEANTrib' => $it['cEAN'], 'uTrib' => $uTrib, 'qTrib' => $qTrib, 'vUnTrib' => $vUnTrib,
            'vFrete' => $it['vFrete'] > 0 ? self::m($it['vFrete']) : null, 'vDesc' => $it['vDesc'] > 0 ? self::m($it['vDesc']) : null,
            'vOutro' => $it['vOutro'] > 0 ? self::m($it['vOutro']) : null, 'indTot' => 1,
            'xPed' => !empty($it['xPed']) ? Texto::limpar($it['xPed'], 15) : null, 'nItemPed' => !empty($it['xPed']) && !empty($it['nItemPed']) ? $it['nItemPed'] : null,
        ]);

        $imp = self::el($doc, $det, 'imposto');
        $icms = $it['icms'];
        $cst = (string) $icms['cst'];
        $g = self::el($doc, $imp, 'ICMS');
        if (Tabelas::ehCsosn($cst)) {
            $tag = match ($cst) {
                '101' => 'ICMSSN101', '102', '103', '300', '400' => 'ICMSSN102', '500' => 'ICMSSN500', default => 'ICMSSN900',
            };
            $sn = self::el($doc, $g, $tag);
            self::el($doc, $sn, 'orig', $icms['orig']);
            self::el($doc, $sn, 'CSOSN', $cst);
            if ($cst === '101') {
                self::el($doc, $sn, 'pCredSN', self::p($icms['pCredSN']));
                self::el($doc, $sn, 'vCredICMSSN', self::m($icms['vCredICMSSN']));
            }
        } else {
            $tag = match ($cst) { '00' => 'ICMS00', '20' => 'ICMS20', '40', '41', '50' => 'ICMS40', '60' => 'ICMS60', default => 'ICMS90' };
            $gi = self::el($doc, $g, $tag);
            self::el($doc, $gi, 'orig', $icms['orig']);
            self::el($doc, $gi, 'CST', $cst);
            if ($tag === 'ICMS00' || $tag === 'ICMS20' || ($tag === 'ICMS90' && $icms['pICMS'] > 0)) {
                self::el($doc, $gi, 'modBC', 3);
                if ($tag === 'ICMS20') {
                    self::el($doc, $gi, 'pRedBC', self::p($icms['pRedBC']));
                    self::el($doc, $gi, 'vBC', self::m($icms['vBC']));
                } else {
                    self::el($doc, $gi, 'vBC', self::m($icms['vBC']));
                    if ($tag === 'ICMS90') {
                        self::opcional($doc, $gi, 'pRedBC', $icms['pRedBC'] > 0 ? self::p($icms['pRedBC']) : '');
                    }
                }
                self::el($doc, $gi, 'pICMS', self::p($icms['pICMS']));
                self::el($doc, $gi, 'vICMS', self::m($icms['vICMS']));
            }
        }

        if (!empty($it['ipi'])) {
            $ipi = self::el($doc, $imp, 'IPI');
            self::el($doc, $ipi, 'cEnq', $it['ipi']['cEnq']);
            if ($it['ipi']['trib']) {
                self::campos($doc, self::el($doc, $ipi, 'IPITrib'), [
                    'CST' => $it['ipi']['cst'], 'vBC' => self::m($it['ipi']['vBC']), 'pIPI' => self::p($it['ipi']['p']), 'vIPI' => self::m($it['ipi']['v']),
                ]);
            } else {
                self::el($doc, self::el($doc, $ipi, 'IPINT'), 'CST', $it['ipi']['cst']);
            }
        }

        foreach (['PIS' => $it['pis'], 'COFINS' => $it['cofins']] as $nome => $c) {
            $gc = self::el($doc, self::el($doc, $imp, $nome), $nome . $c['grupo']);
            self::el($doc, $gc, 'CST', $c['cst']);
            if ($c['grupo'] !== 'NT') {
                self::el($doc, $gc, 'vBC', self::m($c['vBC']));
                self::el($doc, $gc, 'p' . $nome, self::p($c['p']));
                self::el($doc, $gc, 'v' . $nome, self::m($c['v']));
            }
        }
        self::opcional($doc, $det, 'infAdProd', Texto::limpar($it['infAdProd'] ?? '', 500));
    }

    /** @param array<string,mixed> $t */
    private static function transporte(DOMDocument $doc, DOMElement $inf, array $t): void
    {
        $transp = self::el($doc, $inf, 'transp');
        self::el($doc, $transp, 'modFrete', (int) ($t['modFrete'] ?? 9));
        if (!empty($t['transporta']['doc'])) {
            $tr = $t['transporta'];
            $g = self::el($doc, $transp, 'transporta');
            self::el($doc, $g, strlen((string) $tr['doc']) === 11 ? 'CPF' : 'CNPJ', $tr['doc']);
            self::opcional($doc, $g, 'xNome', Texto::limpar($tr['xNome'] ?? '', 60));
            self::opcional($doc, $g, 'IE', (string) ($tr['IE'] ?? ''));
            self::opcional($doc, $g, 'xEnder', Texto::limpar($tr['xEnder'] ?? '', 60));
            self::opcional($doc, $g, 'xMun', Texto::limpar($tr['xMun'] ?? '', 60));
            self::opcional($doc, $g, 'UF', (string) ($tr['UF'] ?? ''));
        }
        $v = (array) ($t['vol'] ?? []);
        if (($v['qVol'] ?? 0) > 0 || ($v['pesoB'] ?? 0) > 0 || ($v['pesoL'] ?? 0) > 0) {
            $vol = self::el($doc, $transp, 'vol');
            self::opcional($doc, $vol, 'qVol', ($v['qVol'] ?? 0) > 0 ? (string) $v['qVol'] : '');
            self::opcional($doc, $vol, 'esp', Texto::limpar($v['esp'] ?? '', 60));
            self::opcional($doc, $vol, 'marca', Texto::limpar($v['marca'] ?? '', 60));
            self::opcional($doc, $vol, 'pesoL', ($v['pesoL'] ?? 0) > 0 ? Dec::qty((int) $v['pesoL']) : '');
            self::opcional($doc, $vol, 'pesoB', ($v['pesoB'] ?? 0) > 0 ? Dec::qty((int) $v['pesoB']) : '');
        }
    }

    /** @param array<string,mixed> $e */
    private static function endereco(DOMDocument $doc, DOMElement $g, array $e, bool $emitente): void
    {
        self::el($doc, $g, 'xLgr', Texto::limpar($e['xLgr'], 60));
        self::el($doc, $g, 'nro', Texto::limpar($e['nro'] ?: 'S/N', 60));
        self::opcional($doc, $g, 'xCpl', Texto::limpar($e['xCpl'] ?? '', 60));
        self::el($doc, $g, 'xBairro', Texto::limpar($e['xBairro'], 60));
        self::el($doc, $g, 'cMun', $e['cMun']);
        self::el($doc, $g, 'xMun', Texto::limpar($e['xMun'], 60));
        self::el($doc, $g, 'UF', $e['UF']);
        if ($emitente || !empty($e['CEP'])) {
            self::el($doc, $g, 'CEP', $e['CEP']);
        }
        self::el($doc, $g, 'cPais', '1058');
        self::el($doc, $g, 'xPais', 'BRASIL');
        $fone = Texto::digitos($e['fone'] ?? '', 14);
        self::opcional($doc, $g, 'fone', strlen($fone) >= 6 ? $fone : '');
    }

    /** @param array<string,mixed> $campos valores null são omitidos */
    private static function campos(DOMDocument $doc, DOMElement $pai, array $campos): void
    {
        foreach ($campos as $tag => $valor) {
            if ($valor !== null) {
                self::el($doc, $pai, (string) $tag, $valor);
            }
        }
    }

    private static function opcional(DOMDocument $doc, DOMElement $pai, string $tag, string $valor): void
    {
        if ($valor !== '') {
            self::el($doc, $pai, $tag, $valor);
        }
    }

    /** @param array<string,string> $attrs */
    private static function el(DOMDocument $doc, DOMNode $pai, string $tag, string|int|null $texto = null, array $attrs = []): DOMElement
    {
        $e = $doc->createElementNS(self::NS, $tag);
        foreach ($attrs as $k => $v) {
            $e->setAttribute($k, $v);
        }
        if ($texto !== null) {
            $e->appendChild($doc->createTextNode((string) $texto));
        }
        $pai->appendChild($e);
        return $e;
    }

    /** Quantidade tributável em 4 casas: qCom (milésimos) × fator (6 casas). */
    public static function qTrib4(int $qComMilli, int $fatorE6): int
    {
        return Dec::mulDiv($qComMilli * 10, $fatorE6, 1_000_000);
    }

    /**
     * a ÷ b com até $casas decimais (a e b na mesma escala), por divisão longa — sem ponto flutuante nem estouro.
     * Zeros finais removidos, mínimo de 2 casas.
     */
    public static function divisao(int $a, int $b, int $casas): string
    {
        if ($b <= 0) {
            return '0.00';
        }
        $int = intdiv($a, $b);
        $r = $a % $b;
        $dec = '';
        for ($i = 0; $i < $casas; $i++) {
            $r *= 10;
            $dec .= (string) intdiv($r, $b);
            $r %= $b;
        }
        if ($r * 2 >= $b) { // arredonda a última casa
            $n = Dec::toScaled($int . '.' . $dec, $casas) + 1;
            $s = Dec::fromScaled($n, $casas);
            [$int, $dec] = explode('.', $s) + [1 => ''];
        }
        $dec = rtrim($dec, '0');
        return $int . '.' . str_pad($dec, 2, '0');
    }

    private static function m(int $cents): string
    {
        return Dec::money($cents);
    }

    private static function p(int $e4): string
    {
        return Dec::fromE4($e4);
    }
}
