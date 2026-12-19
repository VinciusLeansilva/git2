<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Controladoria;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Orcamento;
use Erp\Domain\OrcamentoExcedido;
use Erp\Domain\Titulos;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Tests\Integration\ErpTestCase;

/**
 * Orçamento (fatia 3): versões, grade conta × 12 meses com validação por célula, trava otimista e auditoria,
 * semáforo do orçado x realizado, políticas ALERTA/BLOQUEIO por conta/centro e decisão das solicitações.
 * Usa anos sem outros orçamentos (2032+) para não interferir nos demais testes.
 */
final class OrcamentoGradeTest extends ErpTestCase
{
    /** Políticas específicas criadas aqui não podem vazar para os outros testes de orçamento. */
    protected function tearDown(): void
    {
        DB::exec('DELETE FROM orcamento_politicas WHERE empresa_id = ?', [Empresa::raiz(self::$empresa)]);
        self::setting('orcamento_politica', 'ALERTA');
    }

    private static function versao(int $ano): int
    {
        return Orcamento::criarVersao($ano, 'Orçamento ' . $ano . ' ' . uniqid());
    }

    private static function despesa(int $valor, string $data, ?int $cc = null): int
    {
        return Titulos::criar([
            'tipo' => 'PAGAR', 'descricao' => 'Viagem técnica (teste orçamento)', 'plano_conta_id' => self::pc('5.4.2'), 'valor_total' => $valor,
            'data_competencia' => $data, 'data_vencimento' => $data, 'rateio' => [['centro_custo_id' => $cc ?? self::cc('2.2'), 'percentual' => 1_000_000]],
        ], false);
    }

    public function testCriarVersaoValidaNomeEAno(): void
    {
        try {
            Orcamento::criarVersao(1999, 'x');
            self::fail('Aceitou ano e nome inválidos');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('ano', $e->errors);
            self::assertArrayHasKey('nome', $e->errors);
        }
        $id = Orcamento::criarVersao(2032, 'Orçamento base 2032');
        self::assertSame('RASCUNHO', DB::val('SELECT status FROM orcamentos_versoes WHERE id = ?', [$id]));
        $this->expectException(ValidationException::class);
        Orcamento::criarVersao(2032, 'Orçamento base 2032');
    }

