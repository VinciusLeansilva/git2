<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DOMDocument;
use DOMElement;

/**
 * Lê os retornos da SEFAZ (com ou sem envelope SOAP): retEnviNFe, retConsSitNFe, retEnvEvento,
 * retInutNFe e retConsStatServ. A mesma leitura serve para o transporte real e para o simulado.
 */
final class RetornoSefaz
{
    public static function interpretar(string $xml): RespostaSefaz
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $xml !== '' && $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return RespostaSefaz::semResposta('A SEFAZ devolveu uma resposta ilegível.');
        }
        $ret = null;
        foreach (['retEnviNFe', 'retConsSitNFe', 'retEnvEvento', 'retInutNFe', 'retConsStatServ', 'retConsReciNFe'] as $tag) {
            $ret = self::primeiro($doc, $tag);
            if ($ret) {
                break;
            }
        }
        if (!$ret) {
            $fault = self::texto($doc, 'Text') ?? self::texto($doc, 'faultstring');
            return RespostaSefaz::semResposta('A SEFAZ não processou o envio' . ($fault ? ': ' . $fault : '.'));
        }
        $cStat = (int) self::texto($ret, 'cStat');
        $xMotivo = (string) self::texto($ret, 'xMotivo');
        $retXml = (string) $doc->saveXML($ret);

        // Resultado da nota (autorização ou consulta): o grupo protNFe traz a decisão sobre a NF-e.
        $prot = self::primeiro($ret, 'protNFe');
        if ($prot) {
            $inf = self::primeiro($prot, 'infProt') ?? $prot;
            return new RespostaSefaz(
                (int) self::texto($inf, 'cStat'), (string) self::texto($inf, 'xMotivo'), self::texto($inf, 'nProt'),
                self::texto($inf, 'dhRecbto'), (string) $doc->saveXML($prot), $retXml, self::texto($inf, 'digVal'), self::texto($inf, 'chNFe'),
            );
        }
        // Evento: retEvento/infEvento traz a decisão sobre o evento (o lote vem com 128).
        $retEv = self::primeiro($ret, 'retEvento');
        if ($retEv) {
            $inf = self::primeiro($retEv, 'infEvento') ?? $retEv;
            return new RespostaSefaz(
                (int) self::texto($inf, 'cStat'), (string) self::texto($inf, 'xMotivo'), self::texto($inf, 'nProt'),
                self::texto($inf, 'dhRegEvento'), (string) $doc->saveXML($retEv), $retXml, null, self::texto($inf, 'chNFe'),
            );
        }
        if ($ret->localName === 'retInutNFe') {
            $inf = self::primeiro($ret, 'infInut') ?? $ret;
            return new RespostaSefaz((int) self::texto($inf, 'cStat'), (string) self::texto($inf, 'xMotivo'), self::texto($inf, 'nProt'),
                self::texto($inf, 'dhRecbto'), $retXml, $retXml);
        }
        return new RespostaSefaz($cStat, $xMotivo, null, self::texto($ret, 'dhRecbto'), null, $retXml, null, self::texto($ret, 'chNFe'));
    }

    private static function primeiro(DOMDocument|DOMElement $base, string $tag): ?DOMElement
    {
        $n = $base->getElementsByTagNameNS('*', $tag)->item(0);
        return $n instanceof DOMElement ? $n : null;
    }

    private static function texto(DOMDocument|DOMElement $base, string $tag): ?string
    {
        $n = self::primeiro($base, $tag);
        if (!$n) {
            return null;
        }
        $t = trim($n->textContent);
        return $t === '' ? null : $t;
    }
}
