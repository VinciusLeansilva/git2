<?php

declare(strict_types=1);

namespace Erp\Tests\Integration;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Rateio;
use Erp\Domain\Titulos;
use Erp\Support\Dec;

final class TitulosTest extends ErpTestCase
{
    private function pagar(int $valor, array $extra = []): int
    {
        return Titulos::criar($extra + [
            'tipo' => 'PAGAR', 'descricao' => 'Despesa de teste', 'plano_conta_id' => self::pc('5.3.4'), 'valor_total' => $valor,
            'data_competencia' => self::hoje(), 'data_vencimento' => self::hoje(),
        ]);
    }

    public function testRateioPercentualFechaNoCentavo(): void
    {
        $linhas = Rateio::normalizar([
            ['centro_custo_id' => self::cc('1'), 'percentual' => '33,3333'],
            ['centro_custo_id' => self::cc('2.1'), 'percentual' => '33,3333'],
            ['centro_custo_id' => self::cc('4'), 'percentual' => '33,3334'],
        ], 10_000, self::$empresa);
        self::assertSame(10_000, array_sum(array_column($linhas, 'valor')));
        self::assertSame(1_000_000, array_sum(array_column($linhas, 'percentual')));
    }

    public function testRateioQueNaoSomaCemPorCentoERecusado(): void
    {
        $this->expectException(ValidationException::class);
        Rateio::normalizar([['centro_custo_id' => self::cc('1'), 'percentual' => '60'], ['centro_custo_id' => self::cc('4'), 'percentual' => '30']], 10_000, self::$empresa);
    }

    public function testCriarComRateioGravaOsValoresPorCentro(): void
    {
        $id = $this->pagar(100_000, ['rateio' => [
            ['centro_custo_id' => self::cc('2.1'), 'percentual' => 700_000], ['centro_custo_id' => self::cc('3.1'), 'percentual' => 300_000],
        ]]);
        $valores = array_map(static fn (array $r): int => Dec::cents((string) $r['valor']), DB::all('SELECT valor FROM lancamentos_rateio WHERE lancamento_id = ? ORDER BY valor DESC', [$id]));
        self::assertSame([70_000, 30_000], $valores);
    }

    public function testBaixaParcialDepoisTotalComJurosEMulta(): void
    {
        $banco = self::banco();
        $saldo0 = Titulos::saldoConta($banco);
        $id = $this->pagar(100_000);
        $antes = self::dre();

        Titulos::baixar($id, ['data_pagamento' => self::hoje(), 'conta_financeira_id' => $banco, 'valor' => 40_000]);
        $t = self::lancamento($id);
        self::assertSame('PARCIAL', $t['status']);
        self::assertSame(40_000, Dec::cents((string) $t['valor_liquidado']));

        $liq = Titulos::baixar($id, ['data_pagamento' => self::hoje(), 'conta_financeira_id' => $banco, 'valor' => 60_000, 'juros' => 1_000, 'multa' => 1_200]);
        self::assertSame('LIQUIDADO', self::lancamento($id)['status']);
        self::assertSame(62_200, Dec::cents((string) DB::val('SELECT valor_movimentado FROM lancamentos_liquidacoes WHERE id = ?', [$liq])));
        self::assertSame($saldo0 - 102_200, Titulos::saldoConta($banco));
        self::assertSame(-2_200, self::delta($antes, self::dre())['despesas_financeiras'] ?? 0, 'juros e multa vão para despesas financeiras');

        Titulos::estornarBaixa($liq, 'Pagamento devolvido pelo banco');
        self::assertSame('PARCIAL', self::lancamento($id)['status']);
        self::assertSame($saldo0 - 40_000, Titulos::saldoConta($banco));
        self::assertArrayNotHasKey('despesas_financeiras', self::delta($antes, self::dre()), 'estorno da baixa desfaz os juros');
    }

    public function testRecebimentoComDescontoConcedido(): void
    {
        $banco = self::banco();
        $saldo0 = Titulos::saldoConta($banco);
        $id = Titulos::criar([
            'tipo' => 'RECEBER', 'descricao' => 'Serviço de teste', 'plano_conta_id' => self::pc('1.2'), 'valor_total' => 10_000,
            'data_competencia' => self::hoje(), 'data_vencimento' => self::hoje(), 'parceiro_id' => self::parceiro(),
        ]);
        $antes = self::dre();
        Titulos::baixar($id, ['data_pagamento' => self::hoje(), 'conta_financeira_id' => $banco, 'desconto' => 500]);
        self::assertSame($saldo0 + 9_500, Titulos::saldoConta($banco));
        self::assertSame(-500, self::delta($antes, self::dre())['despesas_financeiras'] ?? 0);
    }

    public function testNaoCancelaTituloComBaixaENemAceitaMotivoCurto(): void
    {
        $id = $this->pagar(5_000);
        Titulos::baixar($id, ['data_pagamento' => self::hoje(), 'conta_financeira_id' => self::banco(), 'valor' => 1_000]);
        try {
            Titulos::cancelar($id, 'Lançado por engano no sistema');
            self::fail('Cancelou título com baixa');
        } catch (ValidationException) {
            self::assertSame('PARCIAL', self::lancamento($id)['status']);
        }
        $this->expectException(ValidationException::class);
        Titulos::cancelar($this->pagar(5_000), 'curto');
    }

    public function testEstornoDeTituloGeraEspelhoEZeraADre(): void
    {
        $antes = self::dre();
        $id = $this->pagar(33_333);
        self::assertSame(-33_333, self::delta($antes, self::dre())['despesas_fixas'] ?? 0);
        $est = Titulos::estornar($id, 'Despesa pertence a outra empresa');
        $e = self::lancamento($est);
        self::assertSame(-1, (int) $e['sinal']);
        self::assertSame($id, (int) $e['estorno_de_id']);
        self::assertSame(1, (int) self::lancamento($id)['estornado']);
        self::assertArrayNotHasKey('despesas_fixas', self::delta($antes, self::dre()));
    }

    public function testTransferenciaEntreContasEEstorno(): void
    {
        $banco = self::banco();
        $caixa = self::caixa();
        [$b0, $c0] = [Titulos::saldoConta($banco), Titulos::saldoConta($caixa)];
        $id = Titulos::transferir(['conta_origem_id' => $banco, 'conta_destino_id' => $caixa, 'valor' => 25_000, 'data' => self::hoje(), 'descricao' => 'Troco do caixa']);
        self::assertSame([$b0 - 25_000, $c0 + 25_000], [Titulos::saldoConta($banco), Titulos::saldoConta($caixa)]);
        Titulos::estornarTransferencia($id, 'Transferência feita em duplicidade');
        self::assertSame([$b0, $c0], [Titulos::saldoConta($banco), Titulos::saldoConta($caixa)]);
    }
}
