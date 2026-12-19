<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Controladoria;

use Erp\Domain\Dfc;
use Erp\Domain\Titulos;
use Erp\Tests\Integration\ErpTestCase;

/** Fluxo de caixa (fatia 2): períodos, realizado que fecha com o saldo bancário e projeção que acusa o primeiro dia negativo. */
final class DfcTest extends ErpTestCase
{
    public function testPeriodosCobremOIntervaloSemBuracos(): void
    {
        $p = Dfc::periodos('2026-02-25', '2026-03-10', 'semana');
        self::assertSame('2026-02-25', $p[0]['inicio']);
        self::assertSame('2026-03-10', $p[count($p) - 1]['fim']);
        for ($i = 1; $i < count($p); $i++) {
            self::assertSame(date('Y-m-d', (int) strtotime($p[$i - 1]['fim'] . ' +1 day')), $p[$i]['inicio']);
        }
        self::assertCount(14, Dfc::periodos('2026-02-25', '2026-03-10', 'dia'));
        self::assertCount(2, Dfc::periodos('2026-02-25', '2026-03-10', 'mes'));
    }

    public function testRealizadoFechaComOSaldoDasContas(): void
    {
        $hoje = self::hoje();
        $id = Titulos::criar([
            'tipo' => 'PAGAR', 'descricao' => 'Manutenção de máquina (teste DFC)', 'plano_conta_id' => self::pc('5.2.1'), 'valor_total' => 12_345,
            'data_competencia' => $hoje, 'data_vencimento' => $hoje, 'rateio' => [['centro_custo_id' => self::cc('4'), 'percentual' => 1_000_000]],
        ], false);
        Titulos::baixar($id, ['data_pagamento' => $hoje, 'conta_financeira_id' => self::banco()]);
        $r = Dfc::realizadoPor($hoje, $hoje, 'dia');
        $saldo = 0;
        foreach (Titulos::contasComSaldo() as $c) {
            $saldo += Titulos::saldoConta((int) $c['id'], $hoje);
        }
        self::assertSame($saldo, $r['saldo_final']);
        self::assertSame($r['saldo_inicial'] + $r['entradas'] - $r['saidas'] + ($r['ajuste'] ?? 0), $r['saldo_final']);
        self::assertGreaterThanOrEqual(12_345, $r['saidas']);
    }

    public function testProjecaoAcusaPrimeiroDiaNegativo(): void
    {
        $venc = date('Y-m-d', (int) strtotime('+5 days'));
        $antes = Dfc::projecao(30, 'dia');
        $grande = $antes['saldo_atual'] + $antes['entradas'] + 100_000_00;
        $id = Titulos::criar([
            'tipo' => 'PAGAR', 'descricao' => 'Compra de centro de usinagem (teste DFC)', 'plano_conta_id' => self::pc('5.2.1'), 'valor_total' => $grande,
            'data_competencia' => $venc, 'data_vencimento' => $venc, 'rateio' => [['centro_custo_id' => self::cc('1'), 'percentual' => 1_000_000]],
        ], false);
        try {
            $p = Dfc::projecao(30, 'dia');
            self::assertSame($antes['saidas'] + $grande, $p['saidas']);
            self::assertNotNull($p['primeiro_negativo']);
            self::assertLessThanOrEqual($venc, $p['primeiro_negativo']['data']);
            self::assertLessThan(0, $p['menor']['saldo']);
            $negs = array_filter($p['periodos'], static fn (array $x): bool => !empty($x['negativo']));
            self::assertNotEmpty($negs);
            self::assertSame($p['saldo_atual'] + $p['entradas'] - $p['saidas'], $p['saldo_final']);
        } finally {
            Titulos::cancelar($id, 'Título de teste removido da projeção');
        }
        self::assertSame($antes['saidas'], Dfc::projecao(30, 'dia')['saidas']);
    }
}
