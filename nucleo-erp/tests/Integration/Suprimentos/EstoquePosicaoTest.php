<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Suprimentos;

use Erp\Core\DB;
use Erp\Domain\Estoque;
use Erp\Http\Estoque\EstoqueController;
use Erp\Tests\Integration\ErpTestCase;

final class EstoquePosicaoTest extends ErpTestCase
{
    public function testConsumoDe90DiasContaProducaoEConsumoMenosEstornos(): void
    {
        $p = self::produto();
        $dep = self::deposito();
        Estoque::movimentar($p, $dep, 100_000, 'ENTRADA', 250_000, 'COMPRA', 1);
        Estoque::movimentar($p, $dep, -30_500, 'SAIDA', null, 'PRODUCAO', 77);
        Estoque::movimentar($p, $dep, -4_500, 'SAIDA', null, 'CONSUMO');
        $venda = Estoque::movimentar($p, $dep, -5_000, 'SAIDA', null, 'VENDA', 9);
        Estoque::estornar((int) $venda['movimento_id'], 'Venda cancelada pelo cliente');

        [$sql, $params] = Estoque::sqlConsumo([$dep]);
        $consumo = DB::val('SELECT consumo FROM (' . $sql . ') c WHERE c.produto_id = ?', array_merge($params, [$p]));
        self::assertSame('35.000', $consumo, 'produção 30,5 + consumo 4,5; a venda estornada não conta');

        // Disponível 65 kg ÷ (35 kg / 90 dias) = 167 dias de cobertura.
        self::assertSame(167, EstoqueController::cobertura(['consumo' => $consumo, 'disponivel' => '65.000']));
        self::assertNull(EstoqueController::cobertura(['consumo' => '0', 'disponivel' => '65.000']));
    }

    public function testOrigemDoKardexTemRotuloELink(): void
    {
        self::assertSame('Ordem de produção', Estoque::origemRotulo('PRODUCAO'));
        self::assertSame('/producao/ordens/77', Estoque::origemLink('PRODUCAO', 77));
        self::assertSame('Consumo na produção', Estoque::origemRotulo('CONSUMO'));
        self::assertNull(Estoque::origemLink('CONSUMO', null));
        self::assertSame('/compras/5', Estoque::origemLink('COMPRA', 5));
    }

    public function testCustoMedioDaPosicaoSemFloat(): void
    {
        self::assertSame(223_738, EstoqueController::custoMedio(['saldo' => '113.040', 'valor' => '2529.13']));
        self::assertSame(0, EstoqueController::custoMedio(['saldo' => '0.000', 'valor' => '0.00']));
    }
}