    public function testSalvarGradeValidaCelulasGravaSoOQueMudouEAudita(): void
    {
        $v = self::versao(2033);
        $cc = self::cc('2.2');
        $conta = self::pc('5.4.2');
        try {
            Orcamento::salvarGrade($v, $cc, [$conta => [1 => '1.000,00', 2 => 'abc', 3 => '-5']]);
            self::fail('Aceitou valores inválidos');
        } catch (ValidationException $e) {
            self::assertArrayHasKey("v[$conta][2]", $e->errors);
            self::assertArrayHasKey("v[$conta][3]", $e->errors);
        }
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM orcamentos WHERE versao_id = ?', [$v]), 'nada gravado quando há erro');

        $lock = (int) DB::val('SELECT versao FROM orcamentos_versoes WHERE id = ?', [$v]);
        $n = Orcamento::salvarGrade($v, $cc, [$conta => [1 => '1.000,00', 2 => '1.250,50', 3 => '']], $lock);
        self::assertSame(2, $n);
        $g = Orcamento::grade($v, $cc);
        $linha = array_values(array_filter($g['contas'], static fn (array $c): bool => $c['id'] === $conta))[0];
        self::assertSame(100_000, $linha['meses'][1]);
        self::assertSame(125_050, $linha['meses'][2]);
        self::assertNull($linha['meses'][3]);

        // Reenviar os mesmos valores não altera nada.
        self::assertSame(0, Orcamento::salvarGrade($v, $cc, [$conta => [1 => '1.000,00', 2 => '1.250,50']]));

        // Auditoria célula a célula com antes/depois.
        $aud = DB::one("SELECT * FROM audit_logs WHERE tabela = 'orcamentos_versoes' AND registro_id = ? AND acao = 'EDITAR_GRADE' ORDER BY id DESC LIMIT 1", [$v]);
        self::assertNotNull($aud);
        self::assertStringContainsString('"' . $conta . '/2":"1250.50"', (string) $aud['dados_novos']);

        // Trava otimista: a versão lida antes da gravação está desatualizada.
        try {
            Orcamento::salvarGrade($v, $cc, [$conta => [1 => '9,99']], $lock);
            self::fail('Gravou com versão desatualizada');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
    }

    public function testVersaoAprovadaNaoEditaERevisaoCopiaValores(): void
    {
        $v = self::versao(2034);
        $cc = self::cc('2.2');
        $conta = self::pc('5.4.2');
        Orcamento::salvarGrade($v, $cc, [$conta => [5 => '800,00']]);
        Orcamento::aprovarVersao($v);
        self::assertSame($v, Orcamento::versaoVigente(2034));
        try {
            Orcamento::salvarGrade($v, $cc, [$conta => [5 => '900,00']]);
            self::fail('Editou versão aprovada');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('versao', $e->errors);
        }
        $rev = Orcamento::copiarVersao($v, 'Revisão 1');
        self::assertSame(80_000, Orcamento::grade($rev, $cc)['contas'][array_search($conta, array_column(Orcamento::grade($rev, $cc)['contas'], 'id'), true)]['meses'][5]);
        self::assertSame(1, Orcamento::salvarGrade($rev, $cc, [$conta => [5 => '900,00']]));
    }

    public function testSemaforoLimites(): void
    {
        self::assertSame('verde', Orcamento::semaforo(100_000, 90_000)['nivel']);
        self::assertSame('amarelo', Orcamento::semaforo(100_000, 90_001)['nivel']);
        self::assertSame('amarelo', Orcamento::semaforo(100_000, 100_000)['nivel']);
        self::assertSame('vermelho', Orcamento::semaforo(100_000, 100_001)['nivel']);
        self::assertSame('nao_orcado', Orcamento::semaforo(0, 1)['nivel']);
        self::assertSame('neutro', Orcamento::semaforo(0, 0)['nivel']);
        self::assertSame('verde', Orcamento::semaforo(100_000, 100_000, true)['nivel'], 'receita: meta atingida');
        self::assertSame('vermelho', Orcamento::semaforo(100_000, 89_999, true)['nivel']);
        self::assertSame(1_000_000, Orcamento::semaforo(100_000, 100_000)['pct']);
    }

    public function testAcompanhamentoMarcaEstouroNoMesENoAcumulado(): void
    {
        $v = self::versao(2035);
        $cc = self::cc('2.2');
        $conta = self::pc('5.4.2');
        Orcamento::salvarGrade($v, $cc, [$conta => [1 => '1.000,00', 2 => '1.000,00']]);
        Orcamento::aprovarVersao($v);
        self::despesa(50_000, '2035-01-15');
        self::despesa(150_000, '2035-02-10');

        $a = Orcamento::acompanhamento(2035, 2);
        $l = array_values(array_filter($a['linhas'], static fn (array $x): bool => $x['id'] === $conta))[0];
        self::assertSame(100_000, $l['mes_prev']);
        self::assertSame(150_000, $l['mes_real']);
        self::assertSame('vermelho', $l['mes_sem']['nivel']);
        self::assertSame(200_000, $l['ac_prev']);
        self::assertSame(200_000, $l['ac_real']);
        self::assertSame('amarelo', $l['ac_sem']['nivel']);
        self::assertGreaterThanOrEqual(1, $a['estouros']);

        // Janeiro isolado: dentro.
        $jan = array_values(array_filter(Orcamento::acompanhamento(2035, 1)['linhas'], static fn (array $x): bool => $x['id'] === $conta))[0];
        self::assertSame('verde', $jan['mes_sem']['nivel']);

        // Filtro por outro centro: nada orçado nem realizado nesta conta.
        $outro = Orcamento::acompanhamento(2035, 2, null, [self::cc('3.1')]);
        self::assertSame([], array_values(array_filter($outro['linhas'], static fn (array $x): bool => $x['id'] === $conta)));
    }

    public function testPoliticaPorContaECentroBloqueiaESolicitacaoRejeitada(): void
    {
        $v = self::versao(2036);
        $cc = self::cc('2.2');
        $conta = self::pc('5.4.2');
        Orcamento::salvarGrade($v, $cc, [$conta => [3 => '1.000,00']]);
        Orcamento::aprovarVersao($v);
        self::setting('orcamento_politica', 'ALERTA');

        try {
            Orcamento::salvarPolitica(['plano_conta_id' => $conta, 'centro_custo_id' => $cc, 'politica' => 'XPTO', 'tolerancia' => '-1']);
            self::fail('Aceitou política inválida');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('politica', $e->errors);
            self::assertArrayHasKey('tolerancia', $e->errors);
        }
        $pol = Orcamento::salvarPolitica(['plano_conta_id' => $conta, 'centro_custo_id' => $cc, 'politica' => 'BLOQUEIO', 'tolerancia' => '10']);
        self::assertSame($pol, Orcamento::salvarPolitica(['plano_conta_id' => $conta, 'centro_custo_id' => $cc, 'politica' => 'BLOQUEIO', 'tolerancia' => '10']), 'mesma conta/centro atualiza em vez de duplicar');
        [$tipo, $tol] = Orcamento::politica(Empresa::raiz(), $conta, $cc);
        self::assertSame('BLOQUEIO', $tipo);
        self::assertSame(100_000, $tol);

        $payload = ['tipo' => 'PAGAR', 'descricao' => 'Visita técnica ao cliente', 'plano_conta_id' => $conta, 'valor_total' => 105_000,
            'data_competencia' => '2036-03-10', 'data_vencimento' => '2036-03-10', 'rateio' => [['centro_custo_id' => $cc, 'percentual' => 1_000_000]]];
        Titulos::criar($payload); // 105% com tolerância de 10%: passa
        try {
            Titulos::criar(['descricao' => 'Segunda visita técnica'] + $payload);
            self::fail('Deveria bloquear acima da tolerância');
        } catch (OrcamentoExcedido $e) {
            $sol = Orcamento::solicitar(['descricao' => 'Segunda visita técnica'] + $payload, 'Cliente pediu visita extra para try-out', $e->alertas);
        }

        // Quem pediu não aprova a própria despesa (exceto administrador).
        $controller = DB::insert('usuarios', ['nome' => 'Controller teste', 'email' => uniqid('ctrl') . '@exemplo.invalid', 'senha_hash' => 'x', 'perfil' => 'CONTROLLER', 'todas_empresas' => 1]);
        try {
            Auth::actingAs($controller);
            try {
                Orcamento::rejeitar($sol, 'ok');
                self::fail('Aceitou parecer curto demais');
            } catch (ValidationException) {
                self::assertSame('PENDENTE', DB::val('SELECT status FROM solicitacoes_despesa WHERE id = ?', [$sol]));
            }
            Orcamento::rejeitar($sol, 'Sem verba neste trimestre; reagendar para abril');
        } finally {
            Auth::actingAs(self::$admin);
        }
        $s = DB::one('SELECT * FROM solicitacoes_despesa WHERE id = ?', [$sol]);
        self::assertSame('REJEITADA', $s['status']);
        self::assertSame($controller, (int) $s['decidido_por']);
        self::assertNull($s['lancamento_id']);
        $this->expectException(ValidationException::class);
        Orcamento::aprovar($sol);
    }

    public function testRemoverPoliticaExigeMotivoEAudita(): void
    {
        $id = Orcamento::salvarPolitica(['plano_conta_id' => '', 'centro_custo_id' => self::cc('4'), 'politica' => 'ALERTA', 'tolerancia' => '']);
        try {
            Orcamento::removerPolitica($id, '');
            self::fail('Removeu sem motivo');
        } catch (ValidationException) {
            self::assertNotNull(DB::val('SELECT 1 FROM orcamento_politicas WHERE id = ?', [$id]));
        }
        Orcamento::removerPolitica($id, 'Centro passou a seguir a regra geral');
        self::assertNull(DB::val('SELECT 1 FROM orcamento_politicas WHERE id = ?', [$id]));
        self::assertSame('Centro passou a seguir a regra geral', DB::val("SELECT motivo FROM audit_logs WHERE tabela = 'orcamento_politicas' AND registro_id = ? AND acao = 'REMOVER'", [$id]));
    }

    public function testGestorDeAreaNaoAbreGradeDeOutroCentro(): void
    {
        $v = self::versao(2037);
        $gestor = DB::insert('usuarios', ['nome' => 'Gestor teste orçamento', 'email' => uniqid('gestor') . '@exemplo.invalid', 'senha_hash' => 'x', 'perfil' => 'GESTOR_AREA', 'todas_empresas' => 1, 'centro_custo_id' => self::cc('3.2')]);
        try {
            Auth::actingAs($gestor);
            self::assertNotEmpty(Orcamento::grade($v, self::cc('3.2'))['contas']);
            $this->expectException(HttpException::class);
            Orcamento::grade($v, self::cc('1'));
        } finally {
            Auth::actingAs(self::$admin);
        }
    }
}
