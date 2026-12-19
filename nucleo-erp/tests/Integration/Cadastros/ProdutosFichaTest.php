<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Cadastros;

use Erp\Core\DB;
use Erp\Domain\Cadastros\ProdutosFicha;
use Erp\Platform\Empresa;

final class ProdutosFichaTest extends CadastrosTestCase
{
    public function testEstoqueSomaDepositosDaEmpresaECustoSoComPermissao(): void
    {
        $id = self::novoProduto('Ficha com dois depósitos', ['preco_venda' => '20.00', 'custo_referencia' => '9.0000']);
        $d1 = self::deposito();
        $d2 = DB::insert('depositos', ['empresa_id' => Empresa::id(), 'nome' => 'Depósito ficha ' . bin2hex(random_bytes(2)), 'padrao' => 0]);
        DB::insert('estoque_saldos', ['produto_id' => $id, 'deposito_id' => $d1, 'quantidade' => '3.000', 'reservado' => '1.000', 'custo_medio' => '10.0000']);
        DB::insert('estoque_saldos', ['produto_id' => $id, 'deposito_id' => $d2, 'quantidade' => '1.000', 'reservado' => '0.000', 'custo_medio' => '14.0000']);

        $f = ProdutosFicha::dados($id, true);
        self::assertSame([4_000, 1_000, 3_000], [$f['estoque'], $f['reservado'], $f['disponivel']]);
        self::assertSame(4_400, $f['valor_estoque'], '3 × 10,00 + 1 × 14,00');
        self::assertSame(110_000, $f['custo_medio'], 'média ponderada 11,00');
        self::assertSame(2_000, $f['preco_atual']);
        self::assertSame(450_000, $f['margem'], '(20 − 11) / 20 = 45%');
        self::assertCount(12, $f['grafico']);
        self::assertNull($f['cobertura_dias'], 'sem saídas, sem cobertura');

        $sem = ProdutosFicha::dados($id, false);
        self::assertNull($sem['custo_medio']);
        self::assertNull($sem['margem']);
        self::assertSame([], $sem['compras']);
        self::assertNull($sem['depositos'][0]['custo_medio']);
    }
}
