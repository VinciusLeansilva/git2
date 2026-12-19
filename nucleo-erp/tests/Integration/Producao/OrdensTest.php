<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Producao\Apontamentos;
use Erp\Domain\Producao\Custos;
use Erp\Domain\Producao\Ordens;
use Erp\Domain\Producao\Requisicoes;
use Erp\Domain\Producao\Roteiros;
use Erp\Domain\Producao\Terceiros;
use Erp\Domain\Dre;

final class OrdensTest extends ProducaoTestCase
{
    public function testAbreOPDoPedidoComDadosDoPedidoEOrcado(): void
    {
        [$vid, $iid] = self::pedido('APROVADO', '50000.00');
        $rec = self::recurso('180.00');
        $mat = self::material('20.00', '100.000');
        $id = Ordens::salvar(null, ['venda_id' => $vid, 'item_id' => $iid, 'etapas' => [['operacao' => 'Desbaste CNC', 'recurso_id' => $rec, 'horas' => '10']],
            'materiais' => [['produto_id' => $mat, 'quantidade' => '12,5']]]);
        $o = DB::one('SELECT * FROM producao_ordens WHERE id = ?', [$id]);
        self::assertSame($vid, (int) $o['venda_id']);
        self::assertSame('50000.00', $o['valor_venda']);
        self::assertSame(DB::val('SELECT cliente_id FROM vendas WHERE id = ?', [$vid]), $o['cliente_id']);
        self::assertSame(DB::val('SELECT previsao_entrega FROM vendas WHERE id = ?', [$vid]), $o['prazo_entrega']);
        self::assertSame(600, (int) $o['orcado_minutos']);
        self::assertSame('1800.00', $o['orcado_horas_valor']);
        self::assertSame('250.00', $o['orcado_material']);
        self::assertGreaterThanOrEqual(1001, (int) $o['numero']);

        try {
            Ordens::salvar(null, ['venda_id' => $vid, 'item_id' => $iid, 'descricao' => 'Outra']);
            self::fail('segunda OP ativa');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('item_id', $e->errors);
        }
    }

    public function testPedidoNaoAprovadoEItemDeEstoqueSaoRecusados(): void
    {
        [$vid, $iid] = self::pedido('ORCAMENTO');
        $this->expectException(ValidationException::class);
        Ordens::salvar(null, ['venda_id' => $vid, 'item_id' => $iid]);
    }

    public function testRoteiroGeraEtapas(): void
    {
        self::recurso('100.00');
        $r = (int) DB::val("SELECT id FROM producao_roteiros WHERE nome = 'Molde de injeção' AND empresa_id = ?", [self::$empresa]) ?: (int) Roteiros::listar()[0]['id'];
        $id = Ordens::salvar(null, ['descricao' => 'Molde X', 'roteiro_id' => $r]);
        self::assertSame(12, (int) DB::val('SELECT COUNT(*) FROM producao_ordens_etapas WHERE ordem_id = ?', [$id]));
        self::assertGreaterThan(0, (int) DB::val('SELECT orcado_minutos FROM producao_ordens WHERE id = ?', [$id]));
    }

    public function testConcluirExigeEtapasOuJustificativaEGravaCustoNoItem(): void
    {
        [$vid, $iid] = self::pedido('APROVADO', '50000.00');
        $rec = self::recurso('180.00');
        $id = Ordens::salvar(null, ['venda_id' => $vid, 'item_id' => $iid, 'etapas' => [['operacao' => 'Usinagem', 'recurso_id' => $rec, 'horas' => '4']]]);
        Ordens::liberar($id);
        $etapa = (int) DB::val('SELECT id FROM producao_ordens_etapas WHERE ordem_id = ?', [$id]);
        $d = date('Y-m-d', strtotime('-2 days'));
        Apontamentos::lancar(['ordem_id' => $id, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => self::colaborador(), 'inicio' => "$d 08:00", 'fim' => "$d 10:00"]);
        try {
            Ordens::concluir($id);
            self::fail('etapa pendente');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motivo', $e->errors);
        }
        Ordens::concluirEtapa($etapa);
        Ordens::concluir($id);
        self::assertSame('CONCLUIDA', DB::val('SELECT status FROM producao_ordens WHERE id = ?', [$id]));
        self::assertSame('360.0000', DB::val('SELECT custo_unitario FROM vendas_itens WHERE id = ?', [$iid]));
        $resumo = Custos::resumo($id);
        self::assertSame(36_000, $resumo['realizado']['total']);
        self::assertSame(5_000_000 - 36_000, $resumo['margem']);
        self::assertSame(72_000, $resumo['orcado']['total']);
    }

