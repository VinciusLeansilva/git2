<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Rateio de um lançamento entre centros de custo e unidades, por percentual ou valor fixo.
 * Os centavos são distribuídos pelo método do maior resto: a soma das partes é sempre
 * exatamente igual ao valor do título.
 */
final class Rateio
{
    /**
     * @param list<array<string,mixed>> $linhas [{centro_custo_id, unidade_id?, percentual? (texto pt-BR ou e4 int), valor? (texto ou centavos int)}]
     * @return list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}> percentual em escala 4, valor em centavos
     */
    public static function normalizar(array $linhas, int $totalCents, int $empresaId, bool $obrigatorio = true): array
    {
        if ($totalCents <= 0) {
            throw ValidationException::one('valor_total', 'Valor do lançamento deve ser maior que zero.');
        }
        $limpas = [];
        foreach ($linhas as $i => $l) {
            $cc = (int) ($l['centro_custo_id'] ?? 0);
            $pct = $l['percentual'] ?? null;
            $val = $l['valor'] ?? null;
            $pct = is_int($pct) ? $pct : Dec::parse(is_scalar($pct) ? (string) $pct : null, 4);
            $val = is_int($val) ? $val : Dec::parse(is_scalar($val) ? (string) $val : null, 2);
            if ($cc <= 0 && !$pct && !$val) {
                continue;
            }
            if ($cc <= 0) {
                throw ValidationException::one('rateio', sprintf('Linha %d do rateio: escolha o centro de custo.', $i + 1));
            }
            CentrosCusto::lancavel($cc, $empresaId, 'rateio');
            $unidade = isset($l['unidade_id']) && (int) $l['unidade_id'] > 0 ? (int) $l['unidade_id'] : null;
            if ($unidade !== null) {
                $ok = in_array($unidade, array_map(static fn (array $u): int => (int) $u['id'], Empresa::unidadesRateio(Empresa::raiz($empresaId))), true);
                if (!$ok) {
                    throw ValidationException::one('rateio', sprintf('Linha %d do rateio: unidade inválida.', $i + 1));
                }
            }
            $limpas[] = ['centro_custo_id' => $cc, 'unidade_id' => $unidade, 'pct' => $pct, 'val' => $val];
        }

        if (!$limpas) {
            if (!$obrigatorio) {
                return [];
            }
            $padrao = CentrosCusto::padrao($empresaId);
            if ($padrao === null) {
                throw ValidationException::one('rateio', 'Informe o centro de custo do lançamento.');
            }
            CentrosCusto::lancavel($padrao, $empresaId, 'rateio');
            return [['centro_custo_id' => $padrao, 'unidade_id' => self::unidadePadrao($empresaId), 'percentual' => 1_000_000, 'valor' => $totalCents]];
        }

        if (count($limpas) === 1 && !$limpas[0]['pct'] && !$limpas[0]['val']) {
            $limpas[0]['pct'] = 1_000_000;
        }

        $porValor = array_filter($limpas, static fn (array $l): bool => (int) $l['val'] > 0);
        $porPct = array_filter($limpas, static fn (array $l): bool => (int) $l['pct'] > 0);
        if ($porValor && $porPct && count($porValor) !== count($limpas)) {
            throw ValidationException::one('rateio', 'Use somente percentuais ou somente valores no rateio.');
        }

        $seen = [];
        foreach ($limpas as $l) {
            $k = $l['centro_custo_id'] . '|' . ($l['unidade_id'] ?? 0);
            if (isset($seen[$k])) {
                throw ValidationException::one('rateio', 'O mesmo centro de custo/unidade aparece mais de uma vez no rateio.');
            }
            $seen[$k] = true;
        }

        $out = [];
        if (count($porValor) === count($limpas)) {
            $soma = array_sum(array_map(static fn (array $l): int => (int) $l['val'], $limpas));
            if ($soma !== $totalCents) {
                throw ValidationException::one('rateio', sprintf(
                    'A soma do rateio (R$ %s) difere do valor do lançamento (R$ %s).',
                    Dec::format($soma, 2, 2), Dec::format($totalCents, 2, 2)
                ));
            }
            $pcts = Dec::allocate(1_000_000, array_map(static fn (array $l): int => (int) $l['val'], $limpas));
            foreach ($limpas as $i => $l) {
                $out[] = ['centro_custo_id' => $l['centro_custo_id'], 'unidade_id' => $l['unidade_id'], 'percentual' => $pcts[$i], 'valor' => (int) $l['val']];
            }
        } else {
            $soma = array_sum(array_map(static fn (array $l): int => (int) $l['pct'], $limpas));
            if ($soma !== 1_000_000) {
                throw ValidationException::one('rateio', sprintf('Os percentuais do rateio somam %s%%; devem somar 100%%.', Dec::format($soma, 4, 0, 4)));
            }
            $vals = Dec::allocate($totalCents, array_map(static fn (array $l): int => (int) $l['pct'], $limpas));
            foreach ($limpas as $i => $l) {
                if ($vals[$i] <= 0) {
                    throw ValidationException::one('rateio', 'Uma das linhas do rateio ficaria com valor zero; reduza o número de centros.');
                }
                $out[] = ['centro_custo_id' => $l['centro_custo_id'], 'unidade_id' => $l['unidade_id'], 'percentual' => (int) $l['pct'], 'valor' => $vals[$i]];
            }
        }
        return $out;
    }

