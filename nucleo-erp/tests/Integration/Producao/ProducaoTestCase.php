<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Producao;

use Erp\Core\DB;
use Erp\Domain\Producao\Recursos;
use Erp\Platform\Empresa;
use Erp\Tests\Integration\ErpTestCase;

/** Base dos testes da produção: centros, recursos, colaboradores e insumos de teste. */
abstract class ProducaoTestCase extends ErpTestCase
{
    private static int $n = 0;

    protected static function centroProdutivo(): int
    {
        $n = ++self::$n;
        return DB::insert('centros_custo', [
            'empresa_id' => Empresa::raiz(self::$empresa), 'parent_id' => self::cc('3'), 'codigo' => 'TP' . uniqid(), 'nome' => 'Centro de teste ' . $n, 'analitico' => 1,
        ]);
    }

    protected static function recurso(string $custoHora = '180.00', ?int $cc = null, string $tipo = 'MAQUINA', int $capacidade = 480): int
    {
        $n = ++self::$n;
        $id = Recursos::salvar(null, [
            'codigo' => 'R' . $n . strtoupper(substr(uniqid(), -5)), 'nome' => 'Recurso de teste ' . $n, 'tipo' => $tipo,
            'centro_custo_id' => $cc ?? self::cc('3.2'), 'capacidade_min_dia' => $capacidade, 'dias_trabalho' => ['1', '2', '3', '4', '5'],
            'custo_hora' => $custoHora,
        ]);
        return $id;
    }

    protected static function colaborador(): int
    {
        $n = ++self::$n;
        return DB::insert('colaboradores', ['empresa_id' => Empresa::raiz(self::$empresa), 'nome' => 'Operador de teste ' . $n, 'centro_custo_id' => self::cc('3.2')]);
    }

    /** Material com saldo no depósito padrão. @return int id do produto */
    protected static function material(string $custoUnit = '20.00', string $qtd = '100.000', string $prefixo = 'MAT'): int
    {
        $id = self::produto('0.00', $custoUnit);
        $n = ++self::$n;
        DB::update('produtos', ['codigo' => $prefixo . '-T' . $n . substr(uniqid(), -4), 'unidade' => 'KG'], 'id = ?', [$id]);
        \Erp\Domain\Estoque::movimentar($id, self::deposito(), \Erp\Support\Dec::milli($qtd), 'ENTRADA', \Erp\Support\Dec::e4($custoUnit));
        return $id;
    }

    /** Produto sob encomenda (não controla estoque). */
    protected static function produtoMolde(): int
    {
        $id = self::produto('50000.00', '0.00', false);
        DB::update('produtos', ['codigo' => 'MLD-T' . substr(uniqid(), -6)], 'id = ?', [$id]);
        return $id;
    }

    /** @return array{0:int,1:int} [venda_id, item_id] */
    protected static function pedido(string $status = 'APROVADO', string $total = '50000.00'): array
    {
        $cliente = self::parceiro();
        $prod = self::produtoMolde();
        $vid = DB::insert('vendas', [
            'empresa_id' => self::$empresa, 'numero' => (int) DB::val('SELECT COALESCE(MAX(numero), 5000) + 1 FROM vendas'), 'tipo' => 'PEDIDO', 'status' => $status,
            'cliente_id' => $cliente, 'deposito_id' => self::deposito(), 'data_emissao' => date('Y-m-d'), 'previsao_entrega' => date('Y-m-d', strtotime('+30 days')),
            'subtotal' => $total, 'total' => $total,
        ]);
        $iid = DB::insert('vendas_itens', ['venda_id' => $vid, 'produto_id' => $prod, 'descricao' => 'Molde de injeção (teste)', 'unidade' => 'UN', 'quantidade' => '1.000', 'preco_unitario' => $total, 'total' => $total]);
        return [$vid, $iid];
    }

    /** OP avulsa liberada com uma etapa de $horas h no recurso. @return array{0:int,1:int,2:int} [ordem, etapa, recurso] */
    protected static function ordem(string $custoHora = '180.00', string $horas = '10', array $extra = []): array
    {
        $rec = self::recurso($custoHora);
        $id = \Erp\Domain\Producao\Ordens::salvar(null, $extra + ['descricao' => 'Molde de teste', 'quantidade' => '1', 'etapas' => [['operacao' => 'Desbaste CNC', 'recurso_id' => $rec, 'horas' => $horas]]]);
        \Erp\Domain\Producao\Ordens::liberar($id);
        $etapa = (int) DB::val('SELECT id FROM producao_ordens_etapas WHERE ordem_id = ?', [$id]);
        return [$id, $etapa, $rec];
    }
}
