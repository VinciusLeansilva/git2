<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Painel;
use Erp\Domain\Fiscal\Remessa;
use Erp\Domain\Producao\Ordens;
use Erp\Support\Dec;

/** Remessa/retorno sem valor comercial não soma como faturamento. */
final class PainelTest extends FiscalTestCase
{
    public function testRemessaNaoEntraNoFaturamentoDoMes(): void
    {
        self::comCertificado();
        $antes = Painel::resumo();
        self::assertSame('AUTORIZADA', Emissor::emitir(self::vendaFaturada(self::cliente(), [[self::item('1000.00'), 3_000]]))['status']);
        $r = Remessa::emitir([
            'tipo' => 'REMESSA_INDUSTRIALIZACAO', 'destinatario_id' => self::cliente(),
            'ordem_id' => Ordens::salvar(null, ['descricao' => 'Molde tampa 38 mm', 'quantidade' => '1']),
            'retorno_previsto' => date('Y-m-d', strtotime('+10 days')),
            'itens' => [['descricao' => 'Placa P20 para têmpera', 'ncm' => '84807100', 'quantidade' => '2', 'valor_unitario' => '5.000,00']],
        ]);
        self::assertSame('AUTORIZADA', $r['status']);
        $depois = Painel::resumo();
        self::assertSame(300_000, Dec::cents($depois['valor_mes']) - Dec::cents($antes['valor_mes']));
        self::assertSame(1, $depois['autorizadas_mes'] - $antes['autorizadas_mes']);
        self::assertSame(1, $depois['remessas_mes'] - $antes['remessas_mes']);
        self::assertSame(1_000_000, Dec::cents($depois['valor_remessas_mes']) - Dec::cents($antes['valor_remessas_mes']));

        $d = Painel::dados();
        $mes = $d['meses'][date('Y-m')];
        self::assertGreaterThanOrEqual(300_000, $mes['venda']);
        self::assertGreaterThanOrEqual(1_000_000, $mes['remessa']);
        self::assertContains('5901', array_column($d['cfops'], 'cfop'));
    }
}
