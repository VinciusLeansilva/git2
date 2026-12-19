<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Erp\Core\HttpException;

/**
 * Dados do DANFE lidos do próprio XML gravado (procNFe quando autorizada), para que o documento impresso
 * mostre exatamente o que foi assinado e autorizado.
 */
final class Danfe
{
    /** @param array<string,mixed> $nota linha de nfes @return array<string,mixed> */
    public static function dados(array $nota): array
    {
        $autorizada = in_array($nota['status'], ['AUTORIZADA', 'CANCELADA', 'DENEGADA'], true) && $nota['xml_autorizado'];
        $xml = Arquivos::ler($autorizada ? $nota['xml_autorizado'] : $nota['xml_arquivo']);
        if ($xml === null) {
            throw new HttpException(409, 'O XML desta nota não foi encontrado no servidor; sem ele não há DANFE.');
        }
        $d = new DOMDocument();
        if (!$d->loadXML($xml, LIBXML_NONET)) {
            throw new HttpException(409, 'O XML desta nota está ilegível.');
        }
        $x = new DOMXPath($d);
        $x->registerNamespace('n', MontadorNfe::NS);
        $v = static fn (string $q, ?DOMElement $ctx = null): string => trim((string) $x->evaluate('string(' . $q . ')', $ctx));
        $ender = static fn (string $base): array => [
            'logradouro' => trim($v("$base/n:xLgr") . ', ' . $v("$base/n:nro") . ($v("$base/n:xCpl") !== '' ? ' - ' . $v("$base/n:xCpl") : ''), ', '),
            'bairro' => $v("$base/n:xBairro"), 'municipio' => $v("$base/n:xMun"), 'uf' => $v("$base/n:UF"), 'cep' => $v("$base/n:CEP"), 'fone' => $v("$base/n:fone"),
        ];
        $itens = [];
        foreach ($x->query('//n:infNFe/n:det') ?: [] as $det) {
            if (!$det instanceof DOMElement) {
                continue;
            }
            $icms = $x->query('n:imposto/n:ICMS/*', $det)?->item(0);
            $cst = $icms instanceof DOMElement ? $v('n:orig', $icms) . ($v('n:CSOSN', $icms) ?: $v('n:CST', $icms)) : '';
            $itens[] = [
                'codigo' => $v('n:prod/n:cProd', $det), 'descricao' => $v('n:prod/n:xProd', $det), 'ncm' => $v('n:prod/n:NCM', $det),
                'cst' => $cst,
                'cfop' => $v('n:prod/n:CFOP', $det), 'unidade' => $v('n:prod/n:uCom', $det), 'quantidade' => $v('n:prod/n:qCom', $det),
                'unitario' => $v('n:prod/n:vUnCom', $det), 'total' => $v('n:prod/n:vProd', $det), 'desconto' => $v('n:prod/n:vDesc', $det),
                'bc_icms' => $icms instanceof DOMElement ? $v('n:vBC', $icms) : '', 'v_icms' => $icms instanceof DOMElement ? $v('n:vICMS', $icms) : '',
                'v_ipi' => $v('n:imposto/n:IPI/n:IPITrib/n:vIPI', $det), 'p_icms' => $icms instanceof DOMElement ? $v('n:pICMS', $icms) : '',
                'p_ipi' => $v('n:imposto/n:IPI/n:IPITrib/n:pIPI', $det), 'info' => $v('n:infAdProd', $det),
            ];
        }
        $dups = [];
        foreach ($x->query('//n:cobr/n:dup') ?: [] as $dup) {
            if ($dup instanceof DOMElement) {
                $dups[] = ['numero' => $v('n:nDup', $dup), 'vencimento' => $v('n:dVenc', $dup), 'valor' => $v('n:vDup', $dup)];
            }
        }
        $pags = [];
        foreach ($x->query('//n:pag/n:detPag') ?: [] as $p) {
            if ($p instanceof DOMElement) {
                $t = $v('n:tPag', $p);
                $pags[] = ['meio' => $t === '99' ? ($v('n:xPag', $p) ?: 'Outros') : (Tabelas::MEIO_PAGAMENTO[$t] ?? $t), 'valor' => $v('n:vPag', $p), 'a_prazo' => $v('n:indPag', $p) === '1'];
            }
        }
        $t = '//n:total/n:ICMSTot';
        $emitDoc = $v('//n:emit/n:CNPJ') ?: $v('//n:emit/n:CPF');
        $destDoc = $v('//n:dest/n:CNPJ') ?: $v('//n:dest/n:CPF');
        $tpAmb = (int) $v('//n:ide/n:tpAmb');
        return [
            'chave' => substr($v('//n:infNFe/@Id'), 3), 'numero' => (int) $v('//n:ide/n:nNF'), 'serie' => (int) $v('//n:ide/n:serie'),
            'tipo' => (int) $v('//n:ide/n:tpNF'), 'natureza' => $v('//n:ide/n:natOp'), 'emissao' => $v('//n:ide/n:dhEmi'), 'saida' => $v('//n:ide/n:dhSaiEnt'),
            'ambiente' => $tpAmb, 'protocolo' => $v('//n:protNFe/n:infProt/n:nProt'), 'autorizacao' => $v('//n:protNFe/n:infProt/n:dhRecbto'),
            'cstat' => (int) $v('//n:protNFe/n:infProt/n:cStat'), 'assinada' => $x->query('//*[local-name()="Signature"]')?->length > 0,
            'emit' => ['nome' => $v('//n:emit/n:xNome'), 'fantasia' => $v('//n:emit/n:xFant'), 'doc' => $emitDoc, 'ie' => $v('//n:emit/n:IE'), 'iest' => $v('//n:emit/n:IEST'),
                'im' => $v('//n:emit/n:IM'), 'crt' => (int) $v('//n:emit/n:CRT')] + $ender('//n:emit/n:enderEmit'),
            'dest' => ['nome' => $v('//n:dest/n:xNome'), 'doc' => $destDoc, 'ie' => $v('//n:dest/n:IE'), 'email' => $v('//n:dest/n:email')] + $ender('//n:dest/n:enderDest'),
            'totais' => [
                'bc_icms' => $v("$t/n:vBC"), 'icms' => $v("$t/n:vICMS"), 'bc_st' => $v("$t/n:vBCST"), 'st' => $v("$t/n:vST"), 'produtos' => $v("$t/n:vProd"),
                'frete' => $v("$t/n:vFrete"), 'seguro' => $v("$t/n:vSeg"), 'desconto' => $v("$t/n:vDesc"), 'outros' => $v("$t/n:vOutro"), 'ipi' => $v("$t/n:vIPI"),
                'tributos' => $v("$t/n:vTotTrib"), 'nota' => $v("$t/n:vNF"),
            ],
            'transp' => [
                'modalidade' => (int) $v('//n:transp/n:modFrete'), 'nome' => $v('//n:transp/n:transporta/n:xNome'),
                'doc' => $v('//n:transp/n:transporta/n:CNPJ') ?: $v('//n:transp/n:transporta/n:CPF'), 'ie' => $v('//n:transp/n:transporta/n:IE'),
                'endereco' => $v('//n:transp/n:transporta/n:xEnder'), 'municipio' => $v('//n:transp/n:transporta/n:xMun'), 'uf' => $v('//n:transp/n:transporta/n:UF'),
                'volumes' => $v('//n:transp/n:vol/n:qVol'), 'especie' => $v('//n:transp/n:vol/n:esp'), 'marca' => $v('//n:transp/n:vol/n:marca'),
                'peso_bruto' => $v('//n:transp/n:vol/n:pesoB'), 'peso_liquido' => $v('//n:transp/n:vol/n:pesoL'),
            ],
            'fatura' => ['numero' => $v('//n:cobr/n:fat/n:nFat'), 'valor' => $v('//n:cobr/n:fat/n:vLiq')], 'duplicatas' => $dups, 'pagamentos' => $pags,
            'itens' => $itens, 'inf_fisco' => $v('//n:infAdic/n:infAdFisco'), 'inf_cpl' => $v('//n:infAdic/n:infCpl'),
            'sem_valor' => $tpAmb === 2 || !$autorizada || $nota['status'] !== 'AUTORIZADA',
            'motivo_sem_valor' => match (true) {
                $nota['status'] === 'CANCELADA' => 'NF-e CANCELADA',
                $nota['status'] === 'DENEGADA' => 'USO DENEGADO',
                $tpAmb === 2 => 'SEM VALOR FISCAL — HOMOLOGAÇÃO',
                !$autorizada => 'SEM VALOR FISCAL — NÃO AUTORIZADA',
                default => '',
            },
        ];
    }
}
