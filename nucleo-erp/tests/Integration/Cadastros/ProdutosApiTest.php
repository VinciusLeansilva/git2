<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Cadastros;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Estoque;
use Erp\Domain\Produtos;
use Erp\Platform\Auth;

/** Contrato GET /api/produtos e /api/produtos/codigo/{codigo} (usado por vendas, PDV, compras, estoque, CRM e produção). */
final class ProdutosApiTest extends CadastrosTestCase
{
    private const CHAVES = ['id', 'label', 'sub', 'right', 'codigo', 'ean', 'unidade', 'fracionavel', 'tipo', 'preco', 'preco_base', 'promocao', 'custo_medio', 'estoque', 'controla_estoque'];

    public function testAchaComVariasPalavrasEmQualquerOrdem(): void
    {
        $alvo = self::novoProduto('Furadeira de impacto 650 W');
        $outra = self::novoProduto('Furadeira de impacto 800 W');

        $itens = Produtos::buscar('furadeira 650');
        self::assertSame($alvo, $itens[0]['id'] ?? null);
        self::assertNotContains($outra, array_column($itens, 'id'), 'todas as palavras precisam aparecer');
        self::assertSame($alvo, Produtos::buscar('650 IMPACTO')[0]['id'] ?? null, 'ordem e caixa não importam');
    }

    public function testBuscaIgnoraAcentosEOrdenaPorRelevancia(): void
    {
        $servico = self::novoProduto('Eletroerosão a fio hora CADX', ['tipo' => 'SERVICO', 'unidade' => 'H', 'controla_estoque' => 0]);
        self::assertContains($servico, array_column(Produtos::buscar('eletroerosao cadx'), 'id'));

        $codigo = 'RLV-' . bin2hex(random_bytes(3));
        $exato = self::novoProduto('Bucha-guia de teste de relevância', ['codigo' => $codigo]);
        $parecido = self::novoProduto('Bucha-guia ' . $codigo . ' citada na descrição');
        $itens = Produtos::buscar($codigo);
        self::assertSame([$exato, $parecido], array_slice(array_column($itens, 'id'), 0, 2), 'código exato vem primeiro');
    }

    public function testFormatoDoContrato(): void
    {
        $ean = self::gtin('789' . random_int(100000000, 999999999));
        $id = self::novoProduto('Coluna-guia formato do contrato', ['gtin' => $ean, 'preco_venda' => '96.90', 'custo_referencia' => '52.5900']);
        Estoque::movimentar($id, self::deposito(), 12_500, 'ENTRADA', 525_900);

        $item = Produtos::buscar('coluna-guia formato')[0];
        foreach (self::CHAVES as $k) {
            self::assertArrayHasKey($k, $item);
        }
        self::assertSame($id, $item['id']);
        self::assertSame('Coluna-guia formato do contrato', $item['label']);
        self::assertSame($ean, $item['ean']);
        self::assertSame('UN', $item['unidade']);
        self::assertFalse($item['fracionavel']);
        self::assertSame('PRODUTO', $item['tipo']);
        self::assertSame(9_690, $item['preco']);
        self::assertSame(9_690, $item['preco_base']);
        self::assertFalse($item['promocao']);
        self::assertSame(525_900, $item['custo_medio'], 'escala 4');
        self::assertSame(12_500, $item['estoque'], 'milésimos');
        self::assertTrue($item['controla_estoque']);
        self::assertStringContainsString('EAN ' . $ean, $item['sub']);
        self::assertStringContainsString('Estoque 12,5', $item['sub']);
        self::assertSame('R$ 96,90', $item['right']);
        self::assertSame(self::deposito(), $item['deposito_id']);

        $json = json_decode((string) json_encode(['items' => [$item]]), true);
        self::assertIsInt($json['items'][0]['preco'], 'sem float no JSON');
    }

    public function testPorCodigoAchaPorCodigoEPorEanComOuSemZerosAEsquerda(): void
    {
        $ean = self::gtin('789' . random_int(100000000, 999999999));
        $id = self::novoProduto('Pino extrator leitor de código', ['gtin' => $ean]);
        $codigo = (string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id]);

