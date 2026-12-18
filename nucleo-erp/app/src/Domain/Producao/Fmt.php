<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

/** Formatações de tempo para as telas de produção. */
final class Fmt
{
    /** 125 → "2h05"; 45 → "45 min"; 0 → "0 h". */
    public static function horas(int $minutos): string
    {
        if ($minutos <= 0) {
            return '0 h';
        }
        $h = intdiv($minutos, 60);
        $m = $minutos % 60;
        if ($h === 0) {
            return $m . ' min';
        }
        return $m === 0 ? $h . ' h' : sprintf('%dh%02d', $h, $m);
    }

    /** Horas decimais pt-BR (ex.: 2,5 h). */
    public static function horasDecimais(int $minutos): string
    {
        return number_format($minutos / 60, 1, ',', '.') . ' h';
    }
}
