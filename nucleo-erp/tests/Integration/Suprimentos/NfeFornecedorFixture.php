<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Suprimentos;

use Erp\Domain\Fiscal\Assinador;
use Erp\Support\Dec;

/**
 * Monta XMLs de NF-e de fornecedor (nfeProc autorizado e assinado) para testes e para o roteiro E2E.
 * A assinatura usa um certificado autoassinado gerado na hora: a conferência do resumo e da assinatura
 * (Assinador::verificar) funciona como num XML real; só a cadeia ICP-Brasil não é verificada.
 */
final class NfeFornecedorFixture
{
    public const EMITENTE_ACO = '11222333000181';
    public const DESTINATARIO = '11444777000161';

    /** @var array{0:\OpenSSLAsymmetricKey,1:string}|null */
    private static ?array $cert = null;

    /** Nota de aço: bloco P20 vendido por peça (tributável em kg), barra H13 por kg e frete destacado. */
    public static function aco(string $dest = self::DESTINATARIO, int $numero = 4521, string $data = '2026-12-10'): string
    {
        return self::xml([
            'emitente' => self::EMITENTE_ACO, 'emitente_nome' => 'ACOS ESPECIAIS TESTE LTDA', 'emitente_fantasia' => 'Aços Teste',
            'dest' => $dest, 'numero' => $numero, 'serie' => 1, 'data' => $data,
            'itens' => [
                ['codigo' => 'P20-400X300X120', 'ean' => 'SEM GTIN', 'descricao' => 'ACO P20 BENEFICIADO BLOCO 400X300X120MM', 'ncm' => '72249000',
                 'cfop' => '5101', 'ucom' => 'PC', 'qcom' => '1.0000', 'vuncom' => '2450.0000000000', 'vprod' => '2450.00',
                 'utrib' => 'KG', 'qtrib' => '113.0400', 'frete' => '80.00', 'ipi' => '0.00'],
                ['codigo' => 'H13-RED-120', 'ean' => 'SEM GTIN', 'descricao' => 'ACO H13 RECOZIDO REDONDO 120MM', 'ncm' => '72249000',
                 'cfop' => '5101', 'ucom' => 'KG', 'qcom' => '45.2380', 'vuncom' => '48.5000000000', 'vprod' => '2194.04',
                 'utrib' => 'KG', 'qtrib' => '45.2380', 'frete' => '70.00', 'ipi' => '0.00'],
            ],
            'duplicatas' => 2,
        ]);
    }

    /** Nota de tratamento térmico (industrialização por encomenda, CFOP 5124) cobrada por kg. */
    public static function tratamento(string $dest = self::DESTINATARIO, int $numero = 880, string $data = '2026-12-11'): string
    {
        return self::xml([
            'emitente' => '33000167000101', 'emitente_nome' => 'TRATAMENTO TERMICO TESTE LTDA', 'emitente_fantasia' => 'Termo Teste',
            'dest' => $dest, 'numero' => $numero, 'serie' => 2, 'data' => $data,
            'itens' => [
                ['codigo' => 'TT-TEMPERA', 'ean' => 'SEM GTIN', 'descricao' => 'TEMPERA E REVENIMENTO A VACUO - INSERTOS H13', 'ncm' => '72249000',
                 'cfop' => '5124', 'ucom' => 'KG', 'qcom' => '35.5000', 'vuncom' => '18.0000000000', 'vprod' => '639.00',
                 'utrib' => 'KG', 'qtrib' => '35.5000', 'frete' => '0.00', 'ipi' => '0.00'],
            ],
            'duplicatas' => 1,
        ]);
    }

