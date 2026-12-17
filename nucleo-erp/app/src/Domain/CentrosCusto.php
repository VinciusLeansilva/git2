<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/** Estrutura de centros de custo (da matriz), com hierarquia e gestor responsável. */
final class CentrosCusto
{
    /** @return list<array<string,mixed>> */
    public static function arvore(?int $empresaId = null, bool $incluirInativos = true): array
    {
        $raiz = Empresa::raiz($empresaId);
        $rows = DB::all(
            'SELECT c.*, u.nome AS gestor_nome FROM centros_custo c LEFT JOIN usuarios u ON u.id = c.gestor_id
             WHERE c.empresa_id = ?' . ($incluirInativos ? '' : ' AND c.ativo = 1') . ' ORDER BY c.codigo',
            [$raiz]
        );
        foreach ($rows as &$r) {
            $r['nivel'] = substr_count((string) $r['codigo'], '.');
        }
        return $rows;
    }

    /**
     * Centros analíticos e ativos que o usuário pode usar (gestor de área vê só os seus).
     * @return list<array<string,mixed>>
     */
    public static function opcoes(?int $empresaId = null): array
    {
        $raiz = Empresa::raiz($empresaId);
        $rows = DB::all('SELECT id, codigo, nome FROM centros_custo WHERE empresa_id = ? AND ativo = 1 AND analitico = 1 ORDER BY codigo', [$raiz]);
        $permitidos = Auth::centrosPermitidos();
        if ($permitidos !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array((int) $r['id'], $permitidos, true)));
        }
        return $rows;
    }

    /** @return list<int> ids do centro e de todos os descendentes */
    public static function descendentes(int $id): array
    {
        $ids = [$id];
        $fila = [$id];
        $guard = 0;
        while ($fila && $guard++ < 1000) {
            $filhos = array_map('intval', DB::col('SELECT id FROM centros_custo WHERE parent_id IN (' . DB::in($fila) . ')', $fila));
            $filhos = array_values(array_diff($filhos, $ids));
            $ids = array_merge($ids, $filhos);
            $fila = $filhos;
        }
        return $ids;
    }

    /** @return array<string,mixed> */
    public static function lancavel(int $id, int $empresaId, string $campo = 'centro_custo_id'): array
    {
        $c = DB::one('SELECT * FROM centros_custo WHERE id = ?', [$id]);
        if (!$c || (int) $c['empresa_id'] !== Empresa::raiz($empresaId)) {
            throw ValidationException::one($campo, 'Centro de custo inválido para esta empresa.');
        }
        if (!(int) $c['ativo']) {
            throw ValidationException::one($campo, 'O centro de custo "' . $c['nome'] . '" está inativo.');
        }
        if (!(int) $c['analitico']) {
            throw ValidationException::one($campo, 'O centro de custo "' . $c['nome'] . '" é sintético; escolha um centro analítico.');
        }
        $permitidos = Auth::centrosPermitidos();
        if ($permitidos !== null && !in_array($id, $permitidos, true)) {
            throw ValidationException::one($campo, 'Você não tem acesso ao centro de custo "' . $c['nome'] . '".');
        }
        return $c;
    }

    /** Centro padrão: o do usuário, senão o da empresa, senão o primeiro analítico. */
    public static function padrao(int $empresaId): ?int
    {
        $u = Auth::user();
        if ($u && !empty($u['centro_custo_id'])) {
            return (int) $u['centro_custo_id'];
        }
        $cc = DB::val('SELECT centro_custo_padrao_id FROM empresas_unidades WHERE id = ?', [$empresaId]);
        if ($cc) {
            return (int) $cc;
        }
        $raiz = Empresa::raiz($empresaId);
        if ($raiz !== $empresaId) {
            $cc = DB::val('SELECT centro_custo_padrao_id FROM empresas_unidades WHERE id = ?', [$raiz]);
            if ($cc) {
                return (int) $cc;
            }
        }
        $id = DB::val('SELECT id FROM centros_custo WHERE empresa_id = ? AND ativo = 1 AND analitico = 1 ORDER BY codigo LIMIT 1', [$raiz]);
        return $id ? (int) $id : null;
    }
}
