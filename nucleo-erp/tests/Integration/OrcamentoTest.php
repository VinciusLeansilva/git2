<?php

declare(strict_types=1);

namespace Erp\Tests\Integration;

use Erp\Core\DB;
use Erp\Domain\Orcamento;
use Erp\Domain\OrcamentoExcedido;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;

final class OrcamentoTest extends ErpTestCase
{
    private static int $versao = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$versao === 0) {
            $ano = (int) date('Y');
            self::$versao = DB::insert('orcamentos_versoes', ['empresa_id' => Empresa::raiz(self::$empresa), 'ano' => $ano, 'nome' => 'Orçamento de teste', 'status' => 'RASCUNHO', 'criado_por' => self::$admin]);
            $valores = [];
            for ($m = 1; $m <= 12; $m++) {
                $valores[self::pc('5.4.2')][self::cc('2.2')][$m] = 50_000; // viagens: R$ 500,00 por mês
            }
            Orcamento::salvarValores(self::$versao, $valores);
            Orcamento::aprovarVersao(self::$versao);
        }
    }

    protected function tearDown(): void
    {
        self::setting('orcamento_politica', 'ALERTA');
    }

    private function viagem(int $valor): int
    {
        return Titulos::criar([
            'tipo' => 'PAGAR', 'descricao' => 'Viagem comercial', 'plano_conta_id' => self::pc('5.4.2'), 'valor_total' => $valor,
            'data_competencia' => self::hoje(), 'data_vencimento' => self::hoje(), 'rateio' => [['centro_custo_id' => self::cc('2.2'), 'percentual' => 1_000_000]],
        ]);
    }

    public function testDentroDoOrcamentoNaoGeraAlerta(): void
    {
        self::setting('orcamento_politica', 'BLOQUEIO');
        $this->viagem(10_000);
        self::assertSame([], Titulos::$alertas);
    }

    public function testBloqueioQuandoExcedeEAlertaQuandoPermitido(): void
    {
        self::setting('orcamento_politica', 'BLOQUEIO');
        try {
            $this->viagem(60_000);
            self::fail('Despesa acima do orçamento foi aceita com política de bloqueio');
        } catch (OrcamentoExcedido $e) {
            self::assertSame('EXCEDIDO', $e->alertas[0]['tipo']);
        }
        self::setting('orcamento_politica', 'ALERTA');
        $this->viagem(60_000);
        self::assertSame('EXCEDIDO', Titulos::$alertas[0]['tipo'] ?? null);
    }

    public function testSolicitacaoDeAprovacaoCriaOTituloQuandoAprovada(): void
    {
        self::setting('orcamento_politica', 'BLOQUEIO');
        $payload = ['tipo' => 'PAGAR', 'descricao' => 'Viagem para feira', 'plano_conta_id' => self::pc('5.4.2'), 'valor_total' => 90_000,
            'data_competencia' => self::hoje(), 'data_vencimento' => self::hoje(), 'rateio' => [['centro_custo_id' => self::cc('2.2'), 'percentual' => 1_000_000]]];
        try {
            Titulos::criar($payload);
            self::fail('Deveria bloquear');
        } catch (OrcamentoExcedido $e) {
            $sol = Orcamento::solicitar($payload, 'Feira do setor com potencial de grandes pedidos', $e->alertas);
        }
        $lanc = Orcamento::aprovar($sol, 'Aprovado pela diretoria');
        self::assertSame('Viagem para feira', self::lancamento($lanc)['descricao']);
        self::assertSame('APROVADA', DB::val('SELECT status FROM solicitacoes_despesa WHERE id = ?', [$sol]));
    }
}
