<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;

/**
 * Numeração sequencial sem lacunas por empresa e tipo (pedido, orçamento, NF-e série 1...).
 * A linha da sequência fica travada até o fim da transação: números só "existem" se a
 * operação que os usou for confirmada.
 */
final class Numeracao
{
    public static function proximo(string $tipo, ?int $empresaId = null): int
    {
        $empresaId ??= Empresa::id();
        return DB::tx(static function () use ($tipo, $empresaId): int {
            $n = DB::val('SELECT proximo FROM sequencias WHERE empresa_id = ? AND tipo = ? FOR UPDATE', [$empresaId, $tipo]);
            if ($n === null) {
                DB::exec('INSERT IGNORE INTO sequencias (empresa_id, tipo, proximo) VALUES (?, ?, 1)', [$empresaId, $tipo]);
                $n = DB::val('SELECT proximo FROM sequencias WHERE empresa_id = ? AND tipo = ? FOR UPDATE', [$empresaId, $tipo]);
            }
            DB::exec('UPDATE sequencias SET proximo = proximo + 1 WHERE empresa_id = ? AND tipo = ?', [$empresaId, $tipo]);
            return (int) $n;
        });
    }

    /** Consulta sem consumir. */
    public static function espiar(string $tipo, ?int $empresaId = null): int
    {
        $empresaId ??= Empresa::id();
        return (int) (DB::val('SELECT proximo FROM sequencias WHERE empresa_id = ? AND tipo = ?', [$empresaId, $tipo]) ?? 1);
    }

    /** Ajusta o próximo número (ex.: continuar a numeração de NF-e de outro sistema). */
    public static function definir(string $tipo, int $proximo, ?int $empresaId = null): void
    {
        $empresaId ??= Empresa::id();
        DB::exec(
            'INSERT INTO sequencias (empresa_id, tipo, proximo) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE proximo = VALUES(proximo)',
            [$empresaId, $tipo, max(1, $proximo)]
        );
    }
}
