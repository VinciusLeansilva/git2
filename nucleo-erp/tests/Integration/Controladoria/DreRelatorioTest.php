<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Controladoria;

use Erp\Core\DB;
use Erp\Domain\Dre;
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;
use Erp\Platform\Auth;
use Erp\Tests\Integration\ErpTestCase;

/**
 * DRE gerencial (fatia 1): relatório igual à soma dos lançamentos, drill-down que fecha com a conta,
 * regime de caixa, custo de conversão por centro (leitura para a produção) e restrição do Gestor de Área.
 * Usa um mês isolado (março/2031) para que os valores não dependam de outros testes.
 */
final class DreRelatorioTest extends ErpTestCase
{
    private const DE = '2031-03-01';
    private const ATE = '2031-03-31';

    private static function despesa(int $conta, int $cc, int $valor, string $data = '2031-03-10'): int
    {
        return Titulos::criar([
            'tipo' => 'PAGAR', 'descricao' => 'Despesa de teste DRE', 'plano_conta_id' => $conta, 'valor_total' => $valor,
            'data_competencia' => $data, 'data_vencimento' => $data, 'rateio' => [['centro_custo_id' => $cc, 'percentual' => 1_000_000]],
        ], false);
    }

    private static function receita(int $valor, string $data = '2031-03-12'): int
    {
        return Titulos::criar([
            'tipo' => 'RECEBER', 'descricao' => 'Serviço de usinagem (teste)', 'plano_conta_id' => PlanoContas::papel('receita_servicos'), 'valor_total' => $valor,
            'data_competencia' => $data, 'data_vencimento' => $data, 'rateio' => [['centro_custo_id' => self::cc('2.1'), 'percentual' => 1_000_000]],
        ], false);
    }

    /** @return array<string,int> */
    private static function linhas(array $rel): array
    {
        $o = [];
        foreach ($rel['linhas'] as $l) {
            $o[$l['chave']] = (int) $l['valor'];
        }
        return $o;
    }

    private static function conta(array $rel, int $contaId): ?array
    {
        foreach ($rel['linhas'] as $l) {
            foreach ($l['subgrupos'] ?? [] as $sg) {
                foreach ($sg['contas'] as $c) {
                    if ((int) $c['id'] === $contaId) {
                        return $c;
                    }
                }
            }
        }
        return null;
    }

    public function testRelatorioBateComGerarEComOsLancamentos(): void
    {
        $antes = self::linhas(Dre::relatorio(['de' => self::DE, 'ate' => self::ATE]));
        self::receita(500_000);
        self::despesa(self::pc('5.4.2'), self::cc('2.2'), 120_000);
        self::despesa(PlanoContas::papel('materia_prima'), self::cc('3.2'), 80_000);
        $rel = Dre::relatorio(['de' => self::DE, 'ate' => self::ATE]);
        $d = self::delta($antes, self::linhas($rel));

        self::assertSame(500_000, $d['receita_bruta']);
        self::assertSame(-80_000, $d['custos_variaveis'], 'Matéria-prima entra em custos de produção');
        self::assertSame(-120_000, $d['despesas_fixas']);
        self::assertSame(300_000, $d['lucro_liquido']);
        self::assertSame(self::dre(self::DE, self::ATE), self::linhas($rel), 'relatorio() e gerar() precisam fechar linha a linha');

        // Subgrupo industrial: matéria-prima aparece em "producao" e não em CPV.
        $custos = array_values(array_filter($rel['linhas'], static fn (array $l): bool => $l['chave'] === 'custos_variaveis'))[0];
        $chaves = array_column($custos['subgrupos'], 'chave');
        self::assertContains('producao', $chaves);
    }

    public function testDrillDownSomaOValorDaConta(): void
    {
        $conta = self::pc('5.4.2');
        self::despesa($conta, self::cc('2.2'), 33_333);
        self::despesa($conta, self::cc('1'), 10_001, '2031-03-20');
        $rel = Dre::relatorio(['de' => self::DE, 'ate' => self::ATE]);
        $c = self::conta($rel, $conta);
        self::assertNotNull($c);
        $dl = Dre::lancamentos(['de' => self::DE, 'ate' => self::ATE], $conta);
        self::assertSame($c['valor'], $dl['total']);
        self::assertGreaterThanOrEqual(2, count($dl['linhas']));
        $soma = array_sum(array_column($dl['linhas'], 'valor'));
        self::assertSame($dl['total'], $soma);

        // Filtro por centro: só a parte do 2.2.
        $soCc = Dre::lancamentos(['de' => self::DE, 'ate' => self::ATE, 'centros' => [self::cc('2.2')]], $conta);
        self::assertSame(0, $soCc['total'] % 1, 'valor inteiro em centavos');
        self::assertLessThan(abs($dl['total']), abs($soCc['total']));
    }

