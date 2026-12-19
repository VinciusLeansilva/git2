<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Titulos;

/**
 * Leitura de campos de formulário do financeiro acumulando os erros por campo.
 */
final class Campos
{
    /** Texto de formulário aparado e limitado; null quando vazio ou não escalar. */
    public static function texto(mixed $v, int $max): ?string
    {
        if (!is_scalar($v)) {
            return null;
        }
        $v = mb_substr(trim((string) $v), 0, $max);
        return $v !== '' ? $v : null;
    }

    /**
     * Data de formulário (dd/mm/aaaa ou aaaa-mm-dd) acumulando o erro no campo.
     * @param array<string,string> $e
     */
    public static function data(mixed $v, string $campo, string $rotulo, ?string $faltando, array &$e): ?string
    {
        $v = self::texto($v, 20);
        if ($v === null) {
            if ($faltando !== null) {
                $e[$campo] = $faltando;
            }
            return null;
        }
        try {
            return Titulos::validarData($v, $campo, $rotulo);
        } catch (ValidationException $x) {
            $e[$campo] = $x->getMessage();
            return null;
        }
    }

    /**
     * Forma de pagamento (opcional) e conta financeira (obrigatória nas baixas) acumulando os erros.
     * @param array<string,mixed> $in
     * @param array<string,string> $e
     * @return array{0:?int,1:?int}
     */
    public static function formaEConta(array $in, int $empresaId, array &$e, bool $contaObrigatoria): array
    {
        $forma = is_scalar($in['forma_pagamento_id'] ?? null) && (int) $in['forma_pagamento_id'] > 0 ? (int) $in['forma_pagamento_id'] : null;
        if ($forma !== null && !DB::val('SELECT 1 FROM formas_pagamento WHERE id = ? AND ativo = 1', [$forma])) {
            $e['forma_pagamento_id'] = 'Forma de pagamento inválida ou inativa.';
        }
        $conta = is_scalar($in['conta_financeira_id'] ?? null) && (int) $in['conta_financeira_id'] > 0 ? (int) $in['conta_financeira_id'] : null;
        if ($conta === null) {
            if ($contaObrigatoria) {
                $e['conta_financeira_id'] = 'Escolha a conta (banco ou caixa) onde o dinheiro entrou ou saiu.';
            }
        } else {
            try {
                Titulos::validarConta($conta, $empresaId);
            } catch (ValidationException $x) {
                $e['conta_financeira_id'] = $x->getMessage();
            }
        }
        return [$forma, $conta];
    }
}
