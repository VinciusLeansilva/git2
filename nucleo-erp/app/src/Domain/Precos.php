<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Support\Dec;

/** Formação do preço de venda: promoção vigente, tabela de preço (item ou ajuste %) e margem. */
final class Precos
{
    /** Preço unitário em centavos para o produto na tabela informada (null = preço de balcão). */
    public static function preco(array|int $produto, ?int $tabelaId = null, ?string $data = null): int
    {
        $p = is_array($produto) ? $produto : DB::one('SELECT id, preco_venda, preco_promocional, promocao_inicio, promocao_fim FROM produtos WHERE id = ?', [$produto]);
        if (!$p) {
            return 0;
        }
        $data ??= date('Y-m-d');
        if ($tabelaId) {
            $item = DB::val('SELECT preco FROM tabelas_preco_itens WHERE tabela_id = ? AND produto_id = ?', [$tabelaId, (int) $p['id']]);
            if ($item !== null) {
                return Dec::cents((string) $item);
            }
        }
        $base = Dec::cents((string) $p['preco_venda']);
        if (self::emPromocao($p, $data)) {
            return Dec::cents((string) $p['preco_promocional']);
        }
        if ($tabelaId) {
            $aj = DB::val('SELECT ajuste_percentual FROM tabelas_preco WHERE id = ? AND ativo = 1', [$tabelaId]);
            if ($aj !== null) {
                return max(0, $base + Dec::percentOf($base, Dec::e4((string) $aj)));
            }
        }
        return $base;
    }

    public static function emPromocao(array $p, ?string $data = null): bool
    {
        $data ??= date('Y-m-d');
        if ($p['preco_promocional'] === null || Dec::cents((string) $p['preco_promocional']) <= 0) {
            return false;
        }
        if (!empty($p['promocao_inicio']) && $data < (string) $p['promocao_inicio']) {
            return false;
        }
        if (!empty($p['promocao_fim']) && $data > (string) $p['promocao_fim']) {
            return false;
        }
        return true;
    }

    /** Margem bruta (%) de um preço sobre um custo (e4). Retorna escala 4 ou null. */
    public static function margem(int $precoCents, int $custoE4): ?int
    {
        if ($precoCents <= 0) {
            return null;
        }
        $custoCents = Dec::mulDiv($custoE4, 1, 100);
        return Dec::mulDiv($precoCents - $custoCents, 1_000_000, $precoCents);
    }

    /** Preço sugerido para atingir a margem-alvo (markup divisor) a partir do custo. */
    public static function sugerido(int $custoE4, int $margemE4, int $impostosE4 = 0): ?int
    {
        $divisor = 1_000_000 - $margemE4 - $impostosE4;
        if ($divisor <= 0) {
            return null;
        }
        return Dec::mulDiv($custoE4, 10_000, $divisor);
    }
}
