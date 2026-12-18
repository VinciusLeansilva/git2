<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Producao;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Recursos;
use Erp\Domain\Titulos;
use Erp\Domain\PlanoContas;

final class RecursosTest extends ProducaoTestCase
{
    public function testSalvaRecursoEValidaCodigoDuplicadoECentro(): void
    {
        $id = self::recurso('150.00');
        $r = DB::one('SELECT * FROM producao_recursos WHERE id = ?', [$id]);
        self::assertSame('150.00', $r['custo_hora']);
        self::assertSame('12345', $r['dias_trabalho']);

        try {
            Recursos::salvar(null, ['codigo' => $r['codigo'], 'nome' => 'Outro', 'tipo' => 'MAQUINA', 'capacidade_min_dia' => 480, 'dias_trabalho' => ['1']]);
            self::fail('deveria recusar');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('codigo', $e->errors);
            self::assertArrayHasKey('centro_custo_id', $e->errors);
        }
    }

    public function testCustoHoraSugeridoUsaCustosDosUltimos3MesesCompletosEIgnoraMateriaPrima(): void
    {
        $cc = self::centroProdutivo();
        $rec = self::recurso('100.00', $cc, 'MAQUINA', 480);
        $outro = self::recurso('100.00', $cc, 'MAQUINA', 240);
        $mes = date('Y-m-15', strtotime('first day of last month'));
        $conta = (int) DB::val("SELECT id FROM plano_contas WHERE tipo = 'DESPESA_FIXA' AND analitica = 1 AND papel IS NULL ORDER BY codigo LIMIT 1");
        Titulos::criar(['tipo' => 'PAGAR', 'descricao' => 'Energia da usinagem', 'plano_conta_id' => $conta, 'valor_total' => 1_000_000, 'data_competencia' => $mes,
            'data_vencimento' => $mes, 'rateio' => [['centro_custo_id' => $cc, 'percentual' => '100']]], false);
        // Matéria-prima na mesma competência não pode entrar no custo-hora.
        Titulos::criar(['tipo' => 'PROVISAO', 'natureza' => 'D', 'descricao' => 'Aço', 'plano_conta_id' => PlanoContas::papel('materia_prima'), 'valor_total' => 500_000,
            'data_competencia' => $mes, 'rateio' => [['centro_custo_id' => $cc, 'percentual' => '100']]], false);

        $s = Recursos::sugestaoCustoHora($rec);
        self::assertSame(1_000_000, $s['custos']);
        $de = $s['de'];
        $ate = $s['ate'];
        $dias = count(Calendario::diasUteis($de, $ate));
        self::assertSame($dias * (480 + 240), $s['minutos']);
        self::assertSame((int) round(1_000_000 * 60 / ($dias * 720)), $s['custo_hora']);

        $v = Recursos::adotarSugestao($rec);
        $r = DB::one('SELECT custo_hora, custo_hora_origem FROM producao_recursos WHERE id = ?', [$rec]);
        self::assertSame('CALCULADO', $r['custo_hora_origem']);
        self::assertSame(\Erp\Support\Dec::money($v), $r['custo_hora']);
        self::assertNotNull($outro);
    }

    public function testSemCustosNaoHaSugestao(): void
    {
        $rec = self::recurso('80.00', self::centroProdutivo());
        $s = Recursos::sugestaoCustoHora($rec);
        self::assertNull($s['custo_hora']);
        self::assertNotEmpty($s['motivo']);
    }

    public function testMaquinaEmManutencaoFicaIndisponivel(): void
    {
        $bem = DB::insert('bens', ['empresa_id' => self::$empresa, 'codigo' => 'BEM-' . uniqid(), 'nome' => 'Fresadora', 'categoria' => 'EQUIPAMENTO', 'status' => 'EM_MANUTENCAO']);
        $id = Recursos::salvar(null, ['codigo' => 'MQ' . substr(uniqid(), -6), 'nome' => 'Fresadora de teste', 'tipo' => 'MAQUINA', 'centro_custo_id' => self::cc('3.2'),
            'bem_id' => $bem, 'capacidade_min_dia' => 480, 'dias_trabalho' => ['1', '2']]);
        $r = DB::one('SELECT * FROM producao_recursos WHERE id = ?', [$id]);
        self::assertSame('máquina em manutenção', Recursos::indisponivel($r));
        DB::update('bens', ['status' => 'DISPONIVEL'], 'id = ?', [$bem]);
        self::assertNull(Recursos::indisponivel($r));
    }
}
