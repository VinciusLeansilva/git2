<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Vendas;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Vendas;
use Erp\Platform\Auth;
use Erp\Tests\Integration\ErpTestCase;

/** Proposta técnica / pedido (fatia 2): cálculo, prazo em dias úteis, marcos de pagamento, limite de desconto e edição no lugar. */
final class PropostaTest extends ErpTestCase
{
    private static function vendedor(): int
    {
        return DB::insert('usuarios', [
            'nome' => 'Vendedor de teste', 'email' => 'vend-' . bin2hex(random_bytes(4)) . '@testes.invalid',
            'senha_hash' => Crypto::hashPassword(bin2hex(random_bytes(16))), 'perfil' => 'VENDEDOR',
        ]);
    }

    /** @return array<string,mixed> */
    private static function dados(int $cliente, array $extra = []): array
    {
        $molde = self::produto('48000.00', '0', false);
        $pino = self::produto('26.90', '12.00');
        return $extra + [
            'tipo' => 'ORCAMENTO', 'cliente_id' => $cliente, 'frete' => '150,00',
            'itens' => [
                ['produto_id' => $molde, 'quantidade' => '1', 'preco_unitario' => '50.000,00', 'especificacao' => 'Molde 2 cavidades, aço P20', 'prazo_dias_uteis' => '45'],
                ['produto_id' => $pino, 'quantidade' => '10', 'desconto_percentual' => '10'],
            ],
        ];
    }

    public function testCalculaTotaisEmCentavosComDescontoPorItemEFrete(): void
    {
        $p = Vendas::previa(self::dados(self::parceiro()));
        self::assertSame([], $p['erros']);
        self::assertSame(5_026_900, $p['totais']['subtotal']);
        self::assertSame(2_690, $p['totais']['desconto_itens']);
        self::assertSame(5_039_210, $p['totais']['total']);
        self::assertSame(45, $p['prazo_dias_uteis']);
        self::assertTrue($p['itens'][0]['sob_encomenda']);
    }

    public function testDiasUteisPulamFimDeSemanaEFeriados(): void
    {
        // Sexta 2026-12-18 + 1 dia útil = segunda 21; 24/12 (qui) + 1 = 28 (sexta 25 é Natal).
        self::assertSame('2026-12-21', Vendas::adicionarDiasUteis('2026-12-18', 1));
        self::assertSame('2026-12-28', Vendas::adicionarDiasUteis('2026-12-24', 1));
        // Carnaval 2027: 8 e 9 de fevereiro.
        self::assertSame('2027-02-10', Vendas::adicionarDiasUteis('2027-02-05', 1));
        self::assertSame('Sexta-feira Santa', Vendas::feriados(2027)['2027-03-26'] ?? null);
    }

    public function testMarcosQuarentaTrintaTrintaFechamExatoNoTotal(): void
    {
        $plano = Vendas::planoPagamento([
            ['gatilho' => 'PEDIDO', 'percentual' => '40', 'forma_pagamento_id' => self::forma('BOLETO')],
            ['gatilho' => 'TRY_OUT', 'percentual' => '30', 'forma_pagamento_id' => self::forma('BOLETO')],
            ['gatilho' => 'ENTREGA', 'percentual' => '30', 'forma_pagamento_id' => self::forma('BOLETO')],
        ], 5_409_210, '2026-12-18', '2027-02-25');
        self::assertSame([2_163_684, 1_622_763, 1_622_763], array_column($plano['linhas'], 'valor'));
        self::assertSame(['2026-12-18', '2027-02-25', '2027-02-25'], array_column($plano['linhas'], 'vencimento'));
        self::assertSame(5_409_210, $plano['soma']);
    }

    public function testMarcosQueNaoSomamCemPorCentoSaoRecusados(): void
    {
        try {
            Vendas::salvar(null, self::dados(self::parceiro(), ['parcelas' => [
                ['gatilho' => 'PEDIDO', 'percentual' => '40', 'forma_pagamento_id' => self::forma('BOLETO')],
                ['gatilho' => 'ENTREGA', 'percentual' => '30', 'forma_pagamento_id' => self::forma('BOLETO')],
            ]]));
            self::fail('Aceitou marcos somando 70%');
        } catch (ValidationException $e) {
            self::assertStringContainsString('somam 70', $e->errors['parcelas']);
        }
    }

