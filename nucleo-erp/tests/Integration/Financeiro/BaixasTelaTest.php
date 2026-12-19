<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Financeiro;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Kernel;
use Erp\Core\Request;
use Erp\Core\ValidationException;
use Erp\Domain\Orcamento;
use Erp\Domain\OrcamentoExcedido;
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;
use Erp\Http\Financeiro\BaixaForm;
use Erp\Http\Financeiro\Carteira;
use Erp\Http\Financeiro\TituloForm;
use Erp\Platform\Auth;
use Erp\Support\Dec;
use Erp\Tests\Integration\ErpTestCase;

/** Baixa parcial com juros e estorno, baixa em lote, orçamento bloqueado, visibilidade por centro, anexos e 403 sem permissão. */
final class BaixasTelaTest extends ErpTestCase
{
    protected function tearDown(): void
    {
        self::setting('orcamento_politica', 'ALERTA');
        $_SESSION = [];
    }

    /** @param array<string,mixed> $extra */
    private static function titulo(string $tipo = 'PAGAR', array $extra = []): int
    {
        $papel = $tipo === 'PAGAR' ? 'servicos_terceiros_producao' : 'receita_vendas';
        return TituloForm::lancar($tipo, $extra + [
            'descricao' => $tipo === 'PAGAR' ? 'Eletroerosão terceirizada — NF 880' : 'Molde de sopro — pedido 2001 — entrega',
            'plano_conta_id' => (string) PlanoContas::papel($papel), 'valor_total' => '1.000,00',
            'data_competencia' => self::hoje(), 'data_vencimento' => self::hoje(),
            'rateio' => [['centro_custo_id' => (string) self::cc('3.3'), 'percentual' => '100']],
        ])[0];
    }

    private static function usuario(string $perfil, ?int $centro = null, bool $todas = true): int
    {
        return DB::insert('usuarios', ['nome' => 'Teste ' . $perfil, 'email' => uniqid(strtolower($perfil)) . '@exemplo.invalid', 'senha_hash' => 'x',
            'perfil' => $perfil, 'centro_custo_id' => $centro, 'todas_empresas' => $todas ? 1 : 0]);
    }

    public function testBaixaParcialComJurosEEstornoDevolvemTudo(): void
    {
        $id = self::titulo();
        $conta = self::banco();
        $saldoAntes = Titulos::saldoConta($conta);
        $liq = BaixaForm::registrar($id, ['data_pagamento' => self::hoje(), 'conta_financeira_id' => (string) $conta, 'valor' => '400,00', 'juros' => '10,00']);
        $t = self::lancamento($id);
        self::assertSame('PARCIAL', $t['status']);
        self::assertSame(60_000, Dec::cents((string) $t['valor_total']) - Dec::cents((string) $t['valor_liquidado']));
        self::assertSame($saldoAntes - 41_000, Titulos::saldoConta($conta));

        Titulos::estornarBaixa($liq, 'Pagamento lançado na conta errada');
        $t = self::lancamento($id);
        self::assertSame('ABERTO', $t['status']);
        self::assertSame(0, Dec::cents((string) $t['valor_liquidado']));
        self::assertSame($saldoAntes, Titulos::saldoConta($conta));
        $baixas = Carteira::baixas($id);
        self::assertCount(1, $baixas);
        self::assertSame(1, (int) $baixas[0]['estornada']);
        self::assertStringContainsString('conta errada', (string) $baixas[0]['estorno_obs']);
    }

