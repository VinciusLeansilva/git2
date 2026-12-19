<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\CrmPatrimonio;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Crm;
use Erp\Domain\Vendas;
use Erp\Tests\Integration\ErpTestCase;

/** Funil do CRM: cadastro com RFQ, mover entre etapas (auditado), próxima atividade obrigatória, ganho e perda. */
final class CrmTest extends ErpTestCase
{
    /** @return list<int> */
    private static function etapas(): array
    {
        $ids = array_map('intval', DB::col('SELECT id FROM crm_etapas WHERE ativo = 1 ORDER BY ordem, id'));
        self::assertGreaterThanOrEqual(2, count($ids), 'a instalação cria as etapas do funil');
        return $ids;
    }

    private static function nova(array $extra = []): int
    {
        return Crm::salvar(null, $extra + [
            'titulo' => 'Molde 2 cavidades — tampa 38 mm', 'parceiro_id' => (string) self::parceiro(),
            'valor_estimado' => '128.000,50', 'previsao_fechamento' => date('d/m/Y', strtotime('+20 days')),
            'etapa_id' => (string) self::etapas()[0], 'origem' => 'Indicação',
            'rfq_referencia' => 'RFQ-2291', 'rfq_peca' => 'Tampa flip-top', 'rfq_material' => 'PP', 'rfq_cavidades' => '2', 'rfq_volume_anual' => '1.200.000',
            'proxima_tipo' => 'LIGACAO', 'proxima_titulo' => 'Confirmar recebimento do 3D', 'proxima_vencimento' => date('Y-m-d', strtotime('+1 day')) . 'T10:30',
        ]);
    }

    public function testCriaComValorEmCentavosDadosDaRfqEProximaAtividade(): void
    {
        $id = self::nova();
        $o = DB::one('SELECT * FROM oportunidades WHERE id = ?', [$id]);
        self::assertSame('128000.50', $o['valor_estimado']);
        self::assertSame('ABERTA', $o['status']);
        self::assertSame(2, (int) $o['rfq_cavidades']);
        self::assertSame(1_200_000, (int) $o['rfq_volume_anual']);
        self::assertSame(self::$empresa, (int) $o['empresa_id']);
        $a = DB::one('SELECT * FROM atividades WHERE oportunidade_id = ?', [$id]);
        self::assertSame('LIGACAO', $a['tipo']);
        self::assertNull($a['concluida_em']);
        self::assertSame(date('Y-m-d', strtotime('+1 day')) . ' 10:30:00', $a['vencimento']);
        self::assertSame((int) $o['parceiro_id'], (int) $a['parceiro_id']);
        self::assertTrue((bool) DB::val("SELECT 1 FROM audit_logs WHERE tabela = 'oportunidades' AND registro_id = ? AND acao = 'CRIAR'", [(string) $id]));
    }

    public function testValidacaoJuntaTodosOsErrosPorCampo(): void
    {
        try {
            Crm::salvar(null, ['titulo' => 'x', 'valor_estimado' => 'abc', 'etapa_id' => '999999', 'contato_email' => 'nao-e-email',
                'rfq_cavidades' => '0', 'previsao_fechamento' => '31/02/2026', 'proxima_titulo' => 'a', 'proxima_vencimento' => '2027-01-01T10:00', 'proxima_tipo' => 'LIGACAO']);
            self::fail('Aceitou dados inválidos');
        } catch (ValidationException $e) {
            foreach (['titulo', 'parceiro_id', 'valor_estimado', 'etapa_id', 'contato_email', 'rfq_cavidades', 'previsao_fechamento'] as $campo) {
                self::assertArrayHasKey($campo, $e->errors, $campo);
            }
        }
    }

    public function testCriacaoExigeProximaAtividadeComData(): void
    {
        $this->expectException(ValidationException::class);
        self::nova(['proxima_vencimento' => '']);
    }

