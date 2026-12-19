<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Cadastros;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Cadastros\ProdutosCadastro;
use Erp\Platform\Auth;

final class ProdutosCadastroTest extends CadastrosTestCase
{
    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private static function base(string $nome, array $extra = []): array
    {
        return $extra + ['tipo' => 'PRODUTO', 'codigo' => 'PCT-' . strtoupper(bin2hex(random_bytes(3))), 'nome' => $nome, 'unidade' => 'UN',
            'ncm' => '8480.71.00', 'grupo_tributario_id' => '1', 'origem' => '0', 'preco_venda' => '10,00'];
    }

    /** @param array<string,mixed> $in @return array<string,string> */
    private static function erros(array $in, ?int $id = null): array
    {
        try {
            ProdutosCadastro::salvar($id, $in);
        } catch (ValidationException $e) {
            return $e->errors;
        }
        self::fail('Esperava erro de validação.');
    }

    public function testErrosPorCampoIncluindoDadosFiscaisDaNfe(): void
    {
        $e = self::erros(self::base('Pi', ['gtin' => '7891234567890', 'ncm' => '1234', 'grupo_tributario_id' => '', 'origem' => '9']));
        self::assertArrayHasKey('nome', $e);
        self::assertStringContainsString('dígito verificador', $e['gtin']);
        self::assertSame('O NCM tem 8 dígitos (ex.: 8480.71.00).', $e['ncm']);
        self::assertArrayHasKey('grupo_tributario_id', $e);
        self::assertArrayHasKey('origem', $e);

        $st = self::erros(self::base('Item com ST sem CEST', ['grupo_tributario_id' => '4']));
        self::assertArrayHasKey('cest', $st);
        self::assertArrayHasKey('ncm', self::erros(self::base('NCM capítulo zero', ['ncm' => '00000000'])));

        // Serviço dispensa NCM e grupo; NCM informado é descartado.
        $srv = ProdutosCadastro::salvar(null, self::base('Retífica plana hora teste', ['tipo' => 'SERVICO', 'unidade' => 'H', 'ncm' => '', 'grupo_tributario_id' => '']));
        self::assertSame([null, 0], array_values(DB::one('SELECT ncm, controla_estoque FROM produtos WHERE id = ?', [$srv]) ?? []));
    }

    public function testMargemSobreCustoSugerePrecoEUnidadeTributavel(): void
    {
        $id = ProdutosCadastro::salvar(null, self::base('Bucha guia teste margem', ['preco_venda' => '', 'custo_referencia' => '100,00',
            'margem_alvo_percentual' => '40', 'unidade_tributavel' => 'KG', 'fator_tributavel' => '0,35']));
        $p = DB::one('SELECT preco_venda, custo_referencia, margem_alvo_percentual, unidade_tributavel, fator_tributavel FROM produtos WHERE id = ?', [$id]) ?? [];
        self::assertSame(['166.67', '100.0000', '40.0000', 'KG', '0.350000'], array_values($p));

        $calc = ProdutosCadastro::calcularPreco(1_000_000, 400_000, 16_667);
        self::assertSame(16_667, $calc['sugerido']);
        self::assertSame(16_667, $calc['markup']);
    }

    public function testBloqueioOtimistaEAuditoria(): void
    {
        $id = ProdutosCadastro::salvar(null, self::base('Placa porta-molde teste'));
        ProdutosCadastro::salvar($id, self::base('Placa porta-molde teste v2', ['codigo' => (string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id])]), 1);
        try {
            ProdutosCadastro::salvar($id, self::base('Edição atrasada'), 1);
            self::fail('Esperava conflito de versão.');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame('Placa porta-molde teste v2', DB::val('SELECT nome FROM produtos WHERE id = ?', [$id]));
        self::assertGreaterThanOrEqual(2, (int) DB::val("SELECT COUNT(*) FROM audit_logs WHERE tabela = 'produtos' AND registro_id = ?", [(string) $id]));
    }

    public function testSemPermissaoDeCustosOCustoSalvoEhPreservado(): void
    {
        $id = ProdutosCadastro::salvar(null, self::base('Extrator custo preservado', ['custo_referencia' => '55,00']));
        $codigo = (string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id]);
        Auth::actingAs(self::usuario('ESTOQUISTA'));
        ProdutosCadastro::salvar($id, self::base('Extrator custo preservado', ['codigo' => $codigo, 'custo_referencia' => '1,00', 'preco_venda' => '90,00']));
        self::assertSame(['55.0000', '90.00'], array_values(DB::one('SELECT custo_referencia, preco_venda FROM produtos WHERE id = ?', [$id]) ?? []));
    }

    public function testFornecedoresSincronizamEValidamPorLinha(): void
    {
        $f1 = self::parceiro(false, true);
        $f2 = self::parceiro(false, true);
        $cli = self::parceiro(true, false);
        $id = ProdutosCadastro::salvar(null, self::base('Mola de retorno teste', ['_fornecedores' => '1', 'fornecedores' => [
            ['parceiro_id' => (string) $f1, 'codigo_fornecedor' => 'ML-10', 'prazo_entrega_dias' => '7'],
            ['parceiro_id' => (string) $f2, 'codigo_fornecedor' => 'X9'],
        ]]));
        self::assertSame(2, (int) DB::val('SELECT COUNT(*) FROM produtos_fornecedores WHERE produto_id = ?', [$id]));

        $codigo = (string) DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id]);
        $e = self::erros(self::base('Mola de retorno teste', ['codigo' => $codigo, '_fornecedores' => '1', 'fornecedores' => [
            ['parceiro_id' => (string) $f1], ['parceiro_id' => (string) $cli], ['parceiro_id' => (string) $f1],
        ]]), $id);
        self::assertArrayHasKey('fornecedores.1', $e);
        self::assertArrayHasKey('fornecedores.2', $e);

        ProdutosCadastro::salvar($id, self::base('Mola de retorno teste', ['codigo' => $codigo, '_fornecedores' => '1', 'fornecedores' => [
            ['parceiro_id' => (string) $f2, 'codigo_fornecedor' => 'X9-B', 'prazo_entrega_dias' => '15'],
        ]]));
        self::assertSame([[$f2, 'X9-B', 15]], array_map('array_values', DB::all('SELECT parceiro_id, codigo_fornecedor, prazo_entrega_dias FROM produtos_fornecedores WHERE produto_id = ?', [$id])));
    }

    public function testPromocaoECodigoSugeridoPelaSerie(): void
    {
        $e = self::erros(self::base('Promoção inválida', ['preco_promocional' => '12,00', 'promocao_inicio' => '2026-12-20', 'promocao_fim' => '2026-12-10']));
        self::assertArrayHasKey('preco_promocional', $e);
        self::assertArrayHasKey('promocao_fim', $e);

        $cat = DB::insert('categorias_produto', ['nome' => 'Série teste ' . bin2hex(random_bytes(2))]);
        $pre = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ'), 0, 4));
        self::novoProduto('Base série', ['codigo' => "$pre-041", 'categoria_id' => $cat, 'ncm' => '84807100', 'grupo_tributario_id' => 1]);
        $s = ProdutosCadastro::sugestoes($cat);
        self::assertSame(["$pre-042", '84807100', 1], [$s['codigo'], $s['ncm'], $s['grupo_tributario_id']]);
        $id = ProdutosCadastro::salvar(null, self::base('Sem código informado', ['codigo' => '', 'categoria_id' => (string) $cat]));
        self::assertSame("$pre-042", DB::val('SELECT codigo FROM produtos WHERE id = ?', [$id]));
    }
}
