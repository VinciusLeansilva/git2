<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;

/**
 * Notificações internas (sino do topo). A "chave" evita repetir o mesmo aviso.
 */
final class Notificacoes
{
    public static function enviar(int $usuarioId, string $tipo, string $titulo, ?string $mensagem = null, ?string $link = null, ?string $chave = null, ?int $empresaId = null): void
    {
        DB::exec(
            'INSERT IGNORE INTO notificacoes (usuario_id, empresa_id, tipo, titulo, mensagem, link, chave) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$usuarioId, $empresaId, mb_substr($tipo, 0, 40), mb_substr($titulo, 0, 200), $mensagem !== null ? mb_substr($mensagem, 0, 500) : null,
                $link !== null ? mb_substr($link, 0, 255) : null, $chave !== null ? mb_substr($chave, 0, 120) : null]
        );
    }

    /** Envia para todos os usuários ativos com a permissão (e acesso à empresa, se informada). */
    public static function paraPermissao(string $perm, string $tipo, string $titulo, ?string $mensagem = null, ?string $link = null, ?string $chave = null, ?int $empresaId = null): int
    {
        $n = 0;
        foreach (self::usuariosCom($perm, $empresaId) as $uid) {
            self::enviar($uid, $tipo, $titulo, $mensagem, $link, $chave, $empresaId);
            $n++;
        }
        return $n;
    }

    /** @return list<int> */
    public static function usuariosCom(string $perm, ?int $empresaId = null): array
    {
        $rows = DB::all(
            'SELECT u.id, u.todas_empresas, p.permissoes FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE u.ativo = 1'
        );
        $out = [];
        foreach ($rows as $r) {
            $perms = json_decode((string) $r['permissoes'], true);
            if (!is_array($perms) || !Perms::grants($perms, $perm)) {
                continue;
            }
            if ($empresaId !== null && !(int) $r['todas_empresas'] && !in_array('*', $perms, true)) {
                $ok = (int) DB::val(
                    'SELECT COUNT(*) FROM usuarios_empresas ue JOIN empresas_unidades e ON e.id = ?
                      WHERE ue.usuario_id = ? AND (ue.empresa_id = e.id OR ue.empresa_id = e.parent_id)',
                    [$empresaId, (int) $r['id']]
                );
                if ($ok === 0) {
                    continue;
                }
            }
            $out[] = (int) $r['id'];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function recentes(int $usuarioId, int $limit = 12): array
    {
        return DB::all(
            'SELECT * FROM notificacoes WHERE usuario_id = ? ORDER BY (lida_em IS NULL) DESC, criado_em DESC, id DESC LIMIT ' . max(1, min(100, $limit)),
            [$usuarioId]
        );
    }

    public static function naoLidas(int $usuarioId): int
    {
        return (int) DB::val('SELECT COUNT(*) FROM notificacoes WHERE usuario_id = ? AND lida_em IS NULL', [$usuarioId]);
    }

    public static function marcarLida(int $usuarioId, int $id): void
    {
        DB::exec('UPDATE notificacoes SET lida_em = NOW() WHERE id = ? AND usuario_id = ? AND lida_em IS NULL', [$id, $usuarioId]);
    }

    public static function marcarTodas(int $usuarioId): int
    {
        return DB::exec('UPDATE notificacoes SET lida_em = NOW() WHERE usuario_id = ? AND lida_em IS NULL', [$usuarioId]);
    }

    public static function limpar(): int
    {
        return DB::exec('DELETE FROM notificacoes WHERE lida_em IS NOT NULL AND lida_em < NOW() - INTERVAL 90 DAY');
    }
}