    public function testMoverDeEtapaPersisteReordenaEAudita(): void
    {
        [$e1, $e2] = self::etapas();
        $a = self::nova();
        $b = self::nova();
        $r = Crm::mover($a, $e2, 0, (int) DB::val('SELECT versao FROM oportunidades WHERE id = ?', [$a]));
        self::assertSame($e2, $r['etapa_id']);
        self::assertSame($e2, (int) DB::val('SELECT etapa_id FROM oportunidades WHERE id = ?', [$a]));
        self::assertTrue((bool) DB::val("SELECT 1 FROM audit_logs WHERE tabela = 'oportunidades' AND registro_id = ? AND acao = 'MOVER'", [(string) $a]));
        $etapa = DB::one("SELECT dados_anteriores, dados_novos FROM audit_logs WHERE tabela = 'oportunidades' AND registro_id = ? AND acao = 'ETAPA'", [(string) $a]);
        self::assertStringContainsString((string) DB::val('SELECT nome FROM crm_etapas WHERE id = ?', [$e2]), (string) $etapa['dados_novos']);

        // b entra na etapa 2 abaixo de a; depois sobe para o topo
        Crm::mover($b, $e2, 1);
        $ordem = array_map('intval', DB::col("SELECT id FROM oportunidades WHERE etapa_id = ? AND status = 'ABERTA' AND id IN (?, ?) ORDER BY ordem, id", [$e2, $a, $b]));
        self::assertSame([$a, $b], $ordem);
        Crm::mover($b, $e2, 0);
        $ordem = array_map('intval', DB::col("SELECT id FROM oportunidades WHERE etapa_id = ? AND status = 'ABERTA' AND id IN (?, ?) ORDER BY ordem, id", [$e2, $a, $b]));
        self::assertSame([$b, $a], $ordem);
        self::assertTrue((bool) DB::val("SELECT 1 FROM audit_logs WHERE tabela = 'oportunidades' AND registro_id = ? AND acao = 'REORDENAR'", [(string) $b]));
        self::assertNotSame($e1, $e2);
    }

    public function testMoverSemAtividadePendenteExigeProximaAtividade(): void
    {
        [$e1, $e2, $e3] = array_pad(self::etapas(), 3, null);
        $id = self::nova();
        DB::exec('UPDATE atividades SET concluida_em = NOW() WHERE oportunidade_id = ?', [$id]);
        try {
            Crm::mover($id, $e2, 0);
            self::fail('Moveu sem próxima atividade');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('proxima', $e->errors);
        }
        self::assertSame($e1, (int) DB::val('SELECT etapa_id FROM oportunidades WHERE id = ?', [$id]));
        Crm::mover($id, $e2, 0, null, ['tipo' => 'REUNIAO', 'titulo' => 'Revisar o 3D com a engenharia', 'vencimento' => date('Y-m-d', strtotime('+2 days')) . 'T14:00']);
        self::assertSame($e2, (int) DB::val('SELECT etapa_id FROM oportunidades WHERE id = ?', [$id]));
        self::assertSame(1, (int) DB::val('SELECT COUNT(*) FROM atividades WHERE oportunidade_id = ? AND concluida_em IS NULL', [$id]));
    }

