<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

/** Datas de trabalho dos recursos (dias da semana em que a máquina opera: 1 = segunda ... 7 = domingo). */
final class Calendario
{
    public const DIAS = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'];

    /** Segunda-feira da semana da data. */
    public static function segunda(string $data): string
    {
        $t = strtotime($data . ' 12:00:00');
        return date('Y-m-d', strtotime('-' . ((int) date('N', (int) $t) - 1) . ' days', (int) $t));
    }

    public static function somar(string $data, int $dias): string
    {
        return date('Y-m-d', strtotime(($dias >= 0 ? '+' : '') . $dias . ' days', strtotime($data . ' 12:00:00')));
    }

    public static function diferencaDias(string $de, string $ate): int
    {
        return (int) round((strtotime($ate . ' 12:00:00') - strtotime($de . ' 12:00:00')) / 86400);
    }

    public static function trabalha(string $data, string $dias): bool
    {
        return str_contains($dias, (string) date('N', (int) strtotime($data . ' 12:00:00')));
    }

    /** @return list<string> datas de trabalho entre $de e $ate (inclusive) */
    public static function diasUteis(string $de, string $ate, string $dias = '12345'): array
    {
        $out = [];
        for ($d = $de, $n = 0; $d <= $ate && $n < 800; $d = self::somar($d, 1), $n++) {
            if (self::trabalha($d, $dias)) {
                $out[] = $d;
            }
        }
        return $out;
    }

    /** Próximo dia de trabalho a partir da data (inclusive). */
    public static function proximoUtil(string $data, string $dias = '12345'): string
    {
        for ($i = 0; $i < 14; $i++) {
            if (self::trabalha($data, $dias)) {
                return $data;
            }
            $data = self::somar($data, 1);
        }
        return $data;
    }

    /** Normaliza a escolha de dias vinda do formulário. @param mixed $in */
    public static function normalizarDias(mixed $in): string
    {
        $dias = is_array($in) ? $in : str_split((string) $in);
        $set = [];
        foreach ($dias as $d) {
            $n = (int) $d;
            if ($n >= 1 && $n <= 7) {
                $set[$n] = true;
            }
        }
        ksort($set);
        return implode('', array_keys($set));
    }
}
