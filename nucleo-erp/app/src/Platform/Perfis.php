<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;

/**
 * Perfis de acesso. Os perfis padrão (sistema = 1) são criados na instalação e podem ter suas
 * permissões ajustadas; o Administrador mantém sempre acesso total.
 */
final class Perfis
{
    /** Cria os perfis padrão que ainda não existem (não altera perfis já editados). */
    public static function sincronizar(): int
    {
        $n = 0;
        foreach (Perms::PERFIS_PADRAO as $codigo => $p) {
            $n += DB::exec(
                'INSERT IGNORE INTO perfis (codigo, nome, descricao, permissoes, sistema) VALUES (?, ?, ?, ?, 1)',
                [$codigo, $p['nome'], $p['descricao'], json_encode($p['permissoes'], JSON_UNESCAPED_SLASHES)]
            );
        }
        return $n;
    }

    /** @return list<array<string,mixed>> */
    public static function todos(): array
    {
        $rows = DB::all(
            'SELECT p.*, (SELECT COUNT(*) FROM usuarios u WHERE u.perfil = p.codigo AND u.ativo = 1) AS usuarios_ativos
               FROM perfis p ORDER BY p.sistema DESC, p.nome'
        );
        foreach ($rows as &$r) {
            $r['permissoes'] = json_decode((string) $r['permissoes'], true) ?: [];
        }
        return $rows;
    }

    /** @return array<string,string> codigo => nome */
    public static function opcoes(): array
    {
        $out = [];
        foreach (DB::all('SELECT codigo, nome FROM perfis ORDER BY sistema DESC, nome') as $r) {
            $out[(string) $r['codigo']] = (string) $r['nome'];
        }
        return $out;
    }
}
