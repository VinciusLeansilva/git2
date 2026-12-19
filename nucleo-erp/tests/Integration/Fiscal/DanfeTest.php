<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Core\DB;
use Erp\Domain\Fiscal\Code128;
use Erp\Domain\Fiscal\Danfe;
use Erp\Domain\Fiscal\Emissor;

final class DanfeTest extends FiscalTestCase
{
    public function testCode128cDaChaveConfereComReferencia(): void
    {
        // Larguras conferidas com a implementação de referência (reportlab) para esta chave: start C, 22 pares, checksum 26, stop.
        $l = Code128::larguras('35261211222333000181550010000000011330271201');
        self::assertCount(151, $l);
        self::assertSame([2, 1, 1, 2, 3, 2], array_slice($l, 0, 6), 'start C');
        self::assertSame([2, 3, 3, 1, 1, 1, 2], array_slice($l, -7), 'stop');
        self::assertSame(11 * 24 + 13, array_sum($l));
        self::assertStringStartsWith('<svg', Code128::svg('1234'));
    }

    public function testDanfeLeOsDadosDoXmlAutorizado(): void
    {
        self::comCertificado();
        $v = self::vendaFaturada(self::cliente(), [[self::item('48500.00', '84807100', self::grupo('102', '5101', '6101')), 1_000]], 'BOLETO');
        $r = Emissor::emitir($v);
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$r['nfe_id']]);
        $d = Danfe::dados($n);
        self::assertSame($n['chave'], $d['chave']);
        self::assertSame((string) $n['protocolo'], $d['protocolo']);
        self::assertSame('48500.00', $d['totais']['nota']);
        self::assertSame('5101', $d['itens'][0]['cfop']);
        self::assertSame('0102', $d['itens'][0]['cst']);
        self::assertCount(1, $d['duplicatas']);
        self::assertTrue($d['sem_valor'], 'homologação');
        self::assertStringContainsString('HOMOLOGAÇÃO', $d['motivo_sem_valor']);
    }
}
