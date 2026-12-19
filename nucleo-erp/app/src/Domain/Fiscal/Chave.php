<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

/**
 * Chave de acesso da NF-e (44 dígitos):
 * cUF(2) + AAMM(4) + CNPJ(14) + modelo(2) + série(3) + número(9) + tpEmis(1) + cNF(8) + DV(1).
 */
final class Chave
{
    /** cNF proibidos (NT 2019.001): sequências óbvias que facilitariam adivinhar a chave. */
    private const CNF_PROIBIDOS = ['00000000', '11111111', '22222222', '33333333', '44444444', '55555555', '66666666', '77777777',
        '88888888', '99999999', '12345678', '23456789', '34567890', '45678901', '56789012', '67890123', '78901234', '89012345',
        '90123456', '01234567'];

    public static function montar(int $cUF, string $aamm, string $cnpj, int $modelo, int $serie, int $numero, int $tpEmis, string $cNF): string
    {
        if ($cUF < 11 || $cUF > 53 || !preg_match('/^\d{4}$/', $aamm) || !preg_match('/^\d{14}$/', $cnpj) || !preg_match('/^\d{8}$/', $cNF)
            || $serie < 0 || $serie > 999 || $numero < 1 || $numero > 999_999_999 || $tpEmis < 1 || $tpEmis > 9) {
            throw new \InvalidArgumentException('Dados inválidos para montar a chave de acesso.');
        }
        $base = sprintf('%02d%s%s%02d%03d%09d%d%s', $cUF, $aamm, $cnpj, $modelo, $serie, $numero, $tpEmis, $cNF);
        return $base . self::dv($base);
    }

    /** Dígito verificador módulo 11 (pesos 2 a 9 da direita para a esquerda; resto 0 ou 1 → 0). */
    public static function dv(string $base43): int
    {
        if (!preg_match('/^\d{43}$/', $base43)) {
            throw new \InvalidArgumentException('A base da chave precisa ter 43 dígitos.');
        }
        $soma = 0;
        $peso = 2;
        for ($i = 42; $i >= 0; $i--) {
            $soma += (int) $base43[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $resto = $soma % 11;
        return $resto < 2 ? 0 : 11 - $resto;
    }

    public static function valida(string $chave): bool
    {
        return preg_match('/^\d{44}$/', $chave) === 1 && self::dv(substr($chave, 0, 43)) === (int) $chave[43];
    }

    /** Código numérico aleatório (cNF) diferente do número da nota e de sequências óbvias. */
    public static function codigoNumerico(int $numero): string
    {
        do {
            $cnf = sprintf('%08d', random_int(0, 99_999_999));
        } while (in_array($cnf, self::CNF_PROIBIDOS, true) || $cnf === sprintf('%08d', $numero % 100_000_000));
        return $cnf;
    }

    /** "3526 1211 2223 ..." para leitura e conferência. */
    public static function formatar(string $chave): string
    {
        return trim(chunk_split($chave, 4, ' '));
    }

    /** @return array{cUF:int,aamm:string,cnpj:string,modelo:int,serie:int,numero:int,tpEmis:int,cNF:string,dv:int} */
    public static function partes(string $chave): array
    {
        if (!preg_match('/^\d{44}$/', $chave)) {
            throw new \InvalidArgumentException('Chave de acesso deve ter 44 dígitos.');
        }
        return [
            'cUF' => (int) substr($chave, 0, 2), 'aamm' => substr($chave, 2, 4), 'cnpj' => substr($chave, 6, 14),
            'modelo' => (int) substr($chave, 20, 2), 'serie' => (int) substr($chave, 22, 3), 'numero' => (int) substr($chave, 25, 9),
            'tpEmis' => (int) substr($chave, 34, 1), 'cNF' => substr($chave, 35, 8), 'dv' => (int) substr($chave, 43, 1),
        ];
    }
}
