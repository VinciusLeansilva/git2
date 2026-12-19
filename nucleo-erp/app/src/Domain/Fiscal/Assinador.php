<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DOMDocument;
use DOMElement;

/**
 * Assinatura digital XMLDSig no padrão da SEFAZ: assinatura envelopada do elemento com atributo Id
 * (infNFe, infEvento, infInut), canonicalização C14N 1.0, RSA-SHA1 e certificado X.509 no KeyInfo.
 * O elemento Signature fica logo depois do elemento assinado, dentro do mesmo pai.
 */
final class Assinador
{
    public const DSIG = 'http://www.w3.org/2000/09/xmldsig#';
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
    private const RSA_SHA1 = 'http://www.w3.org/2000/09/xmldsig#rsa-sha1';
    private const SHA1 = 'http://www.w3.org/2000/09/xmldsig#sha1';
    private const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';

    public static function assinar(string $xml, string $tag, \OpenSSLAsymmetricKey $pkey, string $certPem): string
    {
        $doc = self::carregar($xml);
        $no = $doc->getElementsByTagName($tag)->item(0);
        if (!$no instanceof DOMElement || $no->getAttribute('Id') === '' || !$no->parentNode instanceof DOMElement) {
            throw new \RuntimeException("Elemento $tag com Id não encontrado para assinar.");
        }
        $pai = $no->parentNode;
        foreach (iterator_to_array($pai->childNodes) as $filho) {
            if ($filho instanceof DOMElement && $filho->namespaceURI === self::DSIG && $filho->localName === 'Signature') {
                $pai->removeChild($filho);
            }
        }
        $digest = base64_encode(sha1($no->C14N(false, false), true));

        $sig = $doc->createElementNS(self::DSIG, 'Signature');
        $pai->appendChild($sig);
        $si = self::dsig($doc, $sig, 'SignedInfo');
        self::dsig($doc, $si, 'CanonicalizationMethod', null, ['Algorithm' => self::C14N]);
        self::dsig($doc, $si, 'SignatureMethod', null, ['Algorithm' => self::RSA_SHA1]);
        $ref = self::dsig($doc, $si, 'Reference', null, ['URI' => '#' . $no->getAttribute('Id')]);
        $tr = self::dsig($doc, $ref, 'Transforms');
        self::dsig($doc, $tr, 'Transform', null, ['Algorithm' => self::ENVELOPED]);
        self::dsig($doc, $tr, 'Transform', null, ['Algorithm' => self::C14N]);
        self::dsig($doc, $ref, 'DigestMethod', null, ['Algorithm' => self::SHA1]);
        self::dsig($doc, $ref, 'DigestValue', $digest);

        $assinatura = '';
        if (!openssl_sign($si->C14N(false, false), $assinatura, $pkey, OPENSSL_ALGO_SHA1)) {
            throw new \RuntimeException('Falha ao assinar com o certificado digital.');
        }
        self::dsig($doc, $sig, 'SignatureValue', base64_encode($assinatura));
        $x509 = self::dsig($doc, self::dsig($doc, $sig, 'KeyInfo'), 'X509Data');
        self::dsig($doc, $x509, 'X509Certificate', self::certBase64($certPem));
        return (string) $doc->saveXML($doc->documentElement);
    }

    /**
     * Confere a assinatura como a SEFAZ faz: resumo (DigestValue) do elemento referenciado e
     * valor da assinatura (SignatureValue) com a chave pública do certificado embutido.
     * @return array{ok:bool,cstat:?int,erro:?string,digest:?string,certificado:?string}
     */
    public static function verificar(string $xml, string $tag = 'infNFe'): array
    {
        $falha = static fn (int $cstat, string $erro): array => ['ok' => false, 'cstat' => $cstat, 'erro' => $erro, 'digest' => null, 'certificado' => null];
        try {
            $doc = self::carregar($xml);
        } catch (\RuntimeException) {
            return $falha(243, 'XML mal formado.');
        }
        $no = $doc->getElementsByTagName($tag)->item(0);
        $sig = $doc->getElementsByTagNameNS(self::DSIG, 'Signature')->item(0);
        if (!$no instanceof DOMElement || !$sig instanceof DOMElement) {
            return $falha(298, 'Documento sem assinatura digital.');
        }
        $q = static fn (string $nome): ?DOMElement => ($n = $sig->getElementsByTagNameNS(self::DSIG, $nome)->item(0)) instanceof DOMElement ? $n : null;
        $si = $q('SignedInfo');
        $ref = $q('Reference');
        $alg = [$q('CanonicalizationMethod')?->getAttribute('Algorithm'), $q('SignatureMethod')?->getAttribute('Algorithm'), $q('DigestMethod')?->getAttribute('Algorithm')];
        if (!$si || !$ref || $alg !== [self::C14N, self::RSA_SHA1, self::SHA1] || $ref->getAttribute('URI') !== '#' . $no->getAttribute('Id')) {
            return $falha(298, 'Assinatura fora do padrão da SEFAZ (algoritmos ou referência).');
        }
        $digest = base64_encode(sha1($no->C14N(false, false), true));
        if (trim((string) $q('DigestValue')?->textContent) !== $digest) {
            return $falha(297, 'O conteúdo foi alterado depois de assinado (resumo diferente do calculado).');
        }
        $certB64 = (string) preg_replace('/\s+/', '', (string) $q('X509Certificate')?->textContent);
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($certB64, 64, "\n") . "-----END CERTIFICATE-----\n";
        $pub = $certB64 !== '' ? openssl_pkey_get_public($pem) : false;
        if ($pub === false) {
            return $falha(290, 'Certificado da assinatura ilegível.');
        }
        $valor = base64_decode((string) preg_replace('/\s+/', '', (string) $q('SignatureValue')?->textContent), true);
        if ($valor === false || openssl_verify($si->C14N(false, false), $valor, $pub, OPENSSL_ALGO_SHA1) !== 1) {
            return $falha(297, 'Assinatura difere do calculado.');
        }
        return ['ok' => true, 'cstat' => null, 'erro' => null, 'digest' => $digest, 'certificado' => $pem];
    }

    /** DigestValue gravado na assinatura (vai no protocolo de autorização como digVal). */
    public static function digestValue(string $xml): ?string
    {
        if (preg_match('#<DigestValue>([^<]+)</DigestValue>#', $xml, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    public static function certBase64(string $certPem): string
    {
        return (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $certPem);
    }

    private static function carregar(string $xml): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = false;
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null) {
            throw new \RuntimeException('XML mal formado.');
        }
        return $doc;
    }

    /** @param array<string,string> $attrs */
    private static function dsig(DOMDocument $doc, DOMElement $pai, string $tag, ?string $texto = null, array $attrs = []): DOMElement
    {
        $e = $doc->createElementNS(self::DSIG, $tag);
        foreach ($attrs as $k => $v) {
            $e->setAttribute($k, $v);
        }
        if ($texto !== null) {
            $e->appendChild($doc->createTextNode($texto));
        }
        $pai->appendChild($e);
        return $e;
    }
}
