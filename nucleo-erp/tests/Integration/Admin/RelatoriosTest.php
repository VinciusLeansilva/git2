<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Admin;

use Erp\Core\DB;
use Erp\Domain\Relatorios\Comercial;
use Erp\Domain\Relatorios\Gestao;
use Erp\Domain\Titulos;
use Erp\Tests\Integration\ErpTestCase;

/**
 * Relatórios gerenciais da TechMold's. Os dados de vendas usam um período antigo e exclusivo
 * (março/2003) para não colidir com os outros testes; carteira e aging medem diferenças.
 */
final class RelatoriosTest extends ErpTestCase
{
    private const DE = '2003-03-01';
    private const ATE = '2003-03-31';
    private static int $numero = 900_000;

    /** @param list<array{0:int,1:string}> $itens [produto, total] */
    private static function venda(string $tipo, string $status, string $data, array $itens, array $extra = []): int
    {
        $total = array_sum(array_map(static fn (array $i): float => (float) $i[1], $itens));
        $id = DB::insert('vendas', $extra + [
            'empresa_id' => self::$empresa, 'numero' => ++self::$numero + random_int(0, 99) * 1000, 'tipo' => $tipo, 'status' => $status,
            'deposito_id' => self::deposito(), 'data_emissao' => $data, 'subtotal' => number_format($total, 2, '.', ''), 'total' => number_format($total, 2, '.', ''),
            'data_faturamento' => in_array($status, ['FATURADO', 'ENTREGUE'], true) ? $data : null, 'criado_por' => self::$admin,
        ]);
        foreach ($itens as $k => [$prod, $valor]) {
            DB::insert('vendas_itens', ['venda_id' => $id, 'ordem' => $k, 'produto_id' => $prod, 'descricao' => 'Item', 'unidade' => 'UN',
                'quantidade' => '1.000', 'preco_unitario' => $valor, 'total' => $valor]);
        }
        return $id;
    }

