<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Financeiro;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;
use Erp\Http\Financeiro\TituloForm;
use Erp\Support\Dec;
use Erp\Tests\Integration\ErpTestCase;

/** Formulário de títulos: parcelamento, rateio por parcela, marcos de recebimento e validação por campo. */
final class TitulosTelaTest extends ErpTestCase
{
    /** @return array<string,mixed> */
    private static function form(array $extra = []): array
    {
        return $extra + [
            'descricao' => 'Tratamento térmico de postiços', 'documento' => 'NF 4521',
            'plano_conta_id' => (string) PlanoContas::papel('servicos_terceiros_producao'),
            'valor_total' => '1.000,00', 'data_competencia' => self::hoje(), 'data_vencimento' => self::hoje(),
            'rateio_modo' => 'pct', 'rateio' => [['centro_custo_id' => (string) self::cc('3.2'), 'percentual' => '100']],
        ];
    }

    /** @return list<int> valores do rateio da parcela em centavos, do maior para o menor */
    private static function rateio(int $id): array
    {
        return array_map(static fn (array $r): int => Dec::cents((string) $r['valor']),
            DB::all('SELECT valor FROM lancamentos_rateio WHERE lancamento_id = ? ORDER BY valor DESC', [$id]));
    }

    public function testMilReaisEmTresParcelasComRateioSetentaTrintaFechamNoCentavo(): void
    {
        $ids = TituloForm::lancar('PAGAR', self::form([
            'parcelas_qtd' => '3', 'intervalo' => 'mensal',
            'rateio' => [['centro_custo_id' => (string) self::cc('3.2'), 'percentual' => '70'], ['centro_custo_id' => (string) self::cc('3.3'), 'percentual' => '30']],
        ]));
        self::assertCount(3, $ids);
        $t = array_map(static fn (int $id): array => self::lancamento($id), $ids);
        self::assertSame([33_334, 33_333, 33_333], array_map(static fn (array $l): int => Dec::cents((string) $l['valor_total']), $t));
        self::assertSame(['1/3', '2/3', '3/3'], array_map(static fn (array $l): string => $l['parcela'] . '/' . $l['parcelas'], $t));
        self::assertNotNull($t[0]['parcelamento_id']);
        self::assertSame($t[0]['parcelamento_id'], $t[2]['parcelamento_id'], 'as parcelas ficam agrupadas');
        self::assertSame([23_334, 10_000], self::rateio($ids[0]));
        self::assertSame([23_333, 10_000], self::rateio($ids[1]));
        self::assertSame([23_333, 10_000], self::rateio($ids[2]));
        self::assertSame(date('Y-m-d', (int) strtotime(self::hoje())), $t[0]['data_vencimento']);
        self::assertCount(3, Titulos::parcelasDoGrupo($t[1]));
    }

    public function testParcelasEditadasPrecisamSomarOTotal(): void
    {
        try {
            TituloForm::lancar('PAGAR', self::form(['parcelas_qtd' => '2', 'parcelas' => [
                ['vencimento' => self::hoje(), 'valor' => '500,00'], ['vencimento' => self::hoje(), 'valor' => '499,99'],
            ]]));
            self::fail('Aceitou parcelas que não somam o total');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('parcelas', $e->errors);
            self::assertStringContainsString('999,99', $e->errors['parcelas']);
        }
    }

