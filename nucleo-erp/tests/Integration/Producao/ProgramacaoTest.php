<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Producao;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Demonstracao;
use Erp\Domain\Producao\Indicadores;
use Erp\Domain\Producao\Ordens;
use Erp\Domain\Producao\Programacao;
use Erp\Platform\Audit;

final class ProgramacaoTest extends ProducaoTestCase
{
    public function testLiberarProgramaEtapasEmSequenciaRespeitandoCapacidade(): void
    {
        $rec = self::recurso('100.00', null, 'MAQUINA', 480);
        $id = Ordens::salvar(null, ['descricao' => 'OP sequência', 'etapas' => [
            ['operacao' => 'Etapa A', 'recurso_id' => $rec, 'horas' => '16'], ['operacao' => 'Etapa B', 'recurso_id' => $rec, 'horas' => '8'],
        ]]);
        Ordens::liberar($id);
        $e = DB::all('SELECT * FROM producao_ordens_etapas WHERE ordem_id = ? ORDER BY sequencia', [$id]);
        self::assertSame(2, count(Calendario::diasUteis($e[0]['inicio_prog'], $e[0]['fim_prog'])), '16 h em turnos de 8 h = 2 dias');
        self::assertGreaterThan($e[0]['fim_prog'], $e[1]['inicio_prog']);
        self::assertTrue(Calendario::trabalha($e[0]['inicio_prog'], '12345'));
    }

    public function testCargaDestacaSobrecargaDaSemana(): void
    {
        $rec = self::recurso('100.00', null, 'MAQUINA', 480);
        $seg = Calendario::segunda(date('Y-m-d', strtotime('+14 days')));
        $id = Ordens::salvar(null, ['descricao' => 'OP carga', 'etapas' => [['operacao' => 'Usinagem', 'recurso_id' => $rec, 'horas' => '50', 'inicio_prog' => $seg, 'fim_prog' => Calendario::somar($seg, 4)]]]);
        Ordens::liberar($id);
        $c = Programacao::carga($seg)[$rec];
        self::assertSame(3000, $c['programado']);
        self::assertSame(2400, $c['capacidade']);
        self::assertTrue($c['sobrecarga']);
        self::assertSame(125, $c['pct']);
        self::assertSame(array_sum($c['dias']), $c['programado'], 'a distribuição diária soma exatamente o total');
    }

    public function testMoverPersisteAuditaERecusaPassadoEMaquinaIndisponivel(): void
    {
        [$ordem, $etapa, $rec] = self::ordem();
        $alvo = date('Y-m-d', strtotime('+10 days'));
        $r = Programacao::mover($etapa, $alvo);
        self::assertSame(Calendario::proximoUtil($alvo), $r['inicio']);
        self::assertSame($r['inicio'], DB::val('SELECT inicio_prog FROM producao_ordens_etapas WHERE id = ?', [$etapa]));
        self::assertGreaterThan(0, (int) DB::val("SELECT COUNT(*) FROM audit_logs WHERE tabela = 'producao_ordens' AND registro_id = ? AND acao = 'REPROGRAMAR'", [$ordem]));

        try {
            Programacao::mover($etapa, date('Y-m-d', strtotime('-3 days')));
            self::fail('passado');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('inicio', $e->errors);
        }
        $bem = DB::insert('bens', ['empresa_id' => self::$empresa, 'codigo' => 'B' . uniqid(), 'nome' => 'Fresa', 'categoria' => 'EQUIPAMENTO', 'status' => 'EM_MANUTENCAO']);
        $manut = self::recurso();
        DB::update('producao_recursos', ['bem_id' => $bem], 'id = ?', [$manut]);
        try {
            Programacao::mover($etapa, $alvo, $manut);
            self::fail('manutenção');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('recurso_id', $e->errors);
        }
        $outro = self::recurso();
        Programacao::mover($etapa, $alvo, $outro);
        self::assertSame($outro, (int) DB::val('SELECT recurso_id FROM producao_ordens_etapas WHERE id = ?', [$etapa]));
    }

    public function testRiscoEAtrasadas(): void
    {
        $rec = self::recurso('100.00', null, 'MAQUINA', 480);
        $ini = date('Y-m-d', strtotime('+3 days'));
        $risco = Ordens::salvar(null, ['descricao' => 'OP risco', 'prazo_entrega' => date('Y-m-d', strtotime('+4 days')), 'etapas' => [
            ['operacao' => 'Etapa X', 'recurso_id' => $rec, 'horas' => '8', 'inicio_prog' => $ini, 'fim_prog' => Calendario::somar($ini, 10)]]]);
        Ordens::liberar($risco);
        $atrasada = Ordens::salvar(null, ['descricao' => 'OP atrasada', 'prazo_entrega' => date('Y-m-d', strtotime('-2 days')), 'etapas' => [['operacao' => 'Etapa Y', 'recurso_id' => $rec, 'horas' => '1']]]);
        Ordens::liberar($atrasada);
        $r = Programacao::risco();
        self::assertContains($risco, array_map('intval', array_column($r['risco'], 'id')));
        self::assertContains($atrasada, array_map('intval', array_column($r['atrasadas'], 'id')));
        self::assertNotContains($atrasada, array_map('intval', array_column($r['risco'], 'id')));
        $ind = Indicadores::resumo();
        self::assertGreaterThanOrEqual(1, $ind['atrasadas']);
        self::assertGreaterThanOrEqual(1, $ind['em_risco']);
        self::assertSame(['em_producao', 'atrasadas', 'em_risco', 'carga_semana_pct', 'horas_hoje_min'], array_keys($ind));
    }

    public function testDemonstracaoGeraERemoveSemRestos(): void
    {
        $r = Demonstracao::gerar();
        self::assertArrayHasKey('ordens', $r);
        $n = Demonstracao::remover();
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM producao_ordens WHERE demo = 1'));
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM producao_recursos WHERE demo = 1'));
        self::assertArrayHasKey('recursos', $n);
        self::assertNotNull(Audit::class);
    }
}
