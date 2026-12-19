<?php

declare(strict_types=1);

namespace Erp\Tests\Integration;

use Erp\Core\DB;
use Erp\Core\Settings;
use Erp\Domain\Dre;
use Erp\Domain\Estoque;
use Erp\Domain\Titulos;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Instalacao;
use PHPUnit\Framework\TestCase;

/**
 * Base dos testes de integração: o banco de testes é recriado pela suíte e instalado uma vez
 * (estrutura padrão, sem dados de demonstração). Cada teste cria os próprios registros e mede
 * diferenças (antes/depois), então os testes não dependem da ordem de execução.
 */
abstract class ErpTestCase extends TestCase
{
    protected static int $empresa = 0;
    protected static int $admin = 0;
    private static int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        if (self::$admin === 0) {
            self::$admin = Instalacao::executar([
                'empresa_nome' => 'Empresa de Testes', 'empresa_cnpj' => '', 'nome' => 'Administrador de Testes',
                'email' => 'admin@testes.invalid', 'senha' => 'Senha-de-Testes-2026!', 'dados_exemplo' => 0,
            ]);
            self::$empresa = (int) DB::val("SELECT id FROM empresas_unidades WHERE tipo = 'EMPRESA' ORDER BY id LIMIT 1");
        }
    }

    protected function setUp(): void
    {
        Auth::actingAs(self::$admin);
        Empresa::set(self::$empresa);
        Titulos::$alertas = [];
    }

    protected static function hoje(): string
    {
        return date('Y-m-d');
    }

    protected static function produto(string $preco = '100.00', string $custo = '50.00', bool $controla = true, string $tipo = 'PRODUTO'): int
    {
        $n = ++self::$seq;
        return DB::insert('produtos', [
            'tipo' => $tipo, 'codigo' => sprintf('TST-%05d', $n), 'nome' => 'Produto de teste ' . $n, 'unidade' => 'UN',
            'preco_venda' => $preco, 'custo_referencia' => $custo, 'controla_estoque' => $controla && $tipo === 'PRODUTO' ? 1 : 0,
            'criado_por' => self::$admin,
        ]);
    }

    protected static function parceiro(bool $cliente = true, bool $fornecedor = false, ?string $limite = null): int
    {
        $n = ++self::$seq;
        return DB::insert('parceiros', [
            'tipo_pessoa' => 'J', 'nome' => 'Parceiro de teste ' . $n, 'cliente' => (int) $cliente, 'fornecedor' => (int) $fornecedor,
            'limite_credito' => $limite, 'criado_por' => self::$admin,
        ]);
    }

    protected static function banco(?int $empresa = null): int
    {
        return (int) DB::val("SELECT id FROM contas_financeiras WHERE empresa_id = ? AND tipo = 'BANCO' ORDER BY id LIMIT 1", [$empresa ?? self::$empresa]);
    }

    protected static function caixa(): int
    {
        return (int) DB::val("SELECT id FROM contas_financeiras WHERE empresa_id = ? AND tipo = 'CAIXA' ORDER BY id LIMIT 1", [self::$empresa]);
    }

    protected static function forma(string $tipo): int
    {
        return (int) DB::val('SELECT id FROM formas_pagamento WHERE tipo = ? ORDER BY id LIMIT 1', [$tipo]);
    }

    protected static function pc(string $codigo, ?int $empresa = null): int
    {
        return (int) DB::val('SELECT id FROM plano_contas WHERE empresa_id = ? AND codigo = ?', [Empresa::raiz($empresa ?? self::$empresa), $codigo]);
    }

    protected static function cc(string $codigo, ?int $empresa = null): int
    {
        return (int) DB::val('SELECT id FROM centros_custo WHERE empresa_id = ? AND codigo = ?', [Empresa::raiz($empresa ?? self::$empresa), $codigo]);
    }

    protected static function deposito(): int
    {
        return Estoque::depositoPadrao(self::$empresa);
    }

    /** @return array<string,int> chave da linha da DRE => valor em centavos */
    protected static function dre(?string $de = null, ?string $ate = null): array
    {
        $r = Dre::gerar(['de' => $de ?? self::hoje(), 'ate' => $ate ?? self::hoje()]);
        $out = [];
        foreach ($r['linhas'] as $l) {
            $out[$l['chave']] = (int) $l['valor'];
        }
        return $out;
    }

    /** @param array<string,int> $antes @param array<string,int> $depois @return array<string,int> */
    protected static function delta(array $antes, array $depois): array
    {
        $d = [];
        foreach ($depois as $k => $v) {
            if ($v !== ($antes[$k] ?? 0)) {
                $d[$k] = $v - ($antes[$k] ?? 0);
            }
        }
        return $d;
    }

    protected static function setting(string $chave, string $valor): void
    {
        Settings::set($chave, $valor);
    }

    /** @return array<string,mixed> */
    protected static function lancamento(int $id): array
    {
        return DB::one('SELECT * FROM lancamentos WHERE id = ?', [$id]) ?? [];
    }
}
