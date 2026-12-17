<?php

declare(strict_types=1);

namespace Loja\Tests\Unit;

use Loja\Domain\PixBrCode;
use PHPUnit\Framework\TestCase;

final class PixBrCodeTest extends TestCase
{
    public function testCrcMatchesCentralBankExample(): void
    {
        $payload = '00020126580014br.gov.bcb.pix0136123e4567-e12b-12d1-a456-4266554400005204000053039865802BR5913Fulano de Tal6008BRASILIA62070503***6304';
        $this->assertSame('1D3D', PixBrCode::crc16($payload));
    }

    public function testPayloadStructureAndCrc(): void
    {
        $p = PixBrCode::payload('pix@exemplo.com.br', 'Loja Aula Viva Ltda', 'São Paulo', 12345, 'PED1001');
        $this->assertStringStartsWith('000201', $p);
        $this->assertStringContainsString('0014br.gov.bcb.pix', $p);
        $this->assertStringContainsString('0118pix@exemplo.com.br', $p);
        $this->assertStringContainsString('5406123.45', $p);
        $this->assertStringContainsString('5802BR', $p);
        $this->assertStringContainsString('5919LOJA AULA VIVA LTDA', $p);
        $this->assertStringContainsString('6009SAO PAULO', $p);
        $this->assertStringContainsString('62110507PED1001', $p);
        $body = substr($p, 0, -4);
        $this->assertSame(PixBrCode::crc16($body), substr($p, -4));
    }

    public function testTruncatesLongNamesAndCities(): void
    {
        $p = PixBrCode::payload('12345678909', str_repeat('Nome Muito Longo ', 4), 'Cidade Com Nome Gigantesco', 100, 'X');
        $this->assertMatchesRegularExpression('/5925[A-Z ]{25}60/', $p);
        $this->assertStringContainsString('6015CIDADE COM NOME', $p);
    }

    public function testZeroAmountOmitsField54(): void
    {
        $p = PixBrCode::payload('chave@x.com', 'Loja', 'Recife', 0, 'ABC');
        $this->assertStringNotContainsString('5404', $p);
        $this->assertStringNotContainsString('54', substr($p, strpos($p, '5303986') + 7, 2));
    }

    public function testNormalizesKeys(): void
    {
        $this->assertSame('+5511987654321', PixBrCode::normalizeKey('(11) 98765-4321'));
        $this->assertSame('52998224725', PixBrCode::normalizeKey('529.982.247-25'));
        $this->assertSame('11222333000181', PixBrCode::normalizeKey('11.222.333/0001-81'));
        $this->assertSame('pix@loja.com', PixBrCode::normalizeKey('PIX@Loja.com'));
        $this->assertSame('+5511999990000', PixBrCode::normalizeKey('+55 11 99999-0000'));
        $this->assertSame('123e4567-e12b-12d1-a456-426655440000', PixBrCode::normalizeKey('123E4567-E12B-12D1-A456-426655440000'));
    }

    public function testRejectsEmptyKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PixBrCode::payload('', 'Loja', 'Cidade', 100, 'X');
    }
}