    public function testMarcosDeRecebimentoComplementamADescricaoDaParcela(): void
    {
        $ids = TituloForm::lancar('RECEBER', [
            'descricao' => 'Molde de injeção 2 cavidades — pedido 1058', 'plano_conta_id' => (string) PlanoContas::papel('receita_vendas'),
            'parceiro_id' => (string) self::parceiro(), 'valor_total' => '90.000,00', 'data_competencia' => self::hoje(),
            'data_vencimento' => self::hoje(), 'parcelas_qtd' => '3', 'parcelas' => [
                ['vencimento' => self::hoje(), 'valor' => '27.000,00', 'descricao' => 'Sinal na aprovação do pedido'],
                ['vencimento' => date('Y-m-d', (int) strtotime('+30 days')), 'valor' => '36.000,00', 'descricao' => 'Aprovação do try-out'],
                ['vencimento' => date('Y-m-d', (int) strtotime('+60 days')), 'valor' => '27.000,00', 'descricao' => 'Entrega técnica'],
            ],
            'rateio' => [['centro_custo_id' => (string) self::cc('2.1'), 'percentual' => '100']],
        ]);
        self::assertSame('Molde de injeção 2 cavidades — pedido 1058 — Aprovação do try-out', self::lancamento($ids[1])['descricao']);
        self::assertSame(3_600_000, Dec::cents((string) self::lancamento($ids[1])['valor_total']));
    }

    public function testFormularioVazioDevolveTodosOsErrosPorCampo(): void
    {
        try {
            TituloForm::validar('PAGAR', ['data_competencia' => '31/02/2026', 'parcelas_qtd' => '0']);
            self::fail('Aceitou formulário vazio');
        } catch (ValidationException $e) {
            foreach (['descricao', 'plano_conta_id', 'valor_total', 'data_competencia', 'data_vencimento', 'parcelas_qtd'] as $campo) {
                self::assertArrayHasKey($campo, $e->errors, "sem erro em $campo");
            }
        }
    }

    public function testContaDeReceitaNaoEntraEmContaAPagar(): void
    {
        try {
            TituloForm::validar('PAGAR', self::form(['plano_conta_id' => (string) PlanoContas::papel('receita_vendas')]));
            self::fail('Aceitou conta de receita em conta a pagar');
        } catch (ValidationException $e) {
            self::assertStringContainsString('receita', $e->errors['plano_conta_id'] ?? '');
        }
    }

    public function testCompetenciaEmPeriodoFechadoERecusadaComMensagemClara(): void
    {
        $antes = DB::val('SELECT fechado_ate FROM empresas_unidades WHERE id = ?', [self::$empresa]);
        DB::exec('UPDATE empresas_unidades SET fechado_ate = ? WHERE id = ?', ['2020-12-31', self::$empresa]);
        try {
            TituloForm::lancar('PAGAR', self::form(['data_competencia' => '15/06/2020']));
            self::fail('Aceitou competência em período fechado');
        } catch (ValidationException $e) {
            self::assertStringContainsString('período fechado', $e->errors['data_competencia'] ?? '');
            self::assertStringContainsString('01/01/2021', $e->errors['data_competencia'] ?? '');
        } finally {
            DB::exec('UPDATE empresas_unidades SET fechado_ate = ? WHERE id = ?', [$antes, self::$empresa]);
        }
    }

    public function testParcelamentoMensalMantemODiaOuUsaOUltimoDoMes(): void
    {
        $p = Titulos::planoParcelas(10_000, 3, '2027-01-31');
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], array_column($p, 'vencimento'));
        self::assertSame([3_334, 3_333, 3_333], array_column($p, 'valor'));
        self::assertSame(['2027-01-31', '2027-02-15'], array_column(Titulos::planoParcelas(100, 2, '2027-01-31', 'quinzenal'), 'vencimento'));
    }

    public function testEdicaoDeTituloManualComTravaOtimista(): void
    {
        $id = TituloForm::lancar('PAGAR', self::form())[0];
        $versao = (int) self::lancamento($id)['versao'];
        TituloForm::editar($id, self::form(['descricao' => 'Nitretação de postiços', 'valor_total' => '1.250,00']), $versao);
        $t = self::lancamento($id);
        self::assertSame('Nitretação de postiços', $t['descricao']);
        self::assertSame(125_000, Dec::cents((string) $t['valor_total']));
        self::assertSame([125_000], self::rateio($id));
        $this->expectExceptionMessage('alterado por outra pessoa');
        TituloForm::editar($id, self::form(['descricao' => 'Outra alteração']), $versao);
    }
}