    /**
     * Rateio de um novo valor na mesma proporção do rateio de um lançamento existente.
     * @return list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}>
     */
    public static function proporcional(int $lancamentoId, int $valorCents): array
    {
        $linhas = DB::all('SELECT centro_custo_id, unidade_id, percentual, valor FROM lancamentos_rateio WHERE lancamento_id = ? ORDER BY id', [$lancamentoId]);
        if (!$linhas || $valorCents <= 0) {
            return [];
        }
        $pesos = array_map(static fn (array $l): int => Dec::cents((string) $l['valor']), $linhas);
        $vals = Dec::allocate($valorCents, $pesos);
        $out = [];
        foreach ($linhas as $i => $l) {
            if ($vals[$i] <= 0) {
                continue;
            }
            $out[] = [
                'centro_custo_id' => (int) $l['centro_custo_id'],
                'unidade_id' => $l['unidade_id'] !== null ? (int) $l['unidade_id'] : null,
                'percentual' => Dec::e4((string) $l['percentual']),
                'valor' => $vals[$i],
            ];
        }
        // Percentuais coerentes com os valores efetivamente distribuídos.
        $pcts = Dec::allocate(1_000_000, array_map(static fn (array $l): int => $l['valor'], $out));
        foreach ($out as $i => &$l) {
            $l['percentual'] = $pcts[$i];
        }
        return $out;
    }

    /**
     * Grava as linhas (já normalizadas) de um lançamento.
     * @param list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}> $linhas
     */
    public static function gravar(int $lancamentoId, array $linhas): void
    {
        foreach ($linhas as $l) {
            DB::insert('lancamentos_rateio', [
                'lancamento_id' => $lancamentoId,
                'centro_custo_id' => $l['centro_custo_id'],
                'unidade_id' => $l['unidade_id'],
                'percentual' => Dec::fromE4($l['percentual']),
                'valor' => Dec::money($l['valor']),
            ]);
        }
    }

    /**
     * Rateio para exibição/auditoria.
     * @return list<array<string,mixed>>
     */
    public static function doLancamento(int $lancamentoId): array
    {
        return DB::all(
            'SELECT r.centro_custo_id, r.unidade_id, r.percentual, r.valor, c.codigo AS cc_codigo, c.nome AS cc_nome, u.nome AS unidade_nome
             FROM lancamentos_rateio r JOIN centros_custo c ON c.id = r.centro_custo_id
             LEFT JOIN empresas_unidades u ON u.id = r.unidade_id
             WHERE r.lancamento_id = ? ORDER BY r.id',
            [$lancamentoId]
        );
    }

    /** Unidade padrão do rateio: a própria filial quando o lançamento é dela. */
    private static function unidadePadrao(int $empresaId): ?int
    {
        return Empresa::raiz($empresaId) !== $empresaId ? $empresaId : null;
    }

    /** @param list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}> $linhas */
    public static function paraAuditoria(array $linhas): array
    {
        return array_map(static fn (array $l): array => [
            'centro_custo_id' => $l['centro_custo_id'],
            'unidade_id' => $l['unidade_id'],
            'percentual' => Dec::fromE4($l['percentual']),
            'valor' => Dec::money($l['valor']),
        ], $linhas);
    }
}