    public function testTravaOtimistaRecusaVersaoAntiga(): void
    {
        $id = self::nova();
        $v = (int) DB::val('SELECT versao FROM oportunidades WHERE id = ?', [$id]);
        Crm::salvar($id, ['titulo' => 'Molde alterado', 'parceiro_id' => (string) DB::val('SELECT parceiro_id FROM oportunidades WHERE id = ?', [$id]),
            'etapa_id' => (string) self::etapas()[0], 'valor_estimado' => '1,00'], $v);
        try {
            Crm::mover($id, self::etapas()[1], 0, $v);
            self::fail('Aceitou versão antiga');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
    }

    public function testPerderExigeMotivoDaListaEJustificativa(): void
    {
        $id = self::nova();
        try {
            Crm::perder($id, 'Qualquer coisa', 'curto');
            self::fail('Perdeu sem motivo válido');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motivo_tipo', $e->errors);
            self::assertArrayHasKey('motivo', $e->errors);
        }
        Crm::perder($id, 'Prazo de entrega', 'Concorrente entrega em 6 semanas, pedimos 10.');
        $o = DB::one('SELECT * FROM oportunidades WHERE id = ?', [$id]);
        self::assertSame('PERDIDA', $o['status']);
        self::assertSame('Prazo de entrega', $o['motivo_perda_tipo']);
        self::assertNotNull($o['fechada_em']);
        $aud = DB::one("SELECT motivo FROM audit_logs WHERE tabela = 'oportunidades' AND registro_id = ? AND acao = 'PERDER'", [(string) $id]);
        self::assertStringContainsString('6 semanas', (string) $aud['motivo']);
        $this->expectException(HttpException::class);
        Crm::mover($id, self::etapas()[1], 0);
    }

    public function testReabrirVoltaAoFunil(): void
    {
        $id = self::nova();
        Crm::perder($id, 'Cliente sem retorno', 'Comprador não responde há 30 dias.');
        Crm::reabrir($id, 'Cliente pediu nova cotação com aço H13.');
        $o = DB::one('SELECT status, motivo_perda_tipo, fechada_em FROM oportunidades WHERE id = ?', [$id]);
        self::assertSame(['ABERTA', null, null], [$o['status'], $o['motivo_perda_tipo'], $o['fechada_em']]);
    }

    public function testGanharVinculaPropostaDoClienteEAprovacaoEmVendasTambemGanha(): void
    {
        $cliente = self::parceiro();
        $id = self::nova(['parceiro_id' => (string) $cliente]);
        $venda = Vendas::salvar(null, ['tipo' => 'ORCAMENTO', 'cliente_id' => $cliente, 'itens' => [['produto_id' => self::produto(), 'quantidade' => '1']]]);
        Crm::ganhar($id, $venda);
        $o = DB::one('SELECT status, venda_id FROM oportunidades WHERE id = ?', [$id]);
        self::assertSame(['GANHA', $venda], [$o['status'], (int) $o['venda_id']]);
        self::assertSame($id, (int) DB::val('SELECT oportunidade_id FROM vendas WHERE id = ?', [$venda]));

        // Fluxo pelo contrato: proposta criada com oportunidade_id e aprovada em vendas marca como ganha.
        $id2 = self::nova(['parceiro_id' => (string) $cliente]);
        $v2 = Vendas::salvar(null, ['tipo' => 'ORCAMENTO', 'cliente_id' => $cliente, 'oportunidade_id' => $id2, 'itens' => [['produto_id' => self::produto(), 'quantidade' => '1']]]);
        Vendas::aprovar($v2);
        self::assertSame('GANHA', DB::val('SELECT status FROM oportunidades WHERE id = ?', [$id2]));
    }

    public function testGanharRecusaPropostaDeOutroCliente(): void
    {
        $id = self::nova();
        $venda = Vendas::salvar(null, ['tipo' => 'ORCAMENTO', 'cliente_id' => self::parceiro(), 'itens' => [['produto_id' => self::produto(), 'quantidade' => '1']]]);
        $this->expectException(ValidationException::class);
        Crm::ganhar($id, $venda);
    }

    public function testAtividadesRegistrarEConcluir(): void
    {
        $id = self::nova();
        $feita = Crm::registrarAtividade(['oportunidade_id' => $id, 'tipo' => 'WHATSAPP', 'titulo' => 'Mandei o PDF da proposta', 'concluida' => '1']);
        self::assertNotNull(DB::val('SELECT concluida_em FROM atividades WHERE id = ?', [$feita]));
        $pend = (int) DB::val('SELECT id FROM atividades WHERE oportunidade_id = ? AND concluida_em IS NULL', [$id]);
        Crm::concluirAtividade($pend, 'Cliente confirmou recebimento');
        $a = DB::one('SELECT concluida_em, descricao FROM atividades WHERE id = ?', [$pend]);
        self::assertNotNull($a['concluida_em']);
        self::assertStringContainsString('Resultado: Cliente confirmou', (string) $a['descricao']);
        $this->expectException(HttpException::class);
        Crm::concluirAtividade($pend);
    }

    public function testPonderadoSemFloat(): void
    {
        self::assertSame(3_333, Crm::ponderado(13_333, 25));
        self::assertSame(64_000_25, Crm::ponderado(128_000_50, 50));
    }

    public function testOutraEmpresaNaoEnxergaAOportunidade(): void
    {
        $id = self::nova();
        DB::exec('UPDATE oportunidades SET empresa_id = ? WHERE id = ?', [self::outraEmpresa(), $id]);
        $this->expectException(HttpException::class);
        Crm::mover($id, self::etapas()[1], 0);
    }

    private static function outraEmpresa(): int
    {
        $id = (int) DB::val("SELECT id FROM empresas_unidades WHERE id <> ? ORDER BY id LIMIT 1", [self::$empresa]);
        if ($id === 0) {
            $base = DB::one('SELECT * FROM empresas_unidades WHERE id = ?', [self::$empresa]);
            unset($base['id']);
            $base['nome'] = 'Filial de testes CRM';
            foreach (['cnpj', 'documento'] as $k) {
                if (array_key_exists($k, $base)) {
                    $base[$k] = null;
                }
            }
            $id = DB::insert('empresas_unidades', $base);
        }
        return $id;
    }
}
