<?php

declare(strict_types=1);

namespace Loja\Tests\Unit;

use Loja\Core\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testCpf(): void
    {
        $this->assertTrue(Validator::cpf('529.982.247-25'));
        $this->assertTrue(Validator::cpf('11144477735'));
        $this->assertFalse(Validator::cpf('529.982.247-24'));
        $this->assertFalse(Validator::cpf('111.111.111-11'));
        $this->assertFalse(Validator::cpf('123'));
    }

    public function testCnpj(): void
    {
        $this->assertTrue(Validator::cnpj('11.222.333/0001-81'));
        $this->assertFalse(Validator::cnpj('11.222.333/0001-82'));
        $this->assertFalse(Validator::cnpj('00000000000000'));
    }

    public function testEmailAndPhone(): void
    {
        $this->assertTrue(Validator::email('ana.souza@escola.edu.br'));
        $this->assertFalse(Validator::email('ana@local'));
        $this->assertFalse(Validator::email('não é email'));
        $this->assertTrue(Validator::phone('(11) 98765-4321'));
        $this->assertTrue(Validator::phone('1133334444'));
        $this->assertTrue(Validator::phone('+55 21 99999-8888'));
        $this->assertFalse(Validator::phone('12345'));
    }

    public function testUfFromCep(): void
    {
        $this->assertSame('SP', Validator::ufFromCep('01310-100'));
        $this->assertSame('RJ', Validator::ufFromCep('22041001'));
        $this->assertSame('DF', Validator::ufFromCep('70040-010'));
        $this->assertSame('GO', Validator::ufFromCep('74000000'));
        $this->assertSame('AM', Validator::ufFromCep('69005-000'));
        $this->assertSame('RS', Validator::ufFromCep('90010-000'));
        $this->assertSame('PE', Validator::ufFromCep('50030-000'));
        $this->assertNull(Validator::ufFromCep('123'));
        $this->assertFalse(Validator::cep('00000000'));
        $this->assertTrue(Validator::cep('01310-100'));
    }
}
