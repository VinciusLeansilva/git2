<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Producao;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Producao\Apontamentos;
use Erp\Domain\Producao\Custos;

final class ApontamentosTest extends ProducaoTestCase
{
    private static function dia(int $diasAtras = 3): string
    {
        return date('Y-m-d', strtotime("-$diasAtras days"));
    }

    public function testDuasHorasAR180CustamR360(): void
    {
        [$ordem, $etapa, $rec] = self::ordem('180.00');
        $col = self::colaborador();
        $d = self::dia();
        $id = Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => $col, 'inicio' => "$d 08:00", 'fim' => "$d 10:00"]);
        $a = DB::one('SELECT * FROM producao_apontamentos WHERE id = ?', [$id]);
        self::assertSame(120, (int) $a['minutos']);
        self::assertSame('360.00', $a['custo']);
        self::assertSame(36_000, Custos::realizado($ordem)['horas']);
        self::assertSame('EM_PRODUCAO', DB::val('SELECT status FROM producao_ordens WHERE id = ?', [$ordem]), 'liberada automaticamente no primeiro apontamento');
        self::assertSame('EM_ANDAMENTO', DB::val('SELECT status FROM producao_ordens_etapas WHERE id = ?', [$etapa]));
    }

    public function testCustoEmCentavosExatos(): void
    {
        [$ordem, $etapa, $rec] = self::ordem('100.00');
        $d = self::dia();
        $id = Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => self::colaborador(), 'inicio' => "$d 08:00", 'fim' => "$d 08:07"]);
        self::assertSame('11.67', DB::val('SELECT custo FROM producao_apontamentos WHERE id = ?', [$id]), '7 min × 100,00 ÷ 60');
    }

    public function testSobreposicaoNoMesmoRecursoOuColaboradorERecusada(): void
    {
        [$ordem, $etapa, $rec] = self::ordem();
        $col = self::colaborador();
        $d = self::dia();
        Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => $col, 'inicio' => "$d 08:00", 'fim' => "$d 10:00"]);
        try {
            Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => self::colaborador(), 'inicio' => "$d 09:00", 'fim' => "$d 11:00"]);
            self::fail('mesmo recurso');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('recurso_id', $e->errors);
        }
        [$o2, $e2, $r2] = self::ordem();
        try {
            Apontamentos::lancar(['ordem_id' => $o2, 'etapa_id' => $e2, 'recurso_id' => $r2, 'colaborador_id' => $col, 'inicio' => "$d 09:30", 'fim' => "$d 10:30"]);
            self::fail('mesmo colaborador');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('colaborador_id', $e->errors);
        }
        // Encostar (10:00 a 11:00) é permitido.
        Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => $col, 'inicio' => "$d 10:00", 'fim' => "$d 11:00"]);
        self::assertSame(180, Custos::realizado($ordem)['minutos']);
    }

    public function testRegrasDeTempoEPeriodo(): void
    {
        [$ordem, $etapa, $rec] = self::ordem();
        $col = self::colaborador();
        $d = self::dia();
        foreach ([["$d 10:00", "$d 09:00"], ["$d 00:00", "$d 17:00"], [date('Y-m-d', strtotime('+2 days')) . ' 08:00', date('Y-m-d', strtotime('+2 days')) . ' 09:00']] as [$i, $f]) {
            try {
                Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => $col, 'inicio' => $i, 'fim' => $f]);
                self::fail("deveria recusar $i $f");
            } catch (ValidationException $e) {
                self::assertArrayHasKey('fim', $e->errors);
            }
        }
    }

    public function testCronometroIniciaEPara(): void
    {
        [$ordem, $etapa, $rec] = self::ordem('60.00');
        $col = self::colaborador();
        $id = Apontamentos::iniciar($ordem, $etapa, $rec, $col);
        self::assertCount(1, Apontamentos::emAndamento($ordem));
        try {
            Apontamentos::iniciar($ordem, $etapa, $rec, self::colaborador());
            self::fail('recurso ocupado');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('recurso_id', $e->errors);
        }
        DB::update('producao_apontamentos', ['inicio' => date('Y-m-d H:i:s', strtotime('-90 minutes'))], 'id = ?', [$id]);
        $r = Apontamentos::parar($id);
        self::assertSame(90, $r['minutos']);
        self::assertSame(9_000, $r['custo']);
        self::assertCount(0, Apontamentos::emAndamento($ordem));
    }

    public function testEstornoExigeMotivoEZeraOCusto(): void
    {
        [$ordem, $etapa, $rec] = self::ordem();
        $d = self::dia();
        $id = Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => self::colaborador(), 'inicio' => "$d 08:00", 'fim' => "$d 09:00"]);
        try {
            Apontamentos::estornar($id, 'curto');
            self::fail();
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motivo', $e->errors);
        }
        Apontamentos::estornar($id, 'Lançado na máquina errada');
        self::assertSame(0, Custos::realizado($ordem)['total']);
        self::assertSame('PENDENTE', DB::val('SELECT status FROM producao_ordens_etapas WHERE id = ?', [$etapa]));
    }

    public function testMaquinaEmManutencaoEOrdemPausadaRecusam(): void
    {
        [$ordem, $etapa, $rec] = self::ordem();
        $bem = DB::insert('bens', ['empresa_id' => self::$empresa, 'codigo' => 'B' . uniqid(), 'nome' => 'Torno', 'categoria' => 'EQUIPAMENTO', 'status' => 'EM_MANUTENCAO']);
        DB::update('producao_recursos', ['bem_id' => $bem], 'id = ?', [$rec]);
        $d = self::dia();
        try {
            Apontamentos::lancar(['ordem_id' => $ordem, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => self::colaborador(), 'inicio' => "$d 08:00", 'fim' => "$d 09:00"]);
            self::fail();
        } catch (ValidationException $e) {
            self::assertStringContainsString('manutenção', $e->errors['recurso_id']);
        }
    }
}
