<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Domain\Fiscal\Chave;
use PHPUnit\Framework\TestCase;

final class ChaveTest extends TestCase
{
    public function testDigitoVerificadorModulo11(): void
    {
        // Pesos 2..9 da direita para a esquerda, resto < 2 => 0 (conferido de forma independente).
        self::assertSame(2, Chave::dv('3517031122233300018155001000000123100000123'));
        $c = Chave::montar(35, '2612', '11222333000181', 55, 1, 123, 1, '87654321');
        self::assertSame(44, strlen($c));
        self::assertSame('35261211222333000181550010000001231876543214', $c);
        self::assertTrue(Chave::valida($c));
        $errada = substr($c, 0, 43) . (string) ((((int) $c[43]) + 1) % 10);
        self::assertFalse(Chave::valida($errada));
    }

    public function testCodigoNumericoNaoRepeteONumeroNemESequencia(): void
    {
        for ($n = 1; $n < 300; $n++) {
            $c = Chave::codigoNumerico($n);
            self::assertMatchesRegularExpression('/^\d{8}$/', $c);
            self::assertNotSame(str_pad((string) $n, 8, '0', STR_PAD_LEFT), $c);
            self::assertNotContains($c, ['12345678', '23456789', '87654321', '00000000', '11111111']);
        }
    }

    public function testFormatacaoEmBlocos(): void
    {
        $c = Chave::montar(35, '2612', '11222333000181', 55, 1, 1, 1, '13572468');
        self::assertSame(54, strlen(Chave::formatar($c)));
    }
}