    public function testRegimeDeCaixaReconheceNoRecebimento(): void
    {
        // Venda de serviço com competência no mês passado, recebida hoje: no caixa entra hoje.
        $de = $ate = self::hoje();
        $comp = date('Y-m-d', (int) strtotime('first day of last month'));
        $conta = PlanoContas::papel('receita_servicos');
        $antes = self::linhas(Dre::relatorio(['de' => $de, 'ate' => $ate, 'regime' => 'caixa']));
        $id = self::receita(250_000, $comp);
        self::assertSame([], self::delta($antes, self::linhas(Dre::relatorio(['de' => $de, 'ate' => $ate, 'regime' => 'caixa']))), 'Sem recebimento, nada muda no regime de caixa');

        Titulos::baixar($id, ['data_pagamento' => self::hoje(), 'conta_financeira_id' => self::banco()]);
        $rel = Dre::relatorio(['de' => $de, 'ate' => $ate, 'regime' => 'caixa']);
        self::assertSame(250_000, self::delta($antes, self::linhas($rel))['receita_bruta'] ?? null);
        $c = Dre::lancamentos(['de' => $de, 'ate' => $ate, 'regime' => 'caixa'], $conta);
        self::assertSame(self::conta($rel, $conta)['valor'], $c['total'], 'drill-down em caixa fecha com a conta');
    }

    public function testRealizadoPorCentroSomaConversaoEIgnoraMateriais(): void
    {
        $cc = self::cc('3.3');
        $de = '2031-07-01';
        $ate = '2031-07-31';
        $antes = Dre::realizadoPorCentro($cc, $de, $ate);
        $antesTotal = Dre::realizadoPorCentro($cc, $de, $ate, false);
        self::despesa(self::pc('5.2.1'), $cc, 150_000, '2031-07-05');                  // aluguel: entra
        self::despesa(PlanoContas::papel('materia_prima'), $cc, 90_000, '2031-07-06'); // material direto: fora da conversão
        $estorno = self::despesa(self::pc('5.2.1'), $cc, 40_000, '2031-07-07');
        Titulos::estornar($estorno, 'Lançado em duplicidade no teste');
        self::assertSame(150_000, Dre::realizadoPorCentro($cc, $de, $ate) - $antes);
        self::assertSame(240_000, Dre::realizadoPorCentro($cc, $de, $ate, false) - $antesTotal);
        // Centro sintético soma os filhos.
        self::assertGreaterThanOrEqual(150_000, Dre::realizadoPorCentro(self::cc('3'), $de, $ate));
    }

    public function testGestorDeAreaSoVeSeusCentros(): void
    {
        $de = '2031-09-01';
        $ate = '2031-09-30';
        $meu = self::cc('3.5');
        self::despesa(self::pc('5.4.2'), $meu, 70_000, '2031-09-10');
        self::despesa(self::pc('5.4.2'), self::cc('1'), 900_000, '2031-09-10');
        $gestor = DB::insert('usuarios', ['nome' => 'Gestor teste DRE', 'email' => uniqid('gestor') . '@exemplo.invalid', 'senha_hash' => 'x', 'perfil' => 'GESTOR_AREA', 'todas_empresas' => 1]);
        DB::exec('UPDATE centros_custo SET gestor_id = ? WHERE id = ?', [$gestor, $meu]);
        try {
            Auth::actingAs($gestor);
            self::assertSame([$meu], Auth::centrosPermitidos());
            $rel = Dre::relatorio(['de' => $de, 'ate' => $ate]);
            $lin = self::linhas($rel);
            self::assertSame(-70_000, $lin['despesas_fixas']);
            $dl = Dre::lancamentos(['de' => $de, 'ate' => $ate], self::pc('5.4.2'));
            self::assertSame(-70_000, $dl['total']);
            self::assertSame([$meu], array_values(array_unique(array_map('intval', array_column(Dre::porCentro($de, $ate), 'id')))));
        } finally {
            Auth::actingAs(self::$admin);
            DB::exec('UPDATE centros_custo SET gestor_id = NULL WHERE id = ?', [$meu]);
        }
    }
}
