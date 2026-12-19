<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Core\DB;
use Erp\Core\Settings;
use Erp\Domain\Estoque;
use Erp\Domain\Fiscal\Certificado;
use Erp\Domain\Fiscal\Sefaz;
use Erp\Domain\Fiscal\SefazSimulada;
use Erp\Domain\Vendas;
use Erp\Platform\Numeracao;
use Erp\Support\Dec;
use Erp\Tests\Integration\ErpTestCase;

/** Base dos testes fiscais: emitente de ferramentaria (Simples Nacional, SP) e vendas faturadas prontas para a NF-e. */
abstract class FiscalTestCase extends ErpTestCase
{
    protected const CNPJ = '11222333000181';
    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        DB::update('empresas_unidades', [
            'razao_social' => 'FERRAMENTARIA DE TESTES LTDA', 'cnpj' => self::CNPJ, 'ie' => '110042490114', 'crt' => 1, 'cnae' => '2543800',
            'cep' => '01001000', 'logradouro' => 'Rua das Ferramentas', 'numero' => '100', 'bairro' => 'Distrito Industrial',
            'cidade' => 'São Paulo', 'uf' => 'SP', 'codigo_municipio' => '3550308', 'telefone' => '1133334444',
        ], 'id = ?', [self::$empresa]);
        self::setting('fiscal_ambiente', '2');
        self::setting('fiscal_serie', '1');
        self::setting('fiscal_transporte', 'simulado');
        self::setting('fiscal_simulacao_rejeicao', '');
        self::setting('vendas_aliquota_impostos', '6.00');
        Sefaz::usar(new SefazSimulada());
        self::semCertificado();
    }

    /**
     * Os testes da produção criam vendas com MAX(numero)+1, fora da Numeracao; afasta a sequência de vendas
     * para que as vendas criadas aqui não provoquem colisão de número nos testes seguintes.
     */
    public static function tearDownAfterClass(): void
    {
        Numeracao::definir('VENDA', Numeracao::espiar('VENDA', self::$empresa) + 1000, self::$empresa);
        parent::tearDownAfterClass();
    }

    protected static function semCertificado(): void
    {
        foreach (['fiscal_certificado_arquivo', 'fiscal_certificado_senha', 'fiscal_certificado_validade', 'fiscal_certificado_cnpj'] as $k) {
            self::setting($k, '');
        }
        Certificado::limparCache();
    }

    protected static function comCertificado(string $cnpj = self::CNPJ): void
    {
        Certificado::instalar(Fixtures\CertificadoTeste::pfx('senha-teste', $cnpj), 'senha-teste');
    }

    /** Cliente contribuinte com cadastro completo. */
    protected static function cliente(string $uf = 'SP', string $cidade = 'Jundiaí', string $ibge = '3525904'): int
    {
        $id = self::parceiro();
        DB::update('parceiros', [
            'documento' => self::cnpjValido(), 'ie' => '407001234560', 'ie_indicador' => 1, 'cep' => '13201000', 'logradouro' => 'Av. dos Moldes',
            'numero' => '55', 'bairro' => 'Centro', 'cidade' => $cidade, 'uf' => $uf, 'codigo_municipio' => $ibge, 'email' => 'compras@cliente.invalid',
        ], 'id = ?', [$id]);
        return $id;
    }

    protected static function grupo(string $csosn, string $interno, string $inter): int
    {
        return DB::insert('grupos_tributarios', ['nome' => "Teste $interno", 'icms_cst' => $csosn, 'cfop_interno' => $interno, 'cfop_interestadual' => $inter]);
    }

    /** Produto da ferramentaria (molde 8480.71.00 por padrão) com estoque. */
    protected static function item(string $preco, string $ncm = '84807100', ?int $grupo = null, string $tipo = 'PRODUTO'): int
    {
        $p = self::produto($preco, '10.00', $tipo === 'PRODUTO', $tipo);
        DB::update('produtos', ['ncm' => $tipo === 'SERVICO' || $ncm === '' ? null : $ncm, 'grupo_tributario_id' => $grupo, 'origem' => 0], 'id = ?', [$p]);
        if ($tipo === 'PRODUTO') {
            Estoque::movimentar($p, self::deposito(), 100_000, 'ENTRADA', 100_000);
        }
        return $p;
    }

    /**
     * Venda faturada.
     * @param list<array{0:int,1:int}> $itens [produto_id, quantidade em milésimos]
     * @param array<string,mixed> $extra
     */
    protected static function vendaFaturada(int $cliente, array $itens, string $forma = 'PIX', array $extra = []): int
    {
        $v = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => $cliente, 'itens' => array_map(
            static fn (array $i): array => ['produto_id' => $i[0], 'quantidade' => $i[1]], $itens)] + $extra);
        $total = Dec::cents((string) DB::val('SELECT total FROM vendas WHERE id = ?', [$v]));
        Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma($forma), 'valor' => $total]]]);
        return $v;
    }

    /** CNPJ válido e único (12 dígitos aleatórios + DVs). */
    protected static function cnpjValido(): string
    {
        $b = sprintf('%08d0001', random_int(10_000_000, 99_999_999));
        foreach ([[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]] as $pesos) {
            $s = 0;
            foreach ($pesos as $i => $w) {
                $s += (int) $b[$i] * $w;
            }
            $r = $s % 11;
            $b .= (string) ($r < 2 ? 0 : 11 - $r);
        }
        return $b;
    }

    protected static function seq(): int
    {
        return ++self::$n;
    }

    protected static function cfg(string $k): string
    {
        return (string) Settings::get($k, '');
    }
}
