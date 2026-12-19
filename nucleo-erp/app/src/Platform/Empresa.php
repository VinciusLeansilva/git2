<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Session;
use Erp\Core\View;

/**
 * Empresa (ou filial) em que o usuário está operando. Todos os dados operacionais
 * (estoque, vendas, financeiro) pertencem a uma empresa/filial; relatórios podem consolidar.
 */
final class Empresa
{
    /** @var array<string,mixed>|null */
    private static ?array $atual = null;
    private static bool $booted = false;
    /** @var array<int,int> filial => matriz */
    private static array $rootCache = [];

    public static function boot(): void
    {
        $lista = self::acessiveis();
        $ids = array_map(static fn (array $e): int => (int) $e['id'], $lista);
        $sel = (int) Session::get('empresa_id', 0);
        if (!in_array($sel, $ids, true)) {
            $sel = $ids[0] ?? 0;
            Session::set('empresa_id', $sel);
        }
        self::$atual = null;
        foreach ($lista as $e) {
            if ((int) $e['id'] === $sel) {
                self::$atual = $e;
            }
        }
        self::$booted = true;
        View::share('empresaAtual', self::$atual);
        View::share('empresasAcessiveis', $lista);
    }

    /** Define a empresa corrente sem sessão (linha de comando e testes). */
    public static function set(?int $id): void
    {
        self::$atual = $id ? DB::one('SELECT * FROM empresas_unidades WHERE id = ?', [$id]) : null;
        self::$booted = true;
    }

    /** @return array<string,mixed>|null */
    public static function atual(): ?array
    {
        if (!self::$booted && Auth::check()) {
            self::boot();
        }
        return self::$atual;
    }

    public static function id(): int
    {
        $e = self::atual();
        if (!$e) {
            throw new HttpException(409, 'Seu usuário não tem acesso a nenhuma empresa ativa. Peça ao administrador para liberar o acesso em Administração › Usuários.');
        }
        return (int) $e['id'];
    }

    public static function idOrNull(): ?int
    {
        $e = self::$booted ? self::$atual : null;
        return $e ? (int) $e['id'] : null;
    }

    /** Matriz (EMPRESA) da empresa/filial informada. Fechamento de período e plano gerencial são da matriz. */
    public static function raiz(?int $id = null): int
    {
        $id ??= self::id();
        if (!isset(self::$rootCache[$id])) {
            $row = DB::one('SELECT id, parent_id, tipo FROM empresas_unidades WHERE id = ?', [$id]);
            if (!$row) {
                throw new HttpException(404, 'Empresa não encontrada.');
            }
            $root = (int) $row['id'];
            $guard = 0;
            while ($row && $row['tipo'] !== 'EMPRESA' && $row['parent_id'] !== null && $guard++ < 5) {
                $row = DB::one('SELECT id, parent_id, tipo FROM empresas_unidades WHERE id = ?', [(int) $row['parent_id']]);
                $root = $row ? (int) $row['id'] : $root;
            }
            self::$rootCache[$id] = $root;
        }
        return self::$rootCache[$id];
    }

    /**
     * Empresas e filiais (operacionais) que o usuário pode acessar.
     * @return list<array<string,mixed>>
     */
    public static function acessiveis(): array
    {
        $u = Auth::user();
        if (!$u) {
            return [];
        }
        $base = "SELECT e.*, p.nome AS matriz_nome FROM empresas_unidades e
                 LEFT JOIN empresas_unidades p ON p.id = e.parent_id
                 WHERE e.ativo = 1 AND e.tipo IN ('EMPRESA','FILIAL')";
        if ((int) $u['todas_empresas'] === 1 || Auth::isAdmin()) {
            return DB::all($base . ' ORDER BY COALESCE(e.parent_id, e.id), e.tipo, e.nome');
        }
        return DB::all(
            $base . ' AND (e.id IN (SELECT empresa_id FROM usuarios_empresas WHERE usuario_id = ?)
                       OR e.parent_id IN (SELECT empresa_id FROM usuarios_empresas WHERE usuario_id = ?))
                     ORDER BY COALESCE(e.parent_id, e.id), e.tipo, e.nome',
            [(int) $u['id'], (int) $u['id']]
        );
    }

    public static function trocar(int $id): bool
    {
        foreach (self::acessiveis() as $e) {
            if ((int) $e['id'] === $id) {
                Session::set('empresa_id', $id);
                self::$booted = false;
                self::boot();
                return true;
            }
        }
        return false;
    }

    /**
     * Ids da empresa e de suas filiais (para relatórios consolidados).
     * @return list<int>
     */
    public static function grupo(?int $raiz = null): array
    {
        $raiz ??= self::raiz();
        return array_map('intval', DB::col(
            "SELECT id FROM empresas_unidades WHERE (id = ? OR parent_id = ?) AND tipo IN ('EMPRESA','FILIAL')",
            [$raiz, $raiz]
        ));
    }

    /**
     * Unidades de negócio e filiais disponíveis para rateio.
     * @return list<array<string,mixed>>
     */
    public static function unidadesRateio(?int $raiz = null): array
    {
        $raiz ??= self::raiz();
        return DB::all(
            "SELECT id, nome, tipo FROM empresas_unidades WHERE ativo = 1 AND (id = ? OR parent_id = ?) ORDER BY tipo, nome",
            [$raiz, $raiz]
        );
    }

    public static function reset(): void
    {
        self::$atual = null;
        self::$booted = false;
        self::$rootCache = [];
    }
}
