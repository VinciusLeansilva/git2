<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;
use Erp\Core\ValidationException;

/**
 * Períodos fechados são imutáveis: nenhuma data de competência, pagamento ou movimento pode
 * cair em período fechado. Correções são feitas por estorno com data em período aberto.
 *
 * Quem grava lê a marca "fechado_ate" da matriz com lock compartilhado; o fechamento obtém
 * lock exclusivo na mesma linha. Assim um fechamento nunca convive com um lançamento em curso
 * no período que está sendo fechado.
 */
final class Periodo
{
    public static function fechadoAte(?int $empresaId = null): ?string
    {
        $raiz = Empresa::raiz($empresaId);
        $v = DB::val('SELECT fechado_ate FROM empresas_unidades WHERE id = ?', [$raiz]);
        return $v ? (string) $v : null;
    }

    public static function assertAberto(string $data, ?int $empresaId = null, string $campo = 'data', string $rotulo = 'Data'): void
    {
        $data = substr($data, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            throw ValidationException::one($campo, $rotulo . ' inválida.');
        }
        $raiz = Empresa::raiz($empresaId);
        $sql = 'SELECT fechado_ate FROM empresas_unidades WHERE id = ?' . (DB::inTx() ? ' LOCK IN SHARE MODE' : '');
        $fechado = DB::val($sql, [$raiz]);
        if ($fechado !== null && $data <= (string) $fechado) {
            throw ValidationException::one(
                $campo,
                sprintf(
                    '%s em período fechado (até %s). Períodos fechados não podem ser alterados; registre um estorno ou ajuste com data a partir de %s.',
                    $rotulo,
                    date('d/m/Y', (int) strtotime((string) $fechado)),
                    date('d/m/Y', (int) strtotime((string) $fechado . ' +1 day'))
                )
            );
        }
    }

    public static function aberto(string $data, ?int $empresaId = null): bool
    {
        $f = self::fechadoAte($empresaId);
        return $f === null || substr($data, 0, 10) > $f;
    }

    /** Primeiro dia em aberto (ou hoje, o que for maior) — data padrão para estornos. */
    public static function dataEstorno(?int $empresaId = null): string
    {
        $f = self::fechadoAte($empresaId);
        $hoje = date('Y-m-d');
        if ($f === null || $hoje > $f) {
            return $hoje;
        }
        return date('Y-m-d', (int) strtotime($f . ' +1 day'));
    }
}
