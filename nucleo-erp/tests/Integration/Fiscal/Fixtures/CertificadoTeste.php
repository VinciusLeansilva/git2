<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal\Fixtures;

/**
 * Certificado A1 autoassinado gerado na hora (nunca há certificado real no repositório).
 * O CNPJ vai no CN no formato "RAZAO:CNPJ", como nos certificados ICP-Brasil.
 */
final class CertificadoTeste
{
    /** @var array<string,string> */
    private static array $cache = [];

    public static function pfx(string $senha = 'senha-teste', string $cnpj = '11222333000181', int $dias = 365): string
    {
        $k = "$senha|$cnpj|$dias";
        if (isset(self::$cache[$k])) {
            return self::$cache[$k];
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'FERRAMENTARIA TESTE LTDA:' . $cnpj, 'countryName' => 'BR', 'organizationName' => 'ICP-Brasil'], $key, ['digest_alg' => 'sha256']);
        $x509 = openssl_csr_sign($csr, null, $key, $dias, ['digest_alg' => 'sha256'], random_int(1000, 999999));
        openssl_pkcs12_export($x509, $pfx, $key, $senha);
        return self::$cache[$k] = $pfx;
    }
}
