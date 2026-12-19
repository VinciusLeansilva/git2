<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Cadastros;

use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Cadastros\ProdutosImportacao;
use Erp\Platform\Auth;

/** Importação de produtos por CSV: prévia com erros por linha e gravação só das linhas válidas. */
final class ProdutosImportacaoTest extends CadastrosTestCase
{
    /** @param list<list<string>> $linhas */
    private static function csv(array $cabecalho, array $linhas): string
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, Csv::toString($cabecalho, $linhas));
        return $f;
    }

    public function testTresLinhasComUmaInvalidaCriaDuasERelataALinha(): void
    {
        $s = bin2hex(random_bytes(3));
        $ean = self::gtin('789' . random_int(100000000, 999999999));
        $f = self::csv(['Tipo', 'Código', 'Descrição', 'EAN', 'Unidade', 'Preço de venda', 'Controla estoque', 'Estoque mínimo', 'NCM', 'Grupo tributário'], [
            ['Produto', "IMP-A-$s", "Extrator importado $s", $ean, 'UN', '26,90', 'Sim', '60', '8480.71.00', '2'],
            ['Serviço', "IMP-B-$s", "Retífica importada $s", '', 'H', '160,00', '', '', '', ''],
            ['Produto', "IMP-C-$s", "Bucha com EAN errado $s", '7891234567890', 'UN', '10', 'Sim', '', '84807100', '2'],
        ]);

        $a = ProdutosImportacao::analisar($f);
        self::assertSame([2, 1], [$a['validas'], $a['invalidas']]);
        $erro = array_values(array_filter($a['linhas'], static fn ($l) => $l['erros']))[0];
        self::assertSame(4, $erro['linha'], 'linha da planilha (1 = cabeçalho)');
        self::assertArrayHasKey('EAN', $erro['erros']);
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM produtos WHERE nome LIKE ?', ["%$s"]), 'a prévia não grava');

        $r = ProdutosImportacao::importar($f, 'catalogo.csv');
        self::assertCount(2, $r['criados']);
        self::assertSame([4], array_column($r['recusadas'], 'linha'));
        $p = DB::one('SELECT * FROM produtos WHERE codigo = ?', ["IMP-A-$s"]);
        self::assertSame([$ean, '26.90', '60.000', 1], [$p['gtin'], $p['preco_venda'], $p['estoque_minimo'], (int) $p['controla_estoque']]);
        self::assertSame(['SERVICO', 0], array_values(DB::one('SELECT tipo, controla_estoque FROM produtos WHERE codigo = ?', ["IMP-B-$s"]) ?? []));
        self::assertSame('Importado da planilha "catalogo.csv" (linha 2)', DB::val("SELECT motivo FROM audit_logs WHERE tabela = 'produtos' AND registro_id = ? AND acao = 'CRIAR'", [(string) $p['id']]));
        self::assertSame([['4', strtoupper("IMP-C-$s"), "Bucha com EAN errado $s", 'EAN: EAN inválido: o dígito verificador não confere. Confira o número do código de barras.']], ProdutosImportacao::relatorio($r['recusadas']));
    }

    public function testModeloTemLinhasDeExemploQueNaoEntram(): void
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, ProdutosImportacao::modelo());
        $a = ProdutosImportacao::analisar($f);
        self::assertSame([0, 2], [$a['validas'], $a['invalidas']]);
        self::assertStringContainsString('exemplo', $a['linhas'][0]['erros']['Código']);
    }

    public function testCodigoVazioSegueASerieDaCategoriaECategoriaPorNome(): void
    {
        $s = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ'), 0, 4));
        $cat = DB::insert('categorias_produto', ['nome' => "Categoria importação $s"]);
        self::novoProduto("Base da série $s", ['codigo' => "$s-007", 'categoria_id' => $cat]);
        $f = self::csv(['Descrição', 'Categoria', 'Preço', 'NCM', 'Grupo'], [["Peça A $s", "categoria importacao $s", '10', '84807100', '1'], ["Peça B $s", "Categoria importação $s", '11', '84807100', '1'], ["Peça C $s", 'Categoria inexistente', '12', '84807100', '1']]);

        $a = ProdutosImportacao::analisar($f);
        self::assertSame(["$s-008", "$s-009"], [$a['linhas'][0]['codigo'], $a['linhas'][1]['codigo']]);
        self::assertSame([], $a['linhas'][0]['erros']);
        self::assertArrayHasKey('Categoria', $a['linhas'][2]['erros']);
        ProdutosImportacao::importar($f, 'serie.csv');
        self::assertSame($cat, (int) DB::val('SELECT categoria_id FROM produtos WHERE codigo = ?', ["$s-009"]));
    }

    public function testRepetidosNaPlanilhaEColunaObrigatoria(): void
    {
        $s = bin2hex(random_bytes(3));
        $a = ProdutosImportacao::analisar(self::csv(['Código', 'Descrição'], [["REP-$s", "Primeira $s"], ["rep-$s", "Segunda $s"]]));
        self::assertSame('Código repetido na linha 2 da planilha.', $a['linhas'][1]['erros']['Código']);

        $this->expectException(ValidationException::class);
        ProdutosImportacao::analisar(self::csv(['Código', 'Preço'], [["X-$s", '10']]));
    }

    public function testSemPermissaoDeCustosAsColunasDeCustoSaoIgnoradas(): void
    {
        $s = bin2hex(random_bytes(3));
        Auth::actingAs(self::usuario('ESTOQUISTA'));
        $f = self::csv(['Código', 'Descrição', 'Custo', 'Margem desejada (%)', 'Preço de venda', 'NCM', 'Grupo tributário'], [["CST-$s", "Sem custo $s", '100,00', '40', '200,00', '73269090', '2']]);
        $a = ProdutosImportacao::analisar($f);
        self::assertTrue($a['sem_custos']);
        ProdutosImportacao::importar($f, 'custos.csv');
        self::assertSame(['0.0000', null, '200.00'], array_values(DB::one('SELECT custo_referencia, margem_alvo_percentual, preco_venda FROM produtos WHERE codigo = ?', ["CST-$s"]) ?? []));
    }

    public function testDadosFiscaisDaNfeSaoExigidosNaImportacao(): void
    {
        $s = bin2hex(random_bytes(3));
        $a = ProdutosImportacao::analisar(self::csv(['Código', 'Descrição', 'NCM', 'Grupo tributário', 'CEST', 'Unidade', 'Unidade tributável', 'Fator tributável'], [
            ["F1-$s", "Sem NCM $s", '', '2', '', 'UN', '', ''],
            ["F2-$s", "NCM curto $s", '8480', '2', '', 'UN', '', ''],
            ["F3-$s", "ST sem CEST $s", '84807100', '4', '', 'UN', '', ''],
            ["F4-$s", "Barra em KG $s", '72249000', '2', '', 'UN', 'KG', '2,5'],
            ["F5-$s", "Fator ausente $s", '72249000', '2', '', 'UN', 'KG', ''],
        ]));
        $l = $a['linhas'];
        self::assertStringContainsString('NF-e', $l[0]['erros']['NCM']);
        self::assertSame('O NCM tem 8 dígitos (ex.: 8480.71.00).', $l[1]['erros']['NCM']);
        self::assertArrayHasKey('CEST', $l[2]['erros']);
        self::assertSame([], $l[3]['erros']);
        self::assertArrayHasKey('Fator tributável', $l[4]['erros']);
        ProdutosImportacao::importar(self::csv(['Código', 'Descrição', 'NCM', 'Grupo tributário', 'Unidade', 'Unidade tributável', 'Fator tributável'], [["F4-$s", "Barra em KG $s", '72249000', '2', 'UN', 'KG', '2,5']]), 'fiscal.csv');
        self::assertSame(['KG', '2.500000'], array_values(DB::one('SELECT unidade_tributavel, fator_tributavel FROM produtos WHERE codigo = ?', [strtoupper("F4-$s")]) ?? []));
    }
}