    private static function limpar(): void
    {
        DB::run('DELETE FROM vendas WHERE empresa_id = ? AND data_emissao BETWEEN ? AND ?', [self::$empresa, self::DE, self::ATE]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::limpar();
    }

    public function testCurvaAbcSomaCemPorCentoEClassificaPeloAcumulado(): void
    {
        $cli = self::parceiro();
        // 70% + 15% + 10% + 5% => A (0 antes), A (70 antes), B (85 antes), C (95 antes)
        $p = [self::produto(), self::produto(), self::produto(), self::produto()];
        self::venda('PEDIDO', 'FATURADO', '2003-03-05', [[$p[0], '7000.00'], [$p[1], '1500.00']], ['cliente_id' => $cli]);
        self::venda('PEDIDO', 'ENTREGUE', '2003-03-10', [[$p[2], '1000.00'], [$p[3], '500.00']], ['cliente_id' => $cli]);
        self::venda('PEDIDO', 'CANCELADO', '2003-03-11', [[$p[3], '99999.00']], ['cliente_id' => $cli]);

        $abc = Comercial::abc(self::DE, self::ATE);
        self::assertSame([$p[0], $p[1], $p[2], $p[3]], array_column($abc, 'id'));
        self::assertSame(['A', 'A', 'B', 'C'], array_column($abc, 'classe'));
        self::assertSame(1_000_000, array_sum(array_column($abc, 'participacao')));
        self::assertSame(1_000_000, end($abc)['acumulado']);
        self::assertSame(1_000, $abc[0]['quantidade']); // quantidade em milésimos

        // participação de valores que não dividem exatamente ainda fecha 100%
        $partes = Comercial::participacao([['total' => 1, 'participacao' => 0], ['total' => 1, 'participacao' => 0], ['total' => 1, 'participacao' => 0]]);
        self::assertSame(1_000_000, array_sum(array_column($partes, 'participacao')));
    }

    public function testFaturamentoPorClienteTipoEPeriodo(): void
    {
        $a = self::parceiro();
        $b = self::parceiro();
        $cat = DB::insert('categorias_produto', ['nome' => 'Moldes de teste ' . random_int(1000, 9999)]);
        $molde = self::produto();
        DB::run('UPDATE produtos SET categoria_id = ? WHERE id = ?', [$cat, $molde]);
        $servico = self::produto('80.00', '0', false, 'SERVICO');
        self::venda('PEDIDO', 'FATURADO', '2003-03-02', [[$molde, '30000.00']], ['cliente_id' => $a]);
        self::venda('PEDIDO', 'FATURADO', '2003-03-20', [[$servico, '2000.00']], ['cliente_id' => $a]);
        self::venda('PEDIDO', 'FATURADO', '2003-03-21', [[$servico, '8000.00']], ['cliente_id' => $b]);
        self::venda('PEDIDO', 'APROVADO', '2003-03-22', [[$molde, '50000.00']], ['cliente_id' => $b]);

        $cli = Comercial::porCliente(self::DE, self::ATE);
        self::assertSame([$a, $b], array_column($cli, 'id'));
        self::assertSame([3_200_000, 800_000], array_column($cli, 'total'));
        self::assertSame(2, $cli[0]['qtd']);
        self::assertSame(1_600_000, $cli[0]['ticket']);
        self::assertSame('2003-03-20', $cli[0]['ultima']);
        self::assertSame([800_000, 200_000], array_column($cli, 'participacao'));

        $tipos = Comercial::porTipo(self::DE, self::ATE);
        $porNome = array_column($tipos, 'total', 'nome');
        self::assertSame(3_000_000, $porNome[DB::val('SELECT nome FROM categorias_produto WHERE id = ?', [$cat])]);
        self::assertSame(1_000_000, $porNome['Serviços']);

        $meses = Comercial::porPeriodo(self::DE, self::ATE, 'mes');
        self::assertCount(1, $meses);
        self::assertSame(4_000_000, $meses[0]['total']);
        self::assertSame(3, $meses[0]['qtd']);
        self::assertCount(3, Comercial::porPeriodo(self::DE, self::ATE, 'dia'));
    }

    public function testPropostasTecnicasConversaoEMotivosDePerda(): void
    {
        $p = self::produto();
        self::venda('ORCAMENTO', 'APROVADO', '2003-03-03', [[$p, '1000.00']]);
        self::venda('ORCAMENTO', 'FATURADO', '2003-03-04', [[$p, '3000.00']]);
        self::venda('ORCAMENTO', 'PERDIDO', '2003-03-05', [[$p, '2000.00']], ['motivo_perda' => 'Preço acima do concorrente']);
        self::venda('ORCAMENTO', 'ORCAMENTO', '2003-03-06', [[$p, '500.00']]);
        self::venda('PEDIDO', 'FATURADO', '2003-03-06', [[$p, '777.00']]);

        $r = Comercial::propostas(self::DE, self::ATE);
        self::assertSame(4, $r['emitidas']);
        self::assertSame(2, $r['ganhas']);
        self::assertSame(400_000, $r['valor_ganho']);
        self::assertSame(1, $r['perdidas']);
        self::assertSame(1, $r['abertas']);
        self::assertSame(666_667, $r['conversao']); // 2 de 3 decididas
        self::assertSame('Preço acima do concorrente', $r['motivos'][0]['motivo']);
        self::assertSame(200_000, $r['motivos'][0]['valor']);
    }

    public function testCarteiraSeparaPorPrazoDeEntrega(): void
    {
        $antes = Comercial::carteira()['faixas'];
        $p = self::produto();
        $hoje = date('Y-m-d');
        $ids = [
            self::venda('PEDIDO', 'APROVADO', '2003-03-01', [[$p, '100.00']], ['previsao_entrega' => date('Y-m-d', strtotime('-3 days'))]),
            self::venda('PEDIDO', 'APROVADO', '2003-03-01', [[$p, '200.00']], ['previsao_entrega' => $hoje]),
            self::venda('PEDIDO', 'APROVADO', '2003-03-01', [[$p, '300.00']], ['previsao_entrega' => date('Y-m-d', strtotime('+20 days'))]),
            self::venda('PEDIDO', 'APROVADO', '2003-03-01', [[$p, '400.00']]),
            self::venda('PEDIDO', 'FATURADO', '2003-03-01', [[$p, '999.00']], ['previsao_entrega' => $hoje]),
        ];
        $c = Comercial::carteira();
        $delta = static fn (string $f): int => $c['faixas'][$f]['total'] - $antes[$f]['total'];
        self::assertSame(10_000, $delta('atrasado'));
        self::assertSame(20_000, $delta('0-7'));
        self::assertSame(30_000, $delta('8-30'));
        self::assertSame(40_000, $delta('sem_prazo'));
        self::assertSame(0, $delta('31+'));
        $presentes = array_intersect($ids, array_map('intval', array_column($c['pedidos'], 'id')));
        self::assertCount(4, $presentes);
        self::assertNotContains($ids[4], array_map('intval', array_column($c['pedidos'], 'id')));
    }

    public function testAgingSomaOsSaldosEmAbertoPorFaixa(): void
    {
        $forn = self::parceiro(false, true);
        $criar = fn (int $valor, string $venc): int => Titulos::criar([
            'tipo' => 'PAGAR', 'descricao' => 'Aço para molde', 'plano_conta_id' => self::pc('5.3.4'), 'valor_total' => $valor,
            'parceiro_id' => $forn, 'data_competencia' => self::hoje(), 'data_vencimento' => $venc,
        ], false);
        $criar(10_000, date('Y-m-d', strtotime('+5 days')));
        $criar(20_000, date('Y-m-d', strtotime('-10 days')));
        $parcial = $criar(30_000, date('Y-m-d', strtotime('-45 days')));
        $criar(40_000, date('Y-m-d', strtotime('-120 days')));
        DB::run("UPDATE lancamentos SET valor_liquidado = 50.00, status = 'PARCIAL' WHERE id = ?", [$parcial]);

        $a = Gestao::aging('PAGAR');
        $linha = array_values(array_filter($a['parceiros'], static fn (array $p): bool => $p['id'] === $forn))[0];
        self::assertSame(['a_vencer' => 10_000, '0-30' => 20_000, '31-60' => 25_000, '61-90' => 0, '90+' => 40_000], $linha['faixas']);
        self::assertSame(95_000, $linha['total']);
        self::assertSame(4, $linha['qtd']);

        $esperado = (int) round(100 * (float) DB::val("SELECT COALESCE(SUM(valor_total - valor_liquidado), 0) FROM lancamentos
            WHERE empresa_id = ? AND tipo = 'PAGAR' AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0", [self::$empresa]));
        self::assertSame($esperado, $a['total']);
        self::assertSame($a['total'], array_sum(array_column($a['parceiros'], 'total')));
    }

    public function testNfeEProducaoSemDadosNaoQuebram(): void
    {
        $n = Gestao::nfe(self::DE, self::ATE);
        self::assertSame(0, $n['qtd']);
        self::assertSame([], $n['cfops']);
        if (Gestao::temProducao()) {
            self::assertSame([], Gestao::horasPorRecurso(self::DE, self::ATE));
            self::assertSame([], Gestao::custoOrdens(self::DE, self::ATE));
        }
        self::assertSame([], Comercial::abc(self::DE, self::ATE));
        self::assertSame(0, Comercial::propostas(self::DE, self::ATE)['conversao']);
    }
}