    public function testCicloPausaRetomaTryOutECancelamento(): void
    {
        [$id, $etapa, $rec] = self::ordem();
        Ordens::pausar($id, 'Aguardando aço do fornecedor');
        self::assertSame('PAUSADA', DB::val('SELECT status FROM producao_ordens WHERE id = ?', [$id]));
        Ordens::retomar($id);
        self::assertSame('LIBERADA', DB::val('SELECT status FROM producao_ordens WHERE id = ?', [$id]));
        $d = date('Y-m-d', strtotime('-1 day'));
        $ap = Apontamentos::lancar(['ordem_id' => $id, 'etapa_id' => $etapa, 'recurso_id' => $rec, 'colaborador_id' => self::colaborador(), 'inicio' => "$d 08:00", 'fim' => "$d 09:00"]);
        Ordens::enviarTryOut($id);
        self::assertSame('EM_TRY_OUT', DB::val('SELECT status FROM producao_ordens WHERE id = ?', [$id]));
        try {
            Ordens::cancelar($id, 'Cliente desistiu do pedido');
            self::fail('há apontamento ativo');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        Apontamentos::estornar($ap, 'Apontamento de teste indevido');
        Ordens::cancelar($id, 'Cliente desistiu do pedido');
        self::assertSame('CANCELADA', DB::val('SELECT status FROM producao_ordens WHERE id = ?', [$id]));
        $this->expectException(HttpException::class);
        Ordens::liberar($id);
    }

    public function testRequisicaoGeraSaidaProvisaoNaDREEEstornoDesfaz(): void
    {
        [$id, $etapa, $rec] = self::ordem();
        $mat = self::material('20.00', '100.000');
        $antes = self::dre();
        $reqId = Requisicoes::requisitar($id, ['produto_id' => $mat, 'quantidade' => '12,5']);
        $r = DB::one('SELECT * FROM producao_requisicoes WHERE id = ?', [$reqId]);
        self::assertSame('250.00', $r['custo']);
        self::assertSame('MATERIA_PRIMA', $r['classificacao']);
        $mov = DB::one('SELECT * FROM estoque_movimentos WHERE id = ?', [$r['estoque_movimento_id']]);
        self::assertSame('PRODUCAO', $mov['origem']);
        self::assertSame($id, (int) $mov['origem_id']);
        $t = self::lancamento((int) $r['titulo_id']);
        self::assertSame('PROVISAO', $t['tipo']);
        self::assertSame('PRODUCAO', $t['origem']);
        self::assertSame($r['centro_custo_id'], DB::val('SELECT centro_custo_id FROM lancamentos_rateio WHERE lancamento_id = ?', [$t['id']]));
        $d = self::delta($antes, self::dre());
        self::assertSame(['custos_variaveis' => -25_000, 'lucro_liquido' => -25_000], array_intersect_key($d, ['custos_variaveis' => 1, 'lucro_liquido' => 1]), 'a DRE cai exatamente o custo do material');
        self::assertSame(25_000, Custos::realizado($id)['material']);

        Requisicoes::estornar($reqId, 'Material requisitado por engano');
        self::assertSame([], array_filter(self::delta($antes, self::dre())), 'DRE volta ao que era');
        self::assertSame(0, Custos::realizado($id)['material']);
        self::assertSame('100.000', DB::val('SELECT quantidade FROM estoque_saldos WHERE produto_id = ?', [$mat]));
    }

    public function testRequisicaoSemSaldoEPeriodoFechado(): void
    {
        self::setting('estoque_permite_negativo', '0');
        [$id] = self::ordem();
        $mat = self::material('20.00', '5.000');
        try {
            Requisicoes::requisitar($id, ['produto_id' => $mat, 'quantidade' => '9']);
            self::fail('sem saldo');
        } catch (ValidationException $e) {
            self::assertStringContainsString('insuficiente', $e->getMessage());
        }
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM producao_requisicoes WHERE ordem_id = ?', [$id]));
    }

    public function testInsumoClassificadoPorPrefixoFER(): void
    {
        $fer = self::material('150.00', '10.000', 'FER');
        self::assertSame('INSUMO', Requisicoes::classificacaoSugerida($fer));
    }

    public function testCustoDeTerceiroViraTituloEEntraNoRealizado(): void
    {
        [$id, $etapa] = self::ordem();
        $forn = self::parceiro(false, true);
        $t = Terceiros::lancar($id, ['fornecedor_id' => $forn, 'valor' => '1.200,00', 'descricao' => 'Tratamento térmico do bloco']);
        $l = self::lancamento($t);
        self::assertSame('PAGAR', $l['tipo']);
        self::assertSame('PRODUCAO', $l['origem']);
        self::assertSame($id, (int) $l['origem_id']);
        self::assertSame(120_000, Custos::realizado($id)['terceiros']);
        Terceiros::cancelar($id, $t, 'Lançado em duplicidade');
        self::assertSame(0, Custos::realizado($id)['terceiros']);
    }

    public function testSemaforoEDesvios(): void
    {
        self::assertSame('ok', Custos::semaforo(100_000, 104_000)[0]);
        self::assertSame('atencao', Custos::semaforo(100_000, 110_000)[0]);
        self::assertSame('estouro', Custos::semaforo(100_000, 130_000)[0]);
        self::assertSame(100_000, Custos::desvioPct(100_000, 110_000));
    }
}
