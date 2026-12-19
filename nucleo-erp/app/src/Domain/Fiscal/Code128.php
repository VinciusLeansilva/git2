<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use InvalidArgumentException;

/** Código de barras Code 128 (subconjunto C, só dígitos em pares) da chave de acesso no DANFE, desenhado em SVG. */
final class Code128
{
    private const PADROES = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];
    private const START_C = 105;
    private const STOP = 106;

    /** Larguras das barras/espaços, alternando, começando por barra. @return list<int> */
    public static function larguras(string $digitos): array
    {
        if ($digitos === '' || strlen($digitos) % 2 !== 0 || !ctype_digit($digitos)) {
            throw new InvalidArgumentException('Code 128C exige quantidade par de dígitos.');
        }
        $codigos = [self::START_C];
        foreach (str_split($digitos, 2) as $par) {
            $codigos[] = (int) $par;
        }
        $soma = self::START_C;
        foreach (array_slice($codigos, 1) as $i => $c) {
            $soma += $c * ($i + 1);
        }
        $codigos[] = $soma % 103;
        $codigos[] = self::STOP;
        $out = [];
        foreach ($codigos as $c) {
            foreach (str_split(self::PADROES[$c]) as $w) {
                $out[] = (int) $w;
            }
        }
        return $out;
    }

    public static function svg(string $digitos, int $altura = 50, string $titulo = ''): string
    {
        $x = 10; // zona de silêncio
        $rects = '';
        foreach (self::larguras($digitos) as $i => $w) {
            if ($i % 2 === 0) {
                $rects .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="' . $altura . '"/>';
            }
            $x += $w;
        }
        $largura = $x + 10;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $largura . ' ' . $altura . '" preserveAspectRatio="none" role="img" aria-label="'
            . htmlspecialchars($titulo ?: 'Código de barras ' . $digitos, ENT_QUOTES) . '" shape-rendering="crispEdges" fill="#000">' . $rects . '</svg>';
    }
}
