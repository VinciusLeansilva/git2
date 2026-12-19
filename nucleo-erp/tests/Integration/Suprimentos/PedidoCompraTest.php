<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Suprimentos;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Compras;
use Erp\Domain\Estoque;
use Erp\Support\Dec;
use Erp\Tests\Integration\ErpTestCase;

final class PedidoCompraTest extends ErpTestCase
{
    public function testDoisItensComFreteAprovarReceberConfereCustoMedioETitulos(): void
    {
        $a = self::produto('0.00', '0.00');
        $b = self::produto('0.00', '0.00');
        $dep = self::deposito();
        // Saldo anterior de A: 10 un a R$ 9,00 → a média ponderada precisa considerar o estoque existente.
        Estoque::movimentar($a, $dep, 10_000, 'ENTRADA', 90_000);
        $forn = self::parceiro(false, true);
        try {
        $id = Compras::salvar(null, [
            'fornecedor_id' => $forn, 'frete' => 3_000,
            'itens' => [
                ['produto_id' => $a, 'quantidade' => 10_000, 'custo_unitario' => 110_000],
                ['produto_id' => $b, 'quantidade' => 2_000, 'custo_unitario' => 80_000],
            ],
            'parcelas' => [
                ['vencimento' => date('Y-m-d', strtotime('+30 days')), 'valor' => '100,00', 'forma_pagamento_id' => self::forma('BOLETO')],
                ['vencimento' => date('Y-m-d', strtotime('+60 days')), 'valor' => '56,00', 'forma_pagamento_id' => self::forma('BOLETO')],
            ],
        ]);
        } catch (ValidationException $e) { self::fail(json_encode($e->errors, JSON_UNESCAPED_UNICODE)); }
        Compras::enviarAprovacao($id);
        Compras::aprovar($id);
        $r = Compras::receber($id);

        // Subtotal 110,00 + 16,00 = 126,00; frete 30,00 rateado pelo valor: A 26,19 (110/126) e B 3,81.
        // A: (10 × 9,00 + 110,00 + 26,19) ÷ 20 = 11,3095.
        self::assertSame(2, $r['entradas']);
        $sa = Estoque::saldo($a, $dep);
        self::assertSame(20_000, $sa['quantidade']);
        self::assertSame(113_095, $sa['custo_medio']);
        // B: (16,00 + 3,81) ÷ 2 = 9,905.
        self::assertSame(99_050, Estoque::saldo($b, $dep)['custo_medio']);

        $titulos = DB::all('SELECT valor_total, data_vencimento FROM lancamentos WHERE id IN (' . implode(',', array_map('intval', $r['titulos'])) . ') ORDER BY data_vencimento');
        self::assertSame('100.00', $titulos[0]['valor_total']);
        self::assertSame(15_600, array_sum(array_map(static fn ($t): int => Dec::cents((string) $t['valor_total']), $titulos)), 'total com frete');
    }

    public function testValidacaoApontaCadaCampoDoItemEParcelas(): void
    {
        $kg = self::produto();
        DB::run("UPDATE produtos SET unidade = 'UN' WHERE id = ?", [$kg]);
        try {
            Compras::salvar(null, [
                'fornecedor_id' => self::parceiro(false, true),
                'itens' => [['produto_id' => $kg, 'quantidade' => '1,5', 'custo_unitario' => '']],
                'parcelas' => [['vencimento' => '', 'valor' => '10,00']],
            ]);
            self::fail('deveria recusar');
        } catch (ValidationException $e) {
            $erros = $e->errors;
            self::assertArrayHasKey('itens.0.quantidade', $erros, 'UN não aceita fração');
            self::assertStringContainsString('fra', $erros['itens.0.quantidade']);
            self::assertArrayHasKey('itens.0.custo_unitario', $erros);
            self::assertArrayHasKey('parcelas.0.vencimento', $erros);
        }
    }