        self::assertSame($id, Produtos::porCodigo($codigo)['id'] ?? null);
        self::assertSame($id, Produtos::porCodigo(strtolower($codigo))['id'] ?? null);
        self::assertSame($id, Produtos::porCodigo($ean)['id'] ?? null);
        self::assertSame($id, Produtos::porCodigo('0' . $ean)['id'] ?? null, 'GTIN-14 lido pelo leitor');
        self::assertNull(Produtos::porCodigo(substr($ean, 0, -1)), 'EAN incompleto não acha');
        self::assertNull(Produtos::porCodigo(''));
    }

    public function testSomenteAtivos(): void
    {
        $id = self::novoProduto('Molde inativo de teste QWX');
        DB::update('produtos', ['ativo' => 0, 'motivo_inativacao' => 'Produto descontinuado no teste'], 'id = ?', [$id]);
        $codigo = (string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id]);

        self::assertSame([], Produtos::buscar('molde inativo qwx'));
        self::assertNull(Produtos::porCodigo($codigo));
    }

    public function testCustoSoComPermissaoDeVerCustos(): void
    {
        $id = self::novoProduto('Fresa toroidal permissão de custo');
        self::assertNotNull(Produtos::buscar('fresa toroidal permissão')[0]['custo_medio']);

        Auth::actingAs(self::usuario('VENDEDOR'));
        $item = Produtos::buscar('fresa toroidal permissão')[0];
        self::assertSame($id, $item['id']);
        self::assertNull($item['custo_medio']);
        self::assertNull($item['ultimo_custo']);
    }

    public function testPromocaoValeSoDentroDaVigencia(): void
    {
        $ini = date('Y-m-d', strtotime('+5 days'));
        $fim = date('Y-m-d', strtotime('+10 days'));
        self::novoProduto('Mola para molde promoção vigente', ['preco_venda' => '100.00', 'preco_promocional' => '80.00', 'promocao_inicio' => $ini, 'promocao_fim' => $fim]);

        $antes = Produtos::buscar('mola promoção vigente')[0];
        self::assertSame([10_000, 10_000, false], [$antes['preco'], $antes['preco_base'], $antes['promocao']]);

        $durante = Produtos::buscar('mola promoção vigente', ['data' => date('Y-m-d', strtotime('+7 days'))])[0];
        self::assertSame([8_000, 10_000, true], [$durante['preco'], $durante['preco_base'], $durante['promocao']]);
        self::assertSame('R$ 80,00 · promoção', $durante['right']);

        $ultimoDia = Produtos::buscar('mola promoção vigente', ['data' => $fim])[0];
        self::assertSame(8_000, $ultimoDia['preco'], 'o último dia ainda vale');

        $depois = Produtos::buscar('mola promoção vigente', ['data' => date('Y-m-d', strtotime('+11 days'))])[0];
        self::assertSame([10_000, false], [$depois['preco'], $depois['promocao']]);
    }

    public function testTabelaDePrecoPercentualPrecoFixoEInativa(): void
    {
        $a = self::novoProduto('Anel de centragem tabela A', ['preco_venda' => '100.00']);
        $b = self::novoProduto('Anel de centragem tabela B', ['preco_venda' => '100.00', 'preco_promocional' => '70.00']);
        $tabela = DB::insert('tabelas_preco', ['nome' => 'Indústria parceira (teste)', 'ajuste_percentual' => '-10.0000']);
        DB::insert('tabelas_preco_itens', ['tabela_id' => $tabela, 'produto_id' => $b, 'preco' => '85.00']);

        $itens = array_column(Produtos::buscar('anel centragem tabela', ['tabela_id' => (string) $tabela]), null, 'id');
        self::assertSame(9_000, $itens[$a]['preco'], '10% abaixo do preço de venda');
        self::assertSame(10_000, $itens[$a]['preco_base']);
        self::assertSame([8_500, false], [$itens[$b]['preco'], $itens[$b]['promocao']], 'preço fixo da tabela prevalece sobre a promoção');

        DB::update('tabelas_preco', ['ativo' => 0], 'id = ?', [$tabela]);
        $inativa = array_column(Produtos::buscar('anel centragem tabela', ['tabela_id' => $tabela]), null, 'id');
        self::assertSame([10_000, 7_000], [$inativa[$a]['preco'], $inativa[$b]['preco']], 'tabela inativa: preço padrão (com promoção)');

        $this->expectException(ValidationException::class);
        Produtos::buscar('anel', ['tabela_id' => 999_999]);
    }

    public function testEstoqueNoDepositoInformadoEDaEmpresaAtiva(): void
    {
        $id = self::novoProduto('Bloco de aço P20 depósito');
        $deposito = DB::insert('depositos', ['empresa_id' => self::$empresa, 'nome' => 'Almoxarifado de teste ' . $id]);
        Estoque::movimentar($id, $deposito, 5_000, 'ENTRADA', 1_000_000);

        $noDeposito = Produtos::buscar('bloco p20 depósito', ['deposito_id' => $deposito])[0];
        self::assertSame([5_000, 5_000, $deposito], [$noDeposito['estoque'], $noDeposito['disponivel'], $noDeposito['deposito_id']]);
        $noPadrao = Produtos::buscar('bloco p20 depósito')[0];
        self::assertSame(0, $noPadrao['estoque']);
        self::assertStringContainsString('Sem estoque', $noPadrao['sub']);

        $filial = DB::insert('empresas_unidades', ['tipo' => 'FILIAL', 'parent_id' => self::$empresa, 'nome' => 'Filial de teste ' . $id]);
        $outro = DB::insert('depositos', ['empresa_id' => $filial, 'nome' => 'Depósito da filial']);
        try {
            Produtos::buscar('bloco', ['deposito_id' => $outro]);
            self::fail('Depósito de outra empresa não pode ser consultado.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('deposito_id', $e->errors);
        }
    }

    public function testLimitePadraoEMaximo(): void
    {
        $palavra = 'Zircon' . bin2hex(random_bytes(3));
        for ($i = 1; $i <= 18; $i++) {
            self::novoProduto("Inserto $palavra número $i");
        }
        self::assertCount(Produtos::LIMITE_PADRAO, Produtos::buscar($palavra));
        self::assertCount(18, Produtos::buscar($palavra, ['limit' => '500']));
        self::assertCount(3, Produtos::buscar($palavra, ['limit' => 3]));
    }

    public function testFracionavelSegueUnidadeOuProduto(): void
    {
        self::novoProduto('Aço H13 fracionável A', ['unidade' => 'KG']);
        self::novoProduto('Aço H13 fracionável B', ['unidade' => 'UN', 'fracionavel' => 1]);
        self::novoProduto('Aço H13 fracionável C', ['unidade' => 'KG', 'fracionavel' => 0]);

        $f = array_column(Produtos::buscar('aço h13 fracionável'), 'fracionavel', 'label');
        self::assertSame(['Aço H13 fracionável A' => true, 'Aço H13 fracionável B' => true, 'Aço H13 fracionável C' => false], $f);
    }

    public function testServicoESobEncomendaNaoControlamEstoque(): void
    {
        self::novoProduto('Try-out de molde hora QZT', ['tipo' => 'SERVICO', 'unidade' => 'H', 'controla_estoque' => 1]);
        self::novoProduto('Estampo progressivo QZT', ['controla_estoque' => 0, 'preco_venda' => '36000.00']);

        $itens = array_column(Produtos::buscar('qzt'), null, 'tipo');
        self::assertFalse($itens['SERVICO']['controla_estoque'], 'serviço nunca controla estoque');
        self::assertStringContainsString('Serviço', $itens['SERVICO']['sub']);
        self::assertTrue($itens['PRODUTO']['sob_encomenda']);
        self::assertStringContainsString('Sob encomenda', $itens['PRODUTO']['sub']);
        self::assertSame(['SERVICO'], array_column(Produtos::buscar('qzt', ['tipo' => 'servico']), 'tipo'));
    }

    public function testFornecedorEIdsNaOrdemPedida(): void
    {
        $a = self::novoProduto('Macho máquina fornecedor A');
        $b = self::novoProduto('Macho máquina fornecedor B');
        $forn = self::parceiro(false, true);
        DB::insert('produtos_fornecedores', ['produto_id' => $a, 'parceiro_id' => $forn, 'codigo_fornecedor' => 'MM-8125', 'ultimo_custo' => '43.3872', 'prazo_entrega_dias' => 7]);

        $itens = Produtos::buscar('', ['ids' => "$b,$a", 'fornecedor_id' => $forn]);
        self::assertSame([$b, $a], array_column($itens, 'id'));
        self::assertNull($itens[0]['fornecedor']);
        self::assertSame(['codigo' => 'MM-8125', 'unidade' => null, 'fator_conversao' => 10_000, 'ultimo_custo' => 433_872, 'prazo_entrega_dias' => 7], $itens[1]['fornecedor']);
    }

    public function testDigitoVerificadorDoGtin(): void
    {
        self::assertTrue(Produtos::gtinValido('4006381333931'));
        self::assertTrue(Produtos::gtinValido('96385074'));
        self::assertTrue(Produtos::gtinValido(self::gtin('0789100031550')));
        self::assertFalse(Produtos::gtinValido('4006381333932'));
        self::assertFalse(Produtos::gtinValido('12345'));
        self::assertFalse(Produtos::gtinValido('40063813339A1'));
    }

    public function testItemTrazDadosFiscaisParaANfe(): void
    {
        $id = self::novoProduto('Bloco de aço fiscal CADF', ['ncm' => '72249000', 'origem' => 1, 'grupo_tributario_id' => 2,
            'unidade_tributavel' => 'KG', 'fator_tributavel' => '2.500000']);
        $codigo = (string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id]);
        $f = Produtos::porCodigo($codigo)['fiscal'] ?? null;
        self::assertSame(['72249000', 1, 2, '5102', '6102', 'KG', 2_500_000], [$f['ncm'], $f['origem'], $f['grupo_tributario_id'],
            $f['cfop_interno'], $f['cfop_interestadual'], $f['unidade_tributavel'], $f['fator_tributavel']]);
        $outro = Produtos::porCodigo((string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [self::novoProduto('Sem unidade tributável CADF')]));
        self::assertSame(['UN', 1_000_000], [$outro['fiscal']['unidade_tributavel'] ?? null, $outro['fiscal']['fator_tributavel'] ?? null]);
    }
}
