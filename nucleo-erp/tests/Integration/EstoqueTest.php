<?php

declare(strict_types=1);

namespace Erp\Tests\Integration;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Estoque;

final class EstoqueTest extends ErpTestCase
{
    public function testCustoMedioPonderadoNasEntradasESaidaPeloCustoMedio(): void
    {
        $p = self::produto();
        $d = self::deposito();
        Estoque::movimentar($p, $d, 10_000, 'ENTRADA', 100_000);
        $r = Estoque::movimentar($p, $d, 10_000, 'ENTRADA', 200_000);
        self::assertSame(150_000, $r['custo_medio'], 'média de 10 × 10,00 e 10 × 20,00');
        self::assertSame(20_000, $r['saldo']);

        $s = Estoque::movimentar($p, $d, -5_000, 'SAIDA');
        self::assertSame(7_500, $s['custo_total'], '5 unidades a 15,00');
        self::assertSame(150_000, $s['custo_medio'], 'saída não altera o custo médio');
        self::assertSame(15_000, $s['saldo']);
    }

    public function testEstornoDeEntradaRetiraOValorDaMedia(): void
    {
        $p = self::produto();
        $d = self::deposito();
        Estoque::movimentar($p, $d, 10_000, 'ENTRADA', 100_000);
        $e2 = Estoque::movimentar($p, $d, 10_000, 'ENTRADA', 200_000);
        Estoque::movimentar($p, $d, -5_000, 'SAIDA');
        Estoque::estornar($e2['movimento_id'], 'Nota fiscal lançada em duplicidade');
        $saldo = Estoque::saldo($p, $d);
        self::assertSame(5_000, $saldo['quantidade']);
        self::assertSame(50_000, $saldo['custo_medio'], '(15 × 15,00 − 10 × 20,00) ÷ 5 = 5,00');
        self::assertSame(2, (int) DB::val("SELECT COUNT(*) FROM estoque_movimentos WHERE produto_id = ? AND tipo = 'ENTRADA'", [$p]), 'o kardex mantém o movimento original');
    }

    public function testSaidaSemSaldoEBloqueada(): void
    {
        self::setting('estoque_permite_negativo', '0');
        $p = self::produto();
        $d = self::deposito();
        Estoque::movimentar($p, $d, 2_000, 'ENTRADA', 100_000);
        $this->expectException(ValidationException::class);
        Estoque::movimentar($p, $d, -3_000, 'SAIDA');
    }

    public function testProdutoQueNaoControlaEstoqueNaoGeraMovimento(): void
    {
        $p = self::produto(controla: false);
        self::assertNull(Estoque::movimentar($p, self::deposito(), 1_000, 'ENTRADA', 100_000));
    }

    public function testAjusteDeInventarioGeraPerdaNaDre(): void
    {
        $p = self::produto();
        $d = self::deposito();
        Estoque::movimentar($p, $d, 10_000, 'ENTRADA', 120_000);
        $antes = self::dre();
        Estoque::ajustar($p, $d, -2_000, 'Quebra constatada na contagem');
        $delta = self::delta($antes, self::dre());
        self::assertSame(-2_400, $delta['custos_variaveis'] ?? 0, '2 unidades a 12,00 em perdas de estoque');
        self::assertSame(8_000, Estoque::saldo($p, $d)['quantidade']);
    }
}