    /**
     * @param array<string,mixed> $o
     */
    public static function xml(array $o): string
    {
        $data = (string) $o['data'];
        $base = '35' . substr($data, 2, 2) . substr($data, 5, 2) . $o['emitente'] . '55' . sprintf('%03d', $o['serie']) . sprintf('%09d', $o['numero'])
            . '1' . sprintf('%08d', ($o['numero'] * 7919) % 100_000_000);
        $chave = $base . self::dv($base);
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $tot = ['vprod' => 0, 'frete' => 0, 'ipi' => 0, 'desconto' => 0];
        $det = '';
        foreach ($o['itens'] as $n => $i) {
            foreach ($tot as $k => $v) {
                $tot[$k] = $v + Dec::cents($i[$k] ?? '0.00');
            }
            $det .= '<det nItem="' . ($n + 1) . '"><prod><cProd>' . $x($i['codigo']) . '</cProd><cEAN>' . $x($i['ean']) . '</cEAN><xProd>' . $x($i['descricao'])
                . '</xProd><NCM>' . $i['ncm'] . '</NCM><CFOP>' . $i['cfop'] . '</CFOP><uCom>' . $x($i['ucom']) . '</uCom><qCom>' . $i['qcom']
                . '</qCom><vUnCom>' . $i['vuncom'] . '</vUnCom><vProd>' . $i['vprod'] . '</vProd><cEANTrib>' . $x($i['ean']) . '</cEANTrib><uTrib>'
                . $x($i['utrib']) . '</uTrib><qTrib>' . $i['qtrib'] . '</qTrib><vUnTrib>' . $i['vuncom'] . '</vUnTrib>'
                . (Dec::cents($i['frete']) > 0 ? '<vFrete>' . $i['frete'] . '</vFrete>' : '')
                . (Dec::cents($i['desconto'] ?? '0') > 0 ? '<vDesc>' . $i['desconto'] . '</vDesc>' : '')
                . '<indTot>1</indTot></prod><imposto><ICMS><ICMS00><orig>0</orig><CST>00</CST><modBC>3</modBC><vBC>' . $i['vprod']
                . '</vBC><pICMS>18.00</pICMS><vICMS>0.00</vICMS></ICMS00></ICMS><IPI><cEnq>999</cEnq><IPITrib><CST>50</CST><vBC>' . $i['vprod']
                . '</vBC><pIPI>0.00</pIPI><vIPI>' . $i['ipi'] . '</vIPI></IPITrib></IPI></imposto></det>';
        }
        $vnf = $tot['vprod'] + $tot['frete'] + $tot['ipi'] - $tot['desconto'];
        $m = static fn (int $c): string => Dec::money($c);

        $dups = '';
        $n = (int) ($o['duplicatas'] ?? 1);
        foreach (Dec::allocate($vnf, array_fill(0, $n, 1)) as $k => $v) {
            $dups .= '<dup><nDup>' . sprintf('%03d', $k + 1) . '</nDup><dVenc>' . date('Y-m-d', (int) strtotime($data . ' +' . (28 * ($k + 1)) . ' days'))
                . '</dVenc><vDup>' . $m($v) . '</vDup></dup>';
        }

        $nfe = '<NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe Id="NFe' . $chave . '" versao="4.00"><ide><cUF>35</cUF><cNF>' . substr($chave, 35, 8)
            . '</cNF><natOp>VENDA DE PRODUCAO DO ESTABELECIMENTO</natOp><mod>55</mod><serie>' . $o['serie'] . '</serie><nNF>' . $o['numero'] . '</nNF><dhEmi>'
            . $data . 'T09:30:00-03:00</dhEmi><tpNF>1</tpNF><idDest>1</idDest><cMunFG>3550308</cMunFG><tpImp>1</tpImp><tpEmis>1</tpEmis><cDV>' . substr($chave, -1)
            . '</cDV><tpAmb>1</tpAmb><finNFe>1</finNFe><indFinal>0</indFinal><indPres>9</indPres><procEmi>0</procEmi><verProc>TESTE 1.0</verProc></ide>'
            . '<emit><CNPJ>' . $o['emitente'] . '</CNPJ><xNome>' . $x($o['emitente_nome']) . '</xNome><xFant>' . $x($o['emitente_fantasia']) . '</xFant>'
            . '<enderEmit><xLgr>RUA DAS INDUSTRIAS</xLgr><nro>1200</nro><xBairro>DISTRITO INDUSTRIAL</xBairro><cMun>3550308</cMun><xMun>SAO PAULO</xMun>'
            . '<UF>SP</UF><CEP>04001000</CEP><cPais>1058</cPais><xPais>BRASIL</xPais><fone>1133334444</fone></enderEmit><IE>111111111111</IE><CRT>3</CRT></emit>'
            . '<dest><CNPJ>' . $o['dest'] . '</CNPJ><xNome>EMPRESA DESTINATARIA</xNome><indIEDest>1</indIEDest><IE>222222222222</IE></dest>'
            . $det
            . '<total><ICMSTot><vBC>0.00</vBC><vICMS>0.00</vICMS><vICMSDeson>0.00</vICMSDeson><vFCP>0.00</vFCP><vBCST>0.00</vBCST><vST>0.00</vST><vFCPST>0.00</vFCPST>'
            . '<vFCPSTRet>0.00</vFCPSTRet><vProd>' . $m($tot['vprod']) . '</vProd><vFrete>' . $m($tot['frete']) . '</vFrete><vSeg>0.00</vSeg><vDesc>' . $m($tot['desconto'])
            . '</vDesc><vII>0.00</vII><vIPI>' . $m($tot['ipi']) . '</vIPI><vIPIDevol>0.00</vIPIDevol><vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS><vOutro>0.00</vOutro><vNF>'
            . $m($vnf) . '</vNF></ICMSTot></total><transp><modFrete>0</modFrete></transp>'
            . '<cobr><fat><nFat>' . $o['numero'] . '</nFat><vOrig>' . $m($vnf) . '</vOrig><vDesc>0.00</vDesc><vLiq>' . $m($vnf) . '</vLiq></fat>' . $dups . '</cobr>'
            . '<pag><detPag><indPag>1</indPag><tPag>15</tPag><vPag>' . $m($vnf) . '</vPag></detPag></pag>'
            . '<infAdic><infCpl>PEDIDO DO CLIENTE CONFORME COTACAO</infCpl></infAdic></infNFe></NFe>';

        [$key, $pem] = self::certificado();
        $assinada = Assinador::assinar($nfe, 'infNFe', $key, $pem);
        $dig = (string) Assinador::digestValue($assinada);

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">' . $assinada
            . '<protNFe versao="4.00"><infProt><tpAmb>1</tpAmb><verAplic>SP_NFE_PL009_V4</verAplic><chNFe>' . $chave . '</chNFe><dhRecbto>' . $data
            . 'T09:31:12-03:00</dhRecbto><nProt>135' . substr($chave, 25, 12) . '</nProt><digVal>' . $dig
            . '</digVal><cStat>100</cStat><xMotivo>Autorizado o uso da NF-e</xMotivo></infProt></protNFe></nfeProc>';
    }

    public static function chave(string $xml): string
    {
        preg_match('/Id="NFe(\d{44})"/', $xml, $m);
        return $m[1];
    }

    private static function dv(string $base43): int
    {
        $soma = 0;
        $peso = 2;
        for ($i = 42; $i >= 0; $i--) {
            $soma += (int) $base43[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $r = $soma % 11;
        return $r < 2 ? 0 : 11 - $r;
    }

    /** @return array{0:\OpenSSLAsymmetricKey,1:string} */
    private static function certificado(): array
    {
        if (self::$cert === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            assert($key instanceof \OpenSSLAsymmetricKey);
            $csr = openssl_csr_new(['commonName' => 'FORNECEDOR TESTE:' . self::EMITENTE_ACO], $key, ['digest_alg' => 'sha256']);
            assert($csr instanceof \OpenSSLCertificateSigningRequest);
            $x509 = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
            assert($x509 instanceof \OpenSSLCertificate);
            openssl_x509_export($x509, $pem);
            self::$cert = [$key, (string) $pem];
        }
        return self::$cert;
    }
}
