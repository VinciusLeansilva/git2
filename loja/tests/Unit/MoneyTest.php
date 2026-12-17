<?php

declare(strict_types=1);

namespace Loja\Tests\Unit;

use Loja\Core\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testFormatsBrazilianCurrency(): void
    {
        $this->assertSame('R$ 0,00', Money::format(0));
        $this->assertSame('R$ 0,05', Money::format(5));
        $this->assertSame('R$ 1.234,56', Money::format(123456));
        $this->assertSame('R$ 1.000.000,00', Money::format(100000000));
        $this->assertSame('-R$ 12,30', Money::format(-1230));
        $this->assertSame('19,90', Money::format(1990, false));
    }

    /** @return iterable<array{0:string|int|float|null,1:?int}> */
    public static function parseCases(): iterable
    {
        yield ['1.234,56', 123456];
        yield ['1234,5', 123450];
        yield ['R$ 12,90', 1290];
        yield ['19.90', 1990];
        yield ['19', 1900];
        yield ['0,99', 99];
        yield [10, 1000];
        yield [12.345, 1235];
        yield ['', null];
        yield ['abc', null];
        yield ['1,2,3', null];
        yield [null, null];
    }

    #[DataProvider('parseCases')]
    public function testParsesUserInput(string|int|float|null $in, ?int $expected): void
    {
        $this->assertSame($expected, Money::parse($in));
    }

    public function testDecimalForApis(): void
    {
        $this->assertSame('19.90', Money::decimal(1990));
        $this->assertSame('0.01', Money::decimal(1));
    }

    public function testPercentRoundsDown(): void
    {
        $this->assertSame(499, Money::percentOf(9999, 5));
        $this->assertSame(500, Money::percentOf(10000, 5));
        $this->assertSame(0, Money::percentOf(0, 50));
    }
}