    public function testErrosVoltamJuntosPorCampo(): void
    {
        $d = self::dados(self::parceiro(), ['validade' => '2000-01-01']);
        $d['itens'][1]['quantidade'] = '1,5'; // UN não aceita fração
        $d['cliente_id'] = null;
        try {
            Vendas::salvar(null, $d + ['exigir_cliente' => true]);
            self::fail('Salvou com erros');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('itens.1.quantidade', $e->errors);
            self::assertArrayHasKey('cliente_id', $e->errors);
            self::assertArrayHasKey('validade', $e->errors);
        }
    }

    public function testVendedorNaoPassaDoLimiteDeDescontoPorItem(): void
    {
        self::setting('vendas_desconto_max_percentual', '10');
        $cliente = self::parceiro();
        $d = self::dados($cliente);
        $d['itens'][1]['desconto_percentual'] = '15';
        Auth::actingAs(self::vendedor());
        try {
            Vendas::salvar(null, $d);
            self::fail('Vendedor deu 15% de desconto');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('itens.1.desconto', $e->errors);
        }
        $p = Vendas::previa($d);
        self::assertContains('desconto', array_column($p['avisos'], 'tipo'), 'a prévia avisa antes de salvar');
    }

    public function testEdicaoAlteraItensNoLugarEControlaVersao(): void
    {
        $d = self::dados(self::parceiro());
        $id = Vendas::salvar(null, $d);
        $ids = array_map('intval', DB::col('SELECT id FROM vendas_itens WHERE venda_id = ? ORDER BY ordem, id', [$id]));
        $versao = (int) DB::val('SELECT versao FROM vendas WHERE id = ?', [$id]);
        $d['itens'][0]['id'] = (string) $ids[0];
        $d['itens'][0]['especificacao'] = 'Molde 4 cavidades';
        unset($d['itens'][1]);
        Vendas::salvar($id, $d, $versao);
        $depois = DB::all('SELECT id, especificacao FROM vendas_itens WHERE venda_id = ?', [$id]);
        self::assertCount(1, $depois);
        self::assertSame($ids[0], (int) $depois[0]['id'], 'o item continua com o mesmo id (vínculo com a OP)');
        self::assertSame('Molde 4 cavidades', $depois[0]['especificacao']);
        $this->expectException(HttpException::class);
        Vendas::salvar($id, $d, $versao); // versão antiga
    }

    public function testVendedorNaoAbreVendaDeOutro(): void
    {
        $id = Vendas::salvar(null, self::dados(self::parceiro()));
        Auth::actingAs(self::vendedor());
        try {
            Vendas::buscar($id);
            self::fail('Vendedor abriu venda alheia');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }
    }
    public function testAprovarEFaturarPelosMarcosGeraTitulosEComSobEncomendaMargemPendente(): void
    {
        $boleto = self::forma('BOLETO');
        $d = self::dados(self::parceiro(), ['parcelas' => [
            ['gatilho' => 'PEDIDO', 'percentual' => '40', 'forma_pagamento_id' => $boleto],
            ['gatilho' => 'TRY_OUT', 'percentual' => '30', 'forma_pagamento_id' => $boleto],
            ['gatilho' => 'ENTREGA', 'percentual' => '30', 'forma_pagamento_id' => $boleto],
        ]]);
        $d['frete'] = '';
        unset($d['itens'][1]);
        $id = Vendas::salvar(null, $d);
        Vendas::aprovar($id);
        $v = DB::one('SELECT * FROM vendas WHERE id = ?', [$id]);
        self::assertSame(Vendas::adicionarDiasUteis(date('Y-m-d'), 45), $v['previsao_entrega'], 'previsão conta da aprovação');
        $r = Vendas::faturar($id);
        self::assertCount(3, $r['titulos']);
        $valores = array_map(static fn (int $t): string => (string) DB::val('SELECT valor_total FROM lancamentos WHERE id = ?', [$t]), $r['titulos']);
        self::assertSame(['20000.00', '15000.00', '15000.00'], $valores);
        $itens = DB::all('SELECT vi.*, p.controla_estoque, p.comissao_percentual AS produto_comissao FROM vendas_itens vi JOIN produtos p ON p.id = vi.produto_id WHERE vi.venda_id = ?', [$id]);
        $res = Vendas::resultado(DB::one('SELECT * FROM vendas WHERE id = ?', [$id]), $itens);
        self::assertSame(1, $res['pendentes'], 'molde sem custo apurado pela produção fica pendente');
    }
}