    public function testBaixaRecusaValorAcimaDoSaldoDataFuturaESemContaDeUmaVez(): void
    {
        $id = self::titulo();
        try {
            BaixaForm::registrar($id, ['data_pagamento' => date('Y-m-d', strtotime('+3 days')), 'valor' => '1.000,01']);
            self::fail('Deveria recusar.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('valor', $e->errors);
            self::assertArrayHasKey('data_pagamento', $e->errors);
            self::assertArrayHasKey('conta_financeira_id', $e->errors);
        }
        self::assertSame(0, Dec::cents((string) self::lancamento($id)['valor_liquidado']));
    }

    public function testBaixaEmLoteLiquidaPeloSaldoComOMesmoLote(): void
    {
        $a = self::titulo('RECEBER');
        $b = self::titulo('RECEBER', ['valor_total' => '250,50']);
        $r = BaixaForm::lote('RECEBER', [(string) $a, (string) $b], ['data_pagamento' => self::hoje(), 'conta_financeira_id' => (string) self::banco()]);
        self::assertSame(2, $r['quantidade']);
        self::assertSame(125_050, $r['total']);
        self::assertSame('LIQUIDADO', self::lancamento($a)['status']);
        self::assertSame(1, (int) DB::val('SELECT COUNT(DISTINCT lote) FROM lancamentos_liquidacoes WHERE lancamento_id IN (?, ?)', [$a, $b]));

        $this->expectException(ValidationException::class);
        BaixaForm::lote('RECEBER', [(string) $a], ['data_pagamento' => self::hoje(), 'conta_financeira_id' => (string) self::banco()]);
    }

    public function testLoteNaoMisturaReceberEPagar(): void
    {
        $this->expectException(HttpException::class);
        BaixaForm::lote('RECEBER', [(string) self::titulo('RECEBER'), (string) self::titulo('PAGAR')], ['data_pagamento' => self::hoje(), 'conta_financeira_id' => (string) self::banco()]);
    }

    public function testOrcamentoBloqueadoNaoGravaEPermiteSolicitarAprovacao(): void
    {
        $ano = (int) date('Y') + 1;
        $plano = PlanoContas::papel('servicos_terceiros_producao');
        $versao = DB::insert('orcamentos_versoes', ['empresa_id' => self::$empresa, 'ano' => $ano, 'nome' => 'Orçamento financeiro ' . uniqid(), 'status' => 'RASCUNHO', 'criado_por' => self::$admin]);
        Orcamento::salvarValores($versao, [$plano => [self::cc('3.3') => array_fill(1, 12, 50_000)]]);
        Orcamento::aprovarVersao($versao);
        self::setting('orcamento_politica', 'BLOQUEIO');
        $form = ['descricao' => 'Eletroerosão de urgência — NF 990', 'plano_conta_id' => (string) $plano, 'valor_total' => '2.000,00',
            'data_competencia' => $ano . '-03-10', 'data_vencimento' => $ano . '-03-10', 'rateio' => [['centro_custo_id' => (string) self::cc('3.3'), 'percentual' => '100']]];
        $antes = (int) DB::val('SELECT COUNT(*) FROM lancamentos');
        try {
            TituloForm::lancar('PAGAR', $form);
            self::fail('Deveria bloquear.');
        } catch (OrcamentoExcedido $e) {
            self::assertNotEmpty($e->alertas);
        }
        self::assertSame($antes, (int) DB::val('SELECT COUNT(*) FROM lancamentos'));
        $sol = TituloForm::solicitarAprovacao('PAGAR', $form, 'Fio de eletroerosão para molde atrasado do cliente');
        self::assertSame('PENDENTE', DB::val('SELECT status FROM solicitacoes_despesa WHERE id = ?', [$sol]));
        self::assertSame($antes, (int) DB::val('SELECT COUNT(*) FROM lancamentos'));
    }

    public function testGestorDeAreaSoVeTitulosDosSeusCentros(): void
    {
        $meu = self::titulo();
        $outro = self::titulo('PAGAR', ['rateio' => [['centro_custo_id' => (string) self::cc('3.2'), 'percentual' => '100']]]);
        Auth::actingAs(self::usuario('GESTOR_AREA', self::cc('3.3')));
        self::assertTrue(Titulos::visivel(self::lancamento($meu)));
        self::assertFalse(Titulos::visivel(self::lancamento($outro)));
        $f = ['situacao' => 'todos', 'q' => '', 'parceiro_id' => 0, 'data' => 'vencimento', 'de' => '', 'ate' => '', 'plano_conta_id' => 0,
            'centro_custo_id' => 0, 'forma_pagamento_id' => 0, 'origem' => '', 'financiamentos' => false];
        [$fromWhere, $params] = Carteira::consulta('PAGAR', $f);
        $ids = array_map('intval', DB::col('SELECT l.id ' . $fromWhere, $params));
        self::assertContains($meu, $ids);
        self::assertNotContains($outro, $ids);
    }

    public function testAnexoAceitaPdfRecusaTextoERemoveComMotivo(): void
    {
        $id = self::titulo();
        $pdf = tempnam(sys_get_temp_dir(), 'fin');
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
        $anexo = Titulos::anexar($id, ['name' => 'NF 880.pdf', 'tmp_name' => $pdf, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdf)]);
        $a = DB::one('SELECT * FROM anexos WHERE id = ?', [$anexo]);
        $arquivo = Titulos::caminhoAnexo($a);
        self::assertSame('application/pdf', $a['mime']);
        self::assertNotNull($arquivo);

        $txt = tempnam(sys_get_temp_dir(), 'fin');
        file_put_contents($txt, '<?php echo 1;');
        try {
            Titulos::anexar($id, ['name' => 'boleto.pdf', 'tmp_name' => $txt, 'error' => UPLOAD_ERR_OK, 'size' => 13]);
            self::fail('Deveria recusar.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('anexo', $e->errors);
        }
        self::assertSame($id, Titulos::removerAnexo($anexo, 'Documento anexado no título errado'));
        self::assertNotNull(DB::val('SELECT removido_em FROM anexos WHERE id = ?', [$anexo]));
        @unlink($arquivo);
        @unlink($pdf);
        @unlink($txt);
    }

    public function testPerfilSemBaixarNaoVeBotaoERecebe403NoPost(): void
    {
        $id = self::titulo('RECEBER');
        Auth::actingAs(self::usuario('VISUALIZADOR'));
        $_SESSION = ['_csrf' => str_repeat('a', 64)];
        $ficha = Kernel::handle(new Request('GET', '/financeiro/receber/' . $id, [], [], ['REQUEST_URI' => '/financeiro/receber/' . $id]));
        self::assertSame(200, $ficha->status);
        self::assertStringNotContainsString('data-fin-baixar', $ficha->body);
        $post = Kernel::handle(new Request('POST', '/financeiro/receber/' . $id . '/baixar', [], ['_csrf' => str_repeat('a', 64), 'valor' => '10,00'],
            ['REQUEST_URI' => '/financeiro/receber/' . $id . '/baixar', 'HTTP_ACCEPT' => 'application/json']));
        self::assertSame(403, $post->status);
        self::assertSame(0, Dec::cents((string) self::lancamento($id)['valor_liquidado']));
    }
}
