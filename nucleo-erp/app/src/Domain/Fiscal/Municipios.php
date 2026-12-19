<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\Str;

/** Municípios do IBGE: confere o código de 7 dígitos e sugere o código a partir de cidade/UF. */
final class Municipios
{
    /** @var array<int,string>|null */
    private static ?array $tabela = null;
    /** @var array<string,int>|null "UF|NOME NORMALIZADO" => código */
    private static ?array $indice = null;

    public static function nome(string|int|null $codigo): ?string
    {
        $c = (int) $codigo;
        return self::tabela()[$c] ?? null;
    }

    /** Código existe na tabela do IBGE e pertence à UF informada (quando informada). */
    public static function valido(string|int|null $codigo, ?string $uf = null): bool
    {
        $codigo = (string) $codigo;
        if (!preg_match('/^\d{7}$/', $codigo) || !isset(self::tabela()[(int) $codigo])) {
            return false;
        }
        return $uf === null || $uf === '' || Tabelas::cUF($uf) === (int) substr($codigo, 0, 2);
    }

    /** Código IBGE pelo nome da cidade e UF (sem acentos, maiúsculas, "D'Oeste" = "DOESTE"). */
    public static function codigo(?string $cidade, ?string $uf): ?string
    {
        $uf = strtoupper(trim((string) $uf));
        if ($uf === '' || trim((string) $cidade) === '' || Tabelas::cUF($uf) === null) {
            return null;
        }
        if (self::$indice === null) {
            self::$indice = [];
            $siglas = array_flip(Tabelas::UF_CODIGO);
            foreach (self::tabela() as $c => $nome) {
                self::$indice[($siglas[intdiv($c, 100000)] ?? '') . '|' . self::normalizar($nome)] = $c;
            }
        }
        $c = self::$indice[$uf . '|' . self::normalizar((string) $cidade)] ?? null;
        return $c !== null ? (string) $c : null;
    }

    private static function normalizar(string $nome): string
    {
        $s = strtoupper(Str::ascii(trim($nome)));
        return (string) preg_replace('/[^A-Z0-9]+/', '', $s);
    }

    /** @return array<int,string> */
    private static function tabela(): array
    {
        return self::$tabela ??= (array) require __DIR__ . '/dados/municipios.php';
    }
}
