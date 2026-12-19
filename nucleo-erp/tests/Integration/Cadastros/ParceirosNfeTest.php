<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Cadastros;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Parceiros;

/** Dados do destinatário exigidos pela NF-e: IBGE, IE/indicador e endereço completo do cliente. */
final class ParceirosNfeTest extends CadastrosTestCase
{
    private static function cnpj(): string
    {
        $n = str_pad((string) random_int(1, 99_999_999), 8, '0', STR_PAD_LEFT) . '0001';
        foreach ([[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]] as $pesos) {
            $s = 0;
            foreach ($pesos as $i => $p) {
                $s += (int) $n[$i] * $p;
            }
            $n .= (string) ($s % 11 < 2 ? 0 : 11 - $s % 11);
        }
        return $n;
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private static function cliente(array $extra = []): array
    {
        return $extra + ['tipo_pessoa' => 'J', 'nome' => 'Cliente NF-e teste', 'documento' => self::cnpj(), 'cliente' => '1',
            'ie_indicador' => '1', 'ie' => '110.042.490.114', 'cep' => '01310-100', 'logradouro' => 'Av. Paulista', 'numero' => '1000',
            'bairro' => 'Bela Vista', 'cidade' => 'São Paulo', 'uf' => 'SP', 'codigo_municipio' => '3550308'];
    }

    /** @param array<string,mixed> $in @return array<string,string> */
    private static function erros(array $in): array
    {
        try {
            Parceiros::normalizar($in);
        } catch (ValidationException $e) {
            return $e->errors;
        }
        return [];
    }

    public function testCodigoIbgeTamanhoUfEDigito(): void
    {
        self::assertTrue(Parceiros::ibgeValido('3550308'));
        self::assertTrue(Parceiros::ibgeValido('4209102'), 'Joinville');
        self::assertTrue(Parceiros::ibgeValido('4305871'), 'exceção oficial');
        self::assertFalse(Parceiros::ibgeValido('3550309'));
        self::assertStringContainsString('7 dígitos', self::erros(self::cliente(['codigo_municipio' => '35503']))['codigo_municipio']);
        self::assertStringContainsString('não é de PR', self::erros(self::cliente(['uf' => 'PR', 'ie' => '1234567890']))['codigo_municipio']);
        self::assertStringContainsString('dígito verificador', self::erros(self::cliente(['codigo_municipio' => '3550309']))['codigo_municipio']);
        self::assertSame([], self::erros(self::cliente()));
    }

    public function testIsentoIeEIndicador(): void
    {
        $d = Parceiros::normalizar(self::cliente(['ie' => 'isento']));
        self::assertSame([2, null], [$d['ie_indicador'], $d['ie']]);
        self::assertArrayHasKey('ie', self::erros(self::cliente(['ie_indicador' => '2', 'ie' => '110042490114'])));
        self::assertArrayHasKey('ie', self::erros(self::cliente(['ie' => ''])));
        self::assertStringContainsString('só números', self::erros(self::cliente(['ie' => '11004249011X']))['ie']);
        self::assertSame('A inscrição estadual de SP tem 12 dígitos.', self::erros(self::cliente(['ie' => '1100424901']))['ie']);
        self::assertSame('P011004249011', Parceiros::normalizar(self::cliente(['ie' => 'P-011004249.011']))['ie'], 'produtor rural de SP');
        $pf = Parceiros::normalizar(self::cliente(['tipo_pessoa' => 'F', 'documento' => '', 'nome' => 'Fulano de Tal', 'ie' => '']));
        self::assertSame(9, $pf['ie_indicador'], 'pessoa física fica como não contribuinte');
    }

    public function testClienteExigeEnderecoCompletoFornecedorNao(): void
    {
        $e = self::erros(self::cliente(['cep' => '', 'logradouro' => '', 'numero' => '', 'bairro' => '', 'codigo_municipio' => '']));
        foreach (['cep', 'logradouro', 'numero', 'bairro', 'codigo_municipio'] as $k) {
            self::assertArrayHasKey($k, $e, $k);
        }
        $forn = ['tipo_pessoa' => 'J', 'nome' => 'Fornecedor sem endereço', 'fornecedor' => '1', 'uf' => 'SP'];
        self::assertSame([], self::erros($forn));
        $id = Parceiros::salvar(null, self::cliente(['numero' => 'S/N']));
        self::assertSame(['3550308', '110042490114', 1], array_values(DB::one('SELECT codigo_municipio, ie, ie_indicador FROM parceiros WHERE id = ?', [$id]) ?? []));
    }
}
