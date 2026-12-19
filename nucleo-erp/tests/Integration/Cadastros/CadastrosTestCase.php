<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Cadastros;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Tests\Integration\ErpTestCase;

/** Base dos testes da frente de cadastros: fábrica de produtos e de usuários com perfil restrito. */
abstract class CadastrosTestCase extends ErpTestCase
{
    private static int $n = 0;

    /** Produto com código único; $dados sobrepõe os padrões (colunas da tabela produtos). */
    protected static function novoProduto(string $nome, array $dados = []): int
    {
        $n = ++self::$n;
        return DB::insert('produtos', $dados + [
            'tipo' => 'PRODUTO', 'codigo' => sprintf('CADT-%04d-%s', $n, bin2hex(random_bytes(2))), 'nome' => $nome, 'unidade' => 'UN',
            'preco_venda' => '100.00', 'custo_referencia' => '50.0000', 'controla_estoque' => 1, 'criado_por' => self::$admin,
        ]);
    }

    /** Usuário ativo com o perfil padrão informado (VENDEDOR, ESTOQUISTA...). */
    protected static function usuario(string $perfil): int
    {
        $n = ++self::$n;
        return DB::insert('usuarios', [
            'nome' => 'Usuário ' . $perfil . ' ' . $n, 'email' => sprintf('cad-%s-%d-%s@testes.invalid', strtolower($perfil), $n, bin2hex(random_bytes(3))),
            'senha_hash' => Crypto::hashPassword(bin2hex(random_bytes(16))), 'perfil' => $perfil,
        ]);
    }

    /** Completa um GTIN com o dígito verificador. */
    protected static function gtin(string $semDigito): string
    {
        $soma = 0;
        foreach (str_split(strrev($semDigito)) as $i => $d) {
            $soma += (int) $d * ($i % 2 === 0 ? 3 : 1);
        }
        return $semDigito . (10 - $soma % 10) % 10;
    }
}
