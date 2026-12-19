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

    public function testCartaDeCorrecaoRecusaVedacoesSemConfirmacao(): void
    {
        self::assertSame(['valor ou preço', 'quantidade'], Eventos::vedacoesCce('Corrigir o valor do produto de 26,90 para 25,90 e a quantidade.'));
        self::assertSame(['data de emissão ou de saída'], Eventos::vedacoesCce('A data de saída correta é 12/12.'));
        self::assertSame(['emitente ou destinatário'], Eventos::vedacoesCce('Trocar o destinatário para a filial de Joinville, CNPJ 11.444.777/0001-61.'));
        self::assertSame(['base de cálculo, alíquota ou imposto'], Eventos::vedacoesCce('Alíquota de ICMS informada errada no item 2.'));
        self::assertSame([], Eventos::vedacoesCce('Onde se lê espécie VOLUME, leia-se CAIXA DE MADEIRA; peso bruto 182,500 kg.'));
        self::assertSame([], Eventos::vedacoesCce('Endereço de entrega: Rua das Prensas, 120, galpão 3 — portaria lateral.'));

        $id = $this->autorizada();
        try {
            Eventos::cartaCorrecao($id, 'Corrigir o valor do produto de 26,90 para 25,90 e a quantidade.');
            self::fail('Aceitou CC-e alterando valor e quantidade');
        } catch (ValidationException $e) {
            self::assertStringContainsString('nota complementar', $e->errors['correcao']);
            self::assertArrayHasKey('confirmar_vedacao', $e->errors);
        }
        self::assertSame(0, (int) DB::val("SELECT COUNT(*) FROM nfes_eventos WHERE nfe_id = ? AND tipo = 'CARTA_CORRECAO'", [$id]));
        // Texto que só cita o valor, com confirmação explícita, é registrado.
        self::assertTrue(Eventos::cartaCorrecao($id, 'Informação: o valor do frete foi pago pelo cliente na retirada, sem alteração da nota.', true)['ok']);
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
