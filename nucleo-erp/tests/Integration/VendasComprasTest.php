<?php

declare(strict_types=1);

namespace Erp\Tests\Integration;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Compras;
use Erp\Domain\Estoque;
use Erp\Domain\Titulos;
use Erp\Domain\Vendas;
use Erp\Support\Dec;

final class VendasComprasTest extends ErpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::setting('vendas_aliquota_impostos', '6.00');
    }

    /** @return array{0:int,1:int} produto e venda (2 × R$ 100,00; custo médio R$ 50,00) */
    private function pedido(?int $cliente): array
    {
        $p = self::produto('100.00', '50.00');
        Estoque::movimentar($p, self::deposito(), 10_000, 'ENTRADA', 500_000);
        $v = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => $cliente, 'itens' => [['produto_id' => $p, 'quantidade' => 2_000]]]);
        return [$p, $v];
    }

    public function testFaturamentoReconheceReceitaImpostosCmvEBaixaEstoque(): void
    {
        [$p, $v] = $this->pedido(self::parceiro());
        self::assertSame(2_000, Estoque::saldo($p, self::deposito())['reservado'], 'pedido aprovado reserva o estoque');
        $banco = self::banco();
        $saldo0 = Titulos::saldoConta($banco);
        $antes = self::dre();

        $r = Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma('PIX'), 'valor' => 20_000]]]);

        self::assertSame(10_000, $r['cmv']);
        self::assertSame(1_200, $r['impostos']);
        self::assertSame(8_800, $r['lucro_bruto']);
        $delta = self::delta($antes, self::dre());
        self::assertSame(20_000, $delta['receita_bruta']);
        self::assertSame(-1_200, $delta['deducoes']);
        self::assertSame(-10_000, $delta['custos_variaveis']);
        self::assertSame($saldo0 + 20_000, Titulos::saldoConta($banco), 'PIX entra liquidado no banco');
        $saldo = Estoque::saldo($p, self::deposito());
        self::assertSame([8_000, 0], [$saldo['quantidade'], $saldo['reservado']]);
        self::assertSame('FATURADO', DB::val('SELECT status FROM vendas WHERE id = ?', [$v]));
    }

    public function testCancelamentoDesfazReceitaEstoqueERecebimento(): void
    {
        [$p, $v] = $this->pedido(self::parceiro());
        $banco = self::banco();
        $saldo0 = Titulos::saldoConta($banco);
        $antes = self::dre();
        Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma('PIX'), 'valor' => 20_000]]]);
        Vendas::cancelar($v, 'Cliente desistiu da compra');
        self::assertSame([], self::delta($antes, self::dre()), 'DRE volta ao que era');
        self::assertSame($saldo0, Titulos::saldoConta($banco));
        self::assertSame(10_000, Estoque::saldo($p, self::deposito())['quantidade']);
        self::assertSame('CANCELADO', DB::val('SELECT status FROM vendas WHERE id = ?', [$v]));
    }

    public function testBoletoExigeClienteMasCartaoNao(): void
    {
        [, $v] = $this->pedido(null);
        try {
            Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma('BOLETO'), 'valor' => 20_000]]]);
            self::fail('Faturou boleto sem cliente');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('cliente_id', $e->errors);
        }
        $r = Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma('CARTAO_CREDITO'), 'valor' => 20_000, 'parcelas' => 2]]]);
        self::assertCount(2, $r['titulos'], 'cartão em 2x gera dois recebíveis da credenciadora');
    }

    public function testLimiteDeCreditoDoCliente(): void
    {
        self::setting('vendas_desconto_max_percentual', '10');
        $cliente = self::parceiro(limite: '150.00');
        [, $v] = $this->pedido($cliente);
        // Administrador tem financeiro.lancar e pode liberar acima do limite.
        $r = Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma('BOLETO'), 'valor' => 20_000]]]);
        self::assertCount(1, $r['titulos']);
    }

    public function testCompraParaEstoqueRateiaFreteNoCustoENaoAfetaADre(): void
    {
        $a = self::produto('30.00', '10.00');
        $b = self::produto('50.00', '20.00');
        $forn = self::parceiro(false, true);
        $antes = self::dre();
        $id = Compras::salvar(null, ['fornecedor_id' => $forn, 'frete' => 1_500, 'itens' => [
            ['produto_id' => $a, 'quantidade' => 10_000, 'custo_unitario' => 100_000],
            ['produto_id' => $b, 'quantidade' => 5_000, 'custo_unitario' => 200_000],
        ]]);
        Compras::aprovar($id);
        $r = Compras::receber($id);
        self::assertSame(2, $r['entradas']);
        self::assertSame(107_500, Estoque::saldo($a, self::deposito())['custo_medio'], '10,00 + 7,50 de frete ÷ 10');
        self::assertSame(215_000, Estoque::saldo($b, self::deposito())['custo_medio'], '20,00 + 7,50 de frete ÷ 5');
        $total = array_sum(array_map(static fn ($t): int => Dec::cents((string) DB::val('SELECT valor_total FROM lancamentos WHERE id = ?', [$t])), $r['titulos']));
        self::assertSame(21_500, $total);
        self::assertSame([], self::delta($antes, self::dre()), 'compra para estoque é patrimonial: o custo vai à DRE na venda (CMV)');
    }

    public function testCompraParaConsumoVaiDiretoParaADespesa(): void
    {
        $material = self::produto('0.00', '8.00', controla: false);
        $antes = self::dre();
        $id = Compras::salvar(null, ['fornecedor_id' => self::parceiro(false, true), 'plano_conta_id' => self::pc('5.3.4'), 'itens' => [
            ['produto_id' => $material, 'quantidade' => 3_000, 'custo_unitario' => 80_000],
        ]]);
        Compras::aprovar($id);
        $r = Compras::receber($id);
        self::assertSame(0, $r['entradas']);
        self::assertTrue($r['consumo']);
        self::assertSame(-2_400, self::delta($antes, self::dre())['despesas_fixas'] ?? 0);
    }

    public function testCompraParaEstoqueRecusaItemSemControleDeEstoque(): void
    {
        $this->expectException(ValidationException::class);
        Compras::salvar(null, ['fornecedor_id' => self::parceiro(false, true), 'itens' => [
            ['produto_id' => self::produto(controla: false), 'quantidade' => 1_000, 'custo_unitario' => 10_000],
        ]]);
    }
}
