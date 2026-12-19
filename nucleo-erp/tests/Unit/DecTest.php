<?php

declare(strict_types=1);

namespace Erp\Tests\Unit;

use Erp\Support\Dec;
use PHPUnit\Framework\TestCase;

final class DecTest extends TestCase
{
    public function testParseAceitaFormatosBrasileiros(): void
    {
        self::assertSame(123456, Dec::parse('1.234,56', 2));
        self::assertSame(123456, Dec::parse('R$ 1.234,56', 2));
        self::assertSame(12345, Dec::parse('123.45', 2));
        self::assertSame(123400, Dec::parse('1.234', 2), 'ponto sem vírgula com grupos de 3 é milhar');
        self::assertSame(-1050, Dec::parse('-10,5', 2));
        self::assertSame(125000, Dec::parse('12,5%', 4));
        self::assertNull(Dec::parse('abc', 2));
        self::assertNull(Dec::parse('', 2));
        self::assertNull(Dec::parse('1,2,3', 2));
    }

    public function testArredondamentoMeioParaLongeDoZero(): void
    {
        self::assertSame(3, Dec::mulDiv(5, 1, 2));
        self::assertSame(-3, Dec::mulDiv(-5, 1, 2));
        self::assertSame(2, Dec::mulDiv(7, 1, 4));
        self::assertSame(2999, Dec::lineTotal(1500, 1999), '1,5 × 19,99 = 29,985 → 29,99');
        self::assertSame(1250, Dec::percentOf(10000, 125000));
    }

    public function testRateioPreservaOTotalExato(): void
    {
        $partes = Dec::allocate(10000, [1, 1, 1]);
        self::assertSame(10000, array_sum($partes));
        self::assertSame([3334, 3333, 3333], array_values($partes));
        $partes = Dec::allocate(1, [70, 30]);
        self::assertSame(1, array_sum($partes));
        $partes = Dec::allocate(99999, [3, 0, 7]);
        self::assertSame(99999, array_sum($partes));
        self::assertSame(0, $partes[1]);
    }

    public function testFormatacao(): void
    {
        self::assertSame('1.234,56', Dec::format(123456, 2));
        self::assertSame('-0,05', Dec::format(-5, 2));
        self::assertSame('1,5', Dec::format(1500, 3, 0));
        self::assertSame('10,00', Dec::format(10000, 3));
    }

    public function testConversoesDeEscala(): void
    {
        self::assertSame(1999, Dec::cents('19.99'));
        self::assertSame('19.99', Dec::money(1999));
        self::assertSame(1500, Dec::milli('1.5'));
        self::assertSame(123456, Dec::e4('12.3456'));
        self::assertSame('12.3456', Dec::fromE4(123456));
    }
}
