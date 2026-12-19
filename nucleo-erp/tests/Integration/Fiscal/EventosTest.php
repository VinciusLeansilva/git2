<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Eventos;
use Erp\Domain\Fiscal\Esquema;

final class EventosTest extends FiscalTestCase
{
    private function autorizada(): int
    {
        self::comCertificado();
        $r = Emissor::emitir(self::vendaFaturada(self::cliente(), [[self::item('1200.00'), 1_000]]));
        self::assertSame('AUTORIZADA', $r['status']);
        return $r['nfe_id'];
    }

    public function testCancelamentoComJustificativaCurtaEhRecusado(): void
    {
        $id = $this->autorizada();
        try {
            Eventos::cancelar($id, 'curta demais');
            self::fail('Aceitou justificativa curta');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('justificativa', $e->errors);
        }
        self::assertSame('AUTORIZADA', DB::val('SELECT status FROM nfes WHERE id = ?', [$id]));
    }

    public function testCancelamentoValidoMudaStatusERegistraEvento(): void
    {
        $id = $this->autorizada();
        $venda = (int) DB::val('SELECT venda_id FROM nfes WHERE id = ?', [$id]);
        $r = Eventos::cancelar($id, 'Pedido cancelado pelo cliente antes da entrega');
        self::assertTrue($r['ok']);
        self::assertSame(135, $r['cstat']);
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$id]);
        self::assertSame('CANCELADA', $n['status']);
        $ev = DB::one("SELECT * FROM nfes_eventos WHERE nfe_id = ? AND tipo = 'CANCELAMENTO'", [$id]);
        self::assertSame(135, (int) $ev['cstat']);
        self::assertStringContainsString('<procEventoNFe', (string) Arquivos::ler($ev['xml_arquivo']));
        self::assertSame('FATURADO', DB::val('SELECT status FROM vendas WHERE id = ?', [$venda]), 'cancelar a nota não cancela a venda');
        $this->expectException(HttpException::class);
        Eventos::cancelar($id, 'Segunda tentativa de cancelamento da nota');
    }

    public function testCancelamentoForaDoPrazo(): void
    {
        $id = $this->autorizada();
        DB::update('nfes', ['autorizada_em' => date('Y-m-d H:i:s', time() - 25 * 3600)], 'id = ?', [$id]);
        self::assertSame(0, Eventos::horasParaCancelar(DB::one('SELECT * FROM nfes WHERE id = ?', [$id])));
        $this->expectException(HttpException::class);
        Eventos::cancelar($id, 'Pedido cancelado pelo cliente antes da entrega');
    }

    public function testCartaDeCorrecaoSequencial(): void
    {
        $id = $this->autorizada();
        self::assertTrue(Eventos::cartaCorrecao($id, 'Onde se lê 1 volume, leia-se 2 volumes (caixa de madeira).')['ok']);
        self::assertTrue(Eventos::cartaCorrecao($id, 'Incluir no pedido do cliente o número PC-4471 da ordem de compra.')['ok']);
        self::assertSame(['1', '2'], array_map('strval', DB::col("SELECT sequencia FROM nfes_eventos WHERE nfe_id = ? AND tipo = 'CARTA_CORRECAO' ORDER BY sequencia", [$id])));
        $this->expectException(ValidationException::class);
        Eventos::cartaCorrecao($id, 'curto');
    }

    public function testInutilizacaoDeFaixaEMarcaNotaRejeitada(): void
    {
        self::comCertificado();
        self::setting('fiscal_simulacao_rejeicao', '778');
        $r = Emissor::emitir(self::vendaFaturada(self::cliente(), [[self::item('50.00'), 1_000]]));
        self::assertSame('REJEITADA', $r['status']);
        $num = (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$r['nfe_id']]);

        $inut = Eventos::inutilizar(1, $num, $num + 2, 'Numeração abandonada após rejeição do NCM');
        self::assertTrue($inut['ok']);
        self::assertSame(102, $inut['cstat']);
        self::assertSame('INUTILIZADA', DB::val('SELECT status FROM nfes WHERE id = ?', [$r['nfe_id']]));
        $xml = (string) Arquivos::ler((string) DB::val('SELECT xml_arquivo FROM nfes_inutilizacoes WHERE id = ?', [$inut['id']]));
        self::assertStringContainsString('<procInutNFe', $xml);

        try {
            Eventos::inutilizar(1, $num + 1, $num + 1, 'Tentativa repetida para a mesma faixa');
            self::fail('Inutilizou duas vezes');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('numero_inicial', $e->errors);
        }
    }

    public function testNaoInutilizaNumeroAutorizado(): void
    {
        $id = $this->autorizada();
        $num = (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$id]);
        $this->expectException(ValidationException::class);
        Eventos::inutilizar(1, $num, $num, 'Tentativa de inutilizar nota autorizada');
    }

    public function testXmlDoEventoNoLeiaute(): void
    {
        self::assertNotEmpty(Esquema::validar('<x/>', 'envEventoCancNFe_v1.00.xsd'), 'o XSD do evento é aplicado');
    }
}