    public function testDevolverVoltaParaRascunhoComMotivo(): void
    {
        $id = Compras::salvar(null, ['fornecedor_id' => self::parceiro(false, true), 'itens' => [
            ['produto_id' => self::produto(), 'quantidade' => 1_000, 'custo_unitario' => 10_000],
        ]]);
        Compras::enviarAprovacao($id);
        Compras::devolver($id, 'Cotar com mais um fornecedor de aço');
        self::assertSame('RASCUNHO', DB::val('SELECT status FROM compras WHERE id = ?', [$id]));
        self::assertSame('Cotar com mais um fornecedor de aço', DB::val("SELECT motivo FROM audit_logs WHERE tabela = 'compras' AND registro_id = ? AND acao = 'DEVOLVER'", [$id]));
    }

    public function testCancelarCompraRecebidaEstornaEstoque(): void
    {
        $p = self::produto();
        $id = Compras::salvar(null, ['fornecedor_id' => self::parceiro(false, true), 'itens' => [
            ['produto_id' => $p, 'quantidade' => 4_000, 'custo_unitario' => 50_000],
        ]]);
        Compras::aprovar($id);
        Compras::receber($id);
        self::assertSame(4_000, Estoque::saldo($p, self::deposito())['quantidade']);
        Compras::cancelar($id, 'Mercadoria devolvida ao fornecedor');
        self::assertSame(0, Estoque::saldo($p, self::deposito())['quantidade']);
        self::assertSame('CANCELADO', DB::val('SELECT status FROM compras WHERE id = ?', [$id]));
    }

    public function testRecebimentoComChaveDeOutroCnpjERecusado(): void
    {
        $forn = self::parceiro(false, true);
        DB::run("UPDATE parceiros SET documento = '60746948000112' WHERE id = ?", [$forn]);
        $id = Compras::salvar(null, ['fornecedor_id' => $forn, 'itens' => [
            ['produto_id' => self::produto(), 'quantidade' => 1_000, 'custo_unitario' => 10_000],
        ]]);
        Compras::aprovar($id);
        $chave = self::chave('35' . date('ym') . '99888777000100' . '55' . '001' . '000000123' . '1' . '00000001');
        self::assertTrue(Compras::chaveValida($chave));
        $this->expectException(ValidationException::class);
        Compras::receber($id, null, ['chave' => $chave]);
    }

    public function testCompraDeServicoNaoEntraNoEstoque(): void
    {
        $srv = self::produto('0.00', '0.00', false, 'SERVICO');
        $id = Compras::salvar(null, ['fornecedor_id' => self::parceiro(false, true), 'plano_conta_id' => self::pc('5.3.4'), 'itens' => [
            ['produto_id' => $srv, 'quantidade' => 1_000, 'custo_unitario' => 4_500_000, 'descricao' => 'Têmpera e revenido — inserto H13'],
        ]]);
        Compras::aprovar($id);
        $r = Compras::receber($id);
        self::assertSame(0, $r['entradas']);
        self::assertCount(1, $r['titulos']);
        self::assertSame(0, (int) DB::val("SELECT COUNT(*) FROM estoque_movimentos WHERE origem = 'COMPRA' AND origem_id = ?", [$id]));
    }

    public function testUltimosCustosEItensSugeridos(): void
    {
        $p = self::produto();
        $forn = self::parceiro(false, true);
        $id = Compras::salvar(null, ['fornecedor_id' => $forn, 'itens' => [['produto_id' => $p, 'quantidade' => 2_000, 'custo_unitario' => 123_400]]]);
        Compras::aprovar($id);
        Compras::receber($id);
        $c = Compras::ultimosCustos([$p], $forn)[$p];
        self::assertSame(123_400, $c['geral']);
        self::assertSame(123_400, $c['fornecedor']);
        self::assertSame([$p], array_column(Compras::itensSugeridos([$p], $forn), 'produto_id'));
    }

    /** Completa os 43 primeiros dígitos com o DV (módulo 11). */
    private static function chave(string $base): string
    {
        $soma = 0;
        $peso = 2;
        for ($i = 42; $i >= 0; $i--) {
            $soma += (int) $base[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $dv = 11 - $soma % 11;
        return $base . ($dv >= 10 ? 0 : $dv);
    }
}
