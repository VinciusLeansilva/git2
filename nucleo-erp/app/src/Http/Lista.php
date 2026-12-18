<?php

declare(strict_types=1);

namespace Erp\Http;

use Erp\Core\DB;
use Erp\Core\Request;

/**
 * Listagens paginadas com ordenação por lista branca de colunas (nunca SQL vindo da URL).
 *
 *   $l = Lista::paginar($req, 'FROM parceiros p WHERE ...', $params, 'p.*', ['nome' => 'p.nome', ...], 'nome');
 *   // $l['rows'], $l['total'], $l['page'], $l['pages'], $l['perPage'], $l['sort']
 */
final class Lista
{
    /**
     * @param list<mixed> $params
     * @param array<string,string> $ordens chave pública => expressão SQL
     * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int,perPage:int,sort:string}
     */
    public static function paginar(Request $req, string $fromWhere, array $params, string $select, array $ordens, string $padrao, int $perPage = 25, string $desempate = 'id'): array
    {
        $sort = $req->query('sort', $padrao);
        $chave = ltrim($sort, '-');
        if (!isset($ordens[$chave])) {
            $sort = $padrao;
            $chave = ltrim($padrao, '-');
        }
        $dir = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
        $total = (int) DB::val('SELECT COUNT(*) ' . $fromWhere, $params);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $req->query('page', '1')));
        $alias = preg_match('/^\s*FROM\s+\w+\s+(\w+)/i', $fromWhere, $m) ? $m[1] . '.' : '';
        $rows = DB::all(
            sprintf('SELECT %s %s ORDER BY %s %s, %s%s %s LIMIT %d OFFSET %d', $select, $fromWhere, $ordens[$chave], $dir, $alias, $desempate, $dir, $perPage, ($page - 1) * $perPage),
            $params
        );
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'perPage' => $perPage, 'sort' => $sort];
    }

    /** Termo de busca "LIKE" seguro (escapa curingas). */
    public static function like(string $q): string
    {
        return '%' . addcslashes(trim($q), '%_\\') . '%';
    }
}
