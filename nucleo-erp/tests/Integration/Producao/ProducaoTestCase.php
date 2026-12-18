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
}
