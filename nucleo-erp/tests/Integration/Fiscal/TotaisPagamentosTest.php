<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use DOMDocument;
use DOMXPath;
use Erp\Core\DB;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Esquema;
use Erp\Domain\Fiscal\Previa;
use Erp\Domain\Vendas;
use Erp\Support\Dec;

final class TotaisPagamentosTest extends FiscalTestCase
{
    private static function x(int $nfeId): DOMXPath
    {
        $d = new DOMDocument();
        $d->loadXML((string) Arquivos::ler((string) DB::val('SELECT xml_arquivo FROM nfes WHERE id = ?', [$nfeId])));
        $x = new DOMXPath($d);
        $x->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        return $x;
    }

    private static function s(DOMXPath $x, string $q): string
    {
        return (string) $x->evaluate("string($q)");
    }

    public function testDescontoEFreteRateadosEVnfConfere(): void
    {
        $molde = self::item('10000.00', '84807100', self::grupo('102', '5101', '6101'));
        $pino = self::item('25.00', '73182400', self::grupo('102', '5102', '6102'));
        $v = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => self::cliente(), 'desconto' => '500.00', 'frete' => '350.00',
            'itens' => [['produto_id' => $molde, 'quantidade' => 1_000], ['produto_id' => $pino, 'quantidade' => 8_000]]]);
        $total = Dec::cents((string) DB::val('SELECT total FROM vendas WHERE id = ?', [$v]));
        self::assertSame(10_000_00 + 200_00 - 500_00 + 350_00, $total);
        Vendas::faturar($v, ['parcelas' => [['forma_pagamento_id' => self::forma('PIX'), 'valor' => $total]]]);

        self::comCertificado();
        $r = Emissor::emitir($v);
        self::assertSame('AUTORIZADA', $r['status'], (string) $r['motivo']);
        $x = self::x($r['nfe_id']);
        self::assertSame('10200.00', self::s($x, '//n:ICMSTot/n:vProd'));
        self::assertSame('500.00', self::s($x, '//n:ICMSTot/n:vDesc'));
        self::assertSame('350.00', self::s($x, '//n:ICMSTot/n:vFrete'));
        self::assertSame('10050.00', self::s($x, '//n:ICMSTot/n:vNF'));
        // Rateio por item soma o total
        $desc = 0;
        $frete = 0;
        foreach ($x->query('//n:det/n:prod') as $p) {
            $desc += Dec::cents((string) $x->evaluate('string(n:vDesc)', $p));
            $frete += Dec::cents((string) $x->evaluate('string(n:vFrete)', $p));
        }
        self::assertSame(500_00, $desc);
        self::assertSame(350_00, $frete);
        self::assertSame('10050.00', self::s($x, '//n:pag/n:detPag/n:vPag'));
        self::assertSame('17', self::s($x, '//n:detPag/n:tPag'));
        self::assertSame('0', self::s($x, '//n:detPag/n:indPag'));
        self::assertSame(0, (int) $x->evaluate('count(//n:cobr)'), 'PIX à vista não gera fatura');
    }

    public function testFaturaCobreTodasAsParcelasEmAbertoInclusiveVencidas(): void
    {
        $p = self::item('3000.00');
        $v = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => self::cliente(), 'itens' => [['produto_id' => $p, 'quantidade' => 1_000]]]);
        $f = self::forma('BOLETO');
        Vendas::faturar($v, ['parcelas' => [
            ['forma_pagamento_id' => $f, 'valor' => 100_000, 'vencimento' => date('Y-m-d', strtotime('+30 days'))],
            ['forma_pagamento_id' => $f, 'valor' => 100_000, 'vencimento' => date('Y-m-d', strtotime('+60 days'))],
            ['forma_pagamento_id' => $f, 'valor' => 100_000, 'vencimento' => date('Y-m-d', strtotime('+90 days'))],
        ]]);
        $parc = DB::all('SELECT * FROM vendas_parcelas WHERE venda_id = ? ORDER BY numero', [$v]);
        self::assertCount(3, $parc);
        // Nota emitida com atraso: parcela 1 venceu e foi paga, parcela 2 venceu e está em aberto.
        DB::update('vendas_parcelas', ['vencimento' => date('Y-m-d', strtotime('-40 days'))], 'id = ?', [(int) $parc[0]['id']]);
        DB::exec("UPDATE lancamentos SET data_vencimento = ?, valor_liquidado = valor_total, status = 'LIQUIDADO' WHERE id = ?", [date('Y-m-d', strtotime('-40 days')), (int) $parc[0]['lancamento_id']]);
        DB::update('vendas_parcelas', ['vencimento' => date('Y-m-d', strtotime('-10 days'))], 'id = ?', [(int) $parc[1]['id']]);
        DB::update('lancamentos', ['data_vencimento' => date('Y-m-d', strtotime('-10 days'))], 'id = ?', [(int) $parc[1]['lancamento_id']]);

        $prev = Previa::montar($v);
        $cobr = $prev['pagamentos']['cobr'];
        self::assertCount(2, $cobr['dup'], 'duplicatas = parcelas em aberto, vencidas ou não');
        self::assertSame(200_000, $cobr['fat']['vOrig']);
        self::assertSame($cobr['fat']['vOrig'], array_sum(array_column($cobr['dup'], 'vDup')));
        self::assertSame(date('Y-m-d'), $cobr['dup'][0]['dVenc'], 'vencida sai com vencimento na emissão');
        self::assertCount(2, $prev['pagamentos']['avisos']);
        $pag = $prev['pagamentos']['pag'];
        self::assertSame(300_000, array_sum(array_column($pag, 'vPag')), 'pagamentos somam o vNF');
        $porInd = [];
        foreach ($pag as $g) {
            $porInd[$g['indPag']] = ($porInd[$g['indPag']] ?? 0) + $g['vPag'];
        }
        self::assertSame([0 => 100_000, 1 => 200_000], [0 => $porInd[0], 1 => $porInd[1]]);

        self::comCertificado();
        $r = Emissor::emitir($v);
        self::assertSame('AUTORIZADA', $r['status'], (string) $r['motivo']);
        $x = self::x($r['nfe_id']);
        self::assertSame('2000.00', self::s($x, '//n:cobr/n:fat/n:vOrig'));
        self::assertSame('2000.00', self::s($x, '//n:cobr/n:fat/n:vLiq'));
        self::assertSame(2, (int) $x->evaluate('count(//n:cobr/n:dup)'));
        self::assertSame([], Esquema::validar((string) Arquivos::ler((string) DB::val('SELECT xml_arquivo FROM nfes WHERE id = ?', [$r['nfe_id']]))));
    }
}
