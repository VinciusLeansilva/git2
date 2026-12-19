<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Suprimentos;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Estoque;
use Erp\Domain\ImportadorNfe;
use Erp\Platform\Empresa;
use Erp\Tests\Integration\ErpTestCase;

final class ImportadorNfeTest extends ErpTestCase
{
    private static int $nota = 7000;
    private ?string $cnpjAnterior = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cnpjAnterior = DB::val('SELECT cnpj FROM empresas_unidades WHERE id = ?', [Empresa::id()]);
        DB::run('UPDATE empresas_unidades SET cnpj = ? WHERE id = ?', [NfeFornecedorFixture::DESTINATARIO, Empresa::id()]);
    }

    protected function tearDown(): void
    {
        DB::run('UPDATE empresas_unidades SET cnpj = ? WHERE id = ?', [$this->cnpjAnterior, Empresa::id()]);
    }

    /** Produto de aço por kg, NCM 7224, com o grau "P20" no nome (alvo do vínculo pelo NCM). */
    private static function acoP20(): int
    {
        $id = self::produto('0.00', '0.00');
        DB::run("UPDATE produtos SET unidade = 'KG', ncm = '72249000', nome = CONCAT('Aço P20 bloco teste ', id) WHERE id = ?", [$id]);
        return $id;
    }

    public function testFixtureDoRepositorioEValida(): void
    {
        $nota = ImportadorNfe::ler((string) file_get_contents(__DIR__ . '/fixtures/nfe-aco-fornecedor.xml'));
        self::assertSame(44, strlen($nota['chave']));
        self::assertSame(464_404, $nota['totais']['produtos']);
        self::assertSame(479_404, $nota['totais']['nota']);
        self::assertSame(1_130_400, $nota['itens'][0]['qtrib'], 'qTrib em 4 casas, sem float');
    }

    public function testImportaAcoVinculaPorNcmCriaProdutoNovoEAprendeOVinculo(): void
    {
        $p20 = self::acoP20();
        DB::run("DELETE FROM parceiros WHERE documento = ?", [NfeFornecedorFixture::EMITENTE_ACO]);
        $xml = NfeFornecedorFixture::aco(numero: ++self::$nota, data: date('Y-m-d'));
        $r = ImportadorNfe::registrar($xml);
        $conf = ImportadorNfe::conferencia($r['id']);
        self::assertNull($conf['fornecedor'], 'fornecedor ainda não cadastrado');
        $s0 = $conf['nota']['itens'][0]['sugestao'];
        self::assertSame($p20, (int) $s0['produto']['id']);
        self::assertSame('ncm', $s0['como']);
        self::assertSame('trib', $s0['base'], 'vendido por peça, estoque em kg: usa a quantidade tributável');

        $codigo = 'MAT-T' . self::$nota;
        $compraId = ImportadorNfe::confirmar($r['id'], ['itens' => [
            ['produto_id' => $p20, 'base' => 'trib', 'fator' => '1'],
            ['novo' => 1, 'novo_codigo' => $codigo, 'novo_nome' => 'Aço H13 redondo 120 mm (kg)', 'novo_unidade' => 'KG', 'base' => 'com', 'fator' => '1'],
        ]]);

        $c = DB::one('SELECT * FROM compras WHERE id = ?', [$compraId]);
        self::assertSame('RECEBIDO', $c['status']);
        self::assertSame('4794.04', $c['total'], 'total da compra = vNF');
        self::assertSame(NfeFornecedorFixture::chave($xml), $c['nfe_chave']);
        $dep = Estoque::depositoPadrao();
        self::assertSame(113_040, Estoque::saldo($p20, $dep)['quantidade'], '113,040 kg do bloco');
        $h13 = (int) DB::val('SELECT id FROM produtos WHERE codigo = ?', [$codigo]);
        self::assertSame(45_238, Estoque::saldo($h13, $dep)['quantidade']);
        // Custo de entrada do P20: (2450,00 + frete rateado pelo valor 150,00 × 2450/4644,04 = 79,13) ÷ 113,04 = 22,3738.
        self::assertSame(223_738, Estoque::saldo($p20, $dep)['custo_medio']);
        $titulos = DB::col('SELECT valor_total FROM lancamentos l JOIN compras_parcelas cp ON cp.lancamento_id = l.id WHERE cp.compra_id = ? ORDER BY cp.numero', [$compraId]);
        self::assertSame(['2397.02', '2397.02'], $titulos, 'duplicatas viram títulos a pagar');
        self::assertSame('IMPORTADA', DB::val('SELECT status FROM nfe_importacoes WHERE id = ?', [$r['id']]));

        // O vínculo foi aprendido: a próxima nota do mesmo fornecedor já vem vinculada.
        $r2 = ImportadorNfe::registrar(NfeFornecedorFixture::aco(numero: ++self::$nota, data: date('Y-m-d')));
        $itens = ImportadorNfe::conferencia($r2['id'])['nota']['itens'];
        self::assertSame('aprendido', $itens[0]['sugestao']['como']);
        self::assertSame('trib', $itens[0]['sugestao']['base']);
        self::assertSame($h13, (int) $itens[1]['sugestao']['produto']['id']);
    }

    public function testReimportarAMesmaNotaERecusado(): void
    {
        $xml = NfeFornecedorFixture::aco(numero: ++self::$nota, data: date('Y-m-d'));
        ImportadorNfe::registrar($xml);
        try {
            ImportadorNfe::registrar($xml);
            self::fail('duplicidade deveria ser recusada');
        } catch (ValidationException $e) {
            self::assertStringContainsString('aguarda conferência', $e->errors['arquivo']);
        }
    }

    public function testXmlComDoctypeOuEntidadeExternaERecusado(): void
    {
        $xml = NfeFornecedorFixture::aco(numero: ++self::$nota);
        $mau = str_replace('<?xml version="1.0" encoding="UTF-8"?>', '<?xml version="1.0"?><!DOCTYPE nfeProc [<!ENTITY x SYSTEM "file:///etc/passwd">]>', $xml);
        $mau = str_replace('<xNome>ACOS', '<xNome>&x;ACOS', $mau);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('DOCTYPE');
        ImportadorNfe::ler($mau);
    }

    public function testConteudoAlteradoDepoisDeAssinadoERecusado(): void
    {
        $xml = str_replace('<vProd>2450.00</vProd>', '<vProd>245.00</vProd>', NfeFornecedorFixture::aco(numero: ++self::$nota));
        $this->expectExceptionMessage('Assinatura digital inválida');
        ImportadorNfe::ler($xml);
    }

    public function testSemProtocoloOuDeOutroDestinatarioERecusado(): void
    {
        $xml = NfeFornecedorFixture::aco(numero: ++self::$nota);
        $semProt = (string) preg_replace('#<protNFe.*</protNFe>#s', '', $xml);
        try {
            ImportadorNfe::ler($semProt);
            self::fail('sem protocolo');
        } catch (ValidationException $e) {
            self::assertStringContainsString('protocolo', $e->errors['arquivo']);
        }
        $this->expectExceptionMessage('outro destinatário');
        ImportadorNfe::registrar(NfeFornecedorFixture::aco('33000167000101', ++self::$nota));
    }

    public function testNotaDeTratamentoTermicoViraDespesaSemEstoque(): void
    {
        $srv = self::produto('0.00', '0.00', false, 'SERVICO');
        DB::run("UPDATE produtos SET unidade = 'KG' WHERE id = ?", [$srv]);
        $r = ImportadorNfe::registrar(NfeFornecedorFixture::tratamento(numero: ++self::$nota, data: date('Y-m-d')));
        try {
            ImportadorNfe::confirmar($r['id'], ['itens' => [['produto_id' => $srv, 'base' => 'com', 'fator' => '1']]]);
            self::fail('sem conta');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('plano_conta_id', $e->errors);
        }
        $antes = self::dre();
        $compraId = ImportadorNfe::confirmar($r['id'], ['plano_conta_id' => self::pc('5.3.4'), 'itens' => [['produto_id' => $srv, 'base' => 'com', 'fator' => '1']]]);
        self::assertSame(0, (int) DB::val("SELECT COUNT(*) FROM estoque_movimentos WHERE origem = 'COMPRA' AND origem_id = ?", [$compraId]));
        self::assertSame(-63_900, self::delta($antes, self::dre())['lucro_liquido'] ?? 0, 'R$ 639,00 de despesa no resultado');
    }

    public function testDescartarExigeMotivoEPermiteReenviar(): void
    {
        $xml = NfeFornecedorFixture::aco(numero: ++self::$nota);
        $r = ImportadorNfe::registrar($xml);
        try {
            ImportadorNfe::descartar($r['id'], 'curto');
            self::fail('motivo curto');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motivo', $e->errors);
        }
        ImportadorNfe::descartar($r['id'], 'Nota cancelada pelo fornecedor, vai emitir outra');
        self::assertSame('DESCARTADA', DB::val('SELECT status FROM nfe_importacoes WHERE id = ?', [$r['id']]));
        self::assertSame($r['id'], ImportadorNfe::registrar($xml)['id'], 'nota descartada pode voltar para a fila');
    }
}
