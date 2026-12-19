<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Support\Dec;

/**
 * Estoque por produto e depósito com custo médio ponderado móvel.
 *
 * - Entrada: novo custo médio = (saldo × custo atual + qtd × custo da entrada) ÷ (saldo + qtd);
 *   se o saldo anterior for zero ou negativo, o custo médio passa a ser o custo da entrada.
 * - Saída: baixa pelo custo médio vigente (que não muda).
 * - O kardex (estoque_movimentos) é imutável: correções são estornos.
 * Quantidades em milésimos (escala 3), custos unitários em escala 4, totais em centavos.
 */
final class Estoque
{
    public const TIPOS = [
        'ENTRADA' => 'Entrada', 'SAIDA' => 'Saída', 'AJUSTE_ENTRADA' => 'Ajuste (entrada)', 'AJUSTE_SAIDA' => 'Ajuste (saída)',
        'TRANSFERENCIA_ENTRADA' => 'Transferência recebida', 'TRANSFERENCIA_SAIDA' => 'Transferência enviada',
        'INVENTARIO' => 'Inventário', 'DEVOLUCAO_VENDA' => 'Devolução de venda', 'DEVOLUCAO_COMPRA' => 'Devolução de compra', 'ESTORNO' => 'Estorno',
    ];

    /** Janela do giro (consumo médio, dias de cobertura, "sem giro"). */
    public const GIRO_DIAS = 90;

    /** Rótulo amigável da origem do movimento no kardex. */
    public const ORIGENS = [
        'COMPRA' => 'Compra', 'VENDA' => 'Venda', 'PRODUCAO' => 'Ordem de produção', 'CONSUMO' => 'Consumo na produção',
        'AJUSTE' => 'Ajuste manual', 'TRANSFERENCIA' => 'Transferência', 'INVENTARIO' => 'Inventário', 'MANUAL' => 'Lançamento manual',
    ];

    /** Origens que se estornam pela tela de estoque; as demais se desfazem no documento de origem (compra, venda, OP...). */
    public const ESTORNAVEIS = ['AJUSTE', 'TRANSFERENCIA', 'MANUAL'];

    public static function origemRotulo(string $origem): string
    {
        return self::ORIGENS[$origem] ?? ucfirst(mb_strtolower(str_replace('_', ' ', $origem)));
    }

    /** Tela do documento que originou o movimento (null quando não há). */
    public static function origemLink(string $origem, ?int $origemId): ?string
    {
        if ($origemId === null || $origemId <= 0) {
            return null;
        }
        return match ($origem) {
            'COMPRA' => '/compras/' . $origemId,
            'VENDA' => '/vendas/' . $origemId,
            'PRODUCAO' => '/producao/ordens/' . $origemId,
            'INVENTARIO' => '/estoque/inventarios/' . $origemId,
            default => null,
        };
    }

    /**
     * Tabela derivada (produto_id, consumo) com o consumo líquido nos últimos GIRO_DIAS dias:
     * saídas por venda, requisição da produção (PRODUCAO) e consumo (CONSUMO), menos os estornos dessas saídas.
     * Transferências, ajustes e inventário não contam como giro.
     * @param list<int> $depositos
     * @return array{0:string,1:list<mixed>} SQL e parâmetros
     */
    public static function sqlConsumo(array $depositos, ?string $desde = null): array
    {
        $desde ??= date('Y-m-d', (int) strtotime('-' . self::GIRO_DIAS . ' days'));
        $sql = 'SELECT m.produto_id, -SUM(m.quantidade) AS consumo FROM estoque_movimentos m
                LEFT JOIN estoque_movimentos o ON o.id = m.estorno_de_id
                WHERE m.deposito_id IN (' . DB::in($depositos) . ")
                  AND ((m.tipo = 'SAIDA' AND m.data >= ?) OR (m.tipo = 'ESTORNO' AND o.tipo = 'SAIDA' AND o.data >= ?))
                GROUP BY m.produto_id";
        return [$sql, array_merge(array_map('intval', $depositos), [$desde, $desde])];
    }

    /**
     * Registra um movimento. $qtdMilli > 0 = entrada (exige $custoE4); < 0 = saída (pelo custo médio).
     * @return array{movimento_id:int,custo_unitario:int,custo_total:int,saldo:int,custo_medio:int}|null null se o produto não controla estoque
     */
    public static function movimentar(
        int $produtoId,
        int $depositoId,
        int $qtdMilli,
        string $tipo,
        ?int $custoE4 = null,
        string $origem = 'MANUAL',
        ?int $origemId = null,
        ?string $documento = null,
        ?string $observacao = null,
        ?string $data = null,
        ?int $estornoDeId = null,
        bool $permitirNegativo = false,
    ): ?array {
        if ($qtdMilli === 0) {
            throw new \InvalidArgumentException('Quantidade zero não gera movimento.');
        }
        if (!isset(self::TIPOS[$tipo])) {
            throw new \InvalidArgumentException('Tipo de movimento inválido: ' . $tipo);
        }
        $data ??= date('Y-m-d H:i:s');
        return DB::tx(static function () use ($produtoId, $depositoId, $qtdMilli, $tipo, $custoE4, $origem, $origemId, $documento, $observacao, $data, $estornoDeId, $permitirNegativo): ?array {
            $produto = DB::one('SELECT id, nome, codigo, tipo, controla_estoque, custo_referencia FROM produtos WHERE id = ?', [$produtoId]);
            if (!$produto) {
                throw new HttpException(404, 'Produto não encontrado.');
            }
            if ($produto['tipo'] === 'SERVICO' || !(int) $produto['controla_estoque']) {
                return null;
            }
            $deposito = DB::one('SELECT id, empresa_id, nome FROM depositos WHERE id = ?', [$depositoId]);
            if (!$deposito) {
                throw new HttpException(404, 'Depósito não encontrado.');
            }
            $empresaId = (int) $deposito['empresa_id'];
            Periodo::assertAberto($data, $empresaId, 'data', 'Data do movimento de estoque');

            DB::exec('INSERT IGNORE INTO estoque_saldos (produto_id, deposito_id) VALUES (?, ?)', [$produtoId, $depositoId]);
            $saldo = DB::one('SELECT quantidade, custo_medio FROM estoque_saldos WHERE produto_id = ? AND deposito_id = ? FOR UPDATE', [$produtoId, $depositoId]);
            $qtdAtual = Dec::milli((string) $saldo['quantidade']);
            $custoAtual = Dec::e4((string) $saldo['custo_medio']);
            if ($custoAtual === 0) {
                $custoAtual = Dec::e4((string) $produto['custo_referencia']);
            }
            $novaQtd = $qtdAtual + $qtdMilli;

            if ($qtdMilli > 0) {
                if ($custoE4 === null || $custoE4 < 0) {
                    throw new \InvalidArgumentException('Entrada de estoque exige custo unitário.');
                }
                $custoUnit = $custoE4;
                if ($qtdAtual <= 0) {
                    $novoCusto = $custoE4;
                } else {
                    $valorAtual = Dec::mul($qtdAtual, $custoAtual);
                    $valorEntrada = Dec::mul($qtdMilli, $custoE4);
                    $novoCusto = Dec::mulDiv($valorAtual + $valorEntrada, 1, $novaQtd);
                }
            } else {
                $negativo = $permitirNegativo || Settings::bool('estoque_permite_negativo');
                if (!$negativo && $novaQtd < 0) {
                    throw ValidationException::one('estoque', sprintf(
                        'Estoque insuficiente de "%s" no depósito %s: disponível %s, necessário %s.',
                        $produto['nome'], $deposito['nome'], Dec::format(max(0, $qtdAtual), 3, 0), Dec::format(-$qtdMilli, 3, 0)
                    ));
                }
                $custoUnit = $custoE4 ?? $custoAtual;
                $novoCusto = $custoAtual;
            }
            $custoTotal = Dec::mulDiv(abs($qtdMilli), $custoUnit, 100000);

            DB::exec(
                'UPDATE estoque_saldos SET quantidade = ?, custo_medio = ?, ' . ($qtdMilli > 0 ? 'ultima_entrada_em' : 'ultima_saida_em') . ' = ? WHERE produto_id = ? AND deposito_id = ?',
                [Dec::qty($novaQtd), Dec::fromE4($novoCusto), $data, $produtoId, $depositoId]
            );
            $movId = DB::insert('estoque_movimentos', [
                'empresa_id' => $empresaId,
                'produto_id' => $produtoId,
                'deposito_id' => $depositoId,
                'data' => $data,
                'tipo' => $tipo,
                'quantidade' => Dec::qty($qtdMilli),
                'custo_unitario' => Dec::fromE4($custoUnit),
                'custo_total' => Dec::money($custoTotal),
                'saldo_quantidade' => Dec::qty($novaQtd),
                'custo_medio' => Dec::fromE4($novoCusto),
                'origem' => $origem,
                'origem_id' => $origemId,
                'documento' => $documento !== null ? mb_substr($documento, 0, 60) : null,
                'observacao' => $observacao !== null ? mb_substr($observacao, 0, 255) : null,
                'estorno_de_id' => $estornoDeId,
                'criado_por' => Auth::id(),
            ]);
            return ['movimento_id' => $movId, 'custo_unitario' => $custoUnit, 'custo_total' => $custoTotal, 'saldo' => $novaQtd, 'custo_medio' => $novoCusto];
        });
    }

    /**
     * Estorna um movimento: devolve a quantidade pelo mesmo custo do movimento original.
     * O estorno de uma entrada retira o valor que ela agregou ao custo médio.
     */
    public static function estornar(int $movimentoId, string $motivo, ?string $data = null): ?array
    {
        return DB::tx(static function () use ($movimentoId, $motivo, $data): ?array {
            $m = DB::one('SELECT * FROM estoque_movimentos WHERE id = ? FOR UPDATE', [$movimentoId]);
            if (!$m) {
                throw new HttpException(404, 'Movimento não encontrado.');
            }
            if ((int) DB::val('SELECT COUNT(*) FROM estoque_movimentos WHERE estorno_de_id = ?', [$movimentoId]) > 0) {
                throw ValidationException::one('movimento', 'Este movimento já foi estornado.');
            }
            if ($m['estorno_de_id'] !== null) {
                throw ValidationException::one('movimento', 'Não é possível estornar um estorno.');
            }
            $qtd = -Dec::milli((string) $m['quantidade']);
            $custo = Dec::e4((string) $m['custo_unitario']);
            $data ??= Periodo::dataEstorno((int) $m['empresa_id']) . ' ' . date('H:i:s');
            if ($qtd < 0) {
                // Estorno de entrada: retira o valor agregado e recalcula o médio do que sobrar.
                DB::exec('INSERT IGNORE INTO estoque_saldos (produto_id, deposito_id) VALUES (?, ?)', [$m['produto_id'], $m['deposito_id']]);
                $s = DB::one('SELECT quantidade, custo_medio FROM estoque_saldos WHERE produto_id = ? AND deposito_id = ? FOR UPDATE', [$m['produto_id'], $m['deposito_id']]);
                $q0 = Dec::milli((string) $s['quantidade']);
                $c0 = Dec::e4((string) $s['custo_medio']);
                $q1 = $q0 + $qtd;
                $novoCusto = $q1 > 0 ? max(0, Dec::mulDiv(Dec::mul($q0, $c0) - Dec::mul(-$qtd, $custo), 1, $q1)) : $c0;
                $r = self::movimentar((int) $m['produto_id'], (int) $m['deposito_id'], $qtd, 'ESTORNO', $custo, (string) $m['origem'], $m['origem_id'] !== null ? (int) $m['origem_id'] : null,
                    $m['documento'], 'Estorno: ' . $motivo, $data, $movimentoId, true);
                if ($r !== null) {
                    DB::exec('UPDATE estoque_saldos SET custo_medio = ? WHERE produto_id = ? AND deposito_id = ?', [Dec::fromE4($novoCusto), $m['produto_id'], $m['deposito_id']]);
                    DB::exec('UPDATE estoque_movimentos SET custo_medio = ? WHERE id = ?', [Dec::fromE4($novoCusto), $r['movimento_id']]);
                    $r['custo_medio'] = $novoCusto;
                }
            } else {
                $r = self::movimentar((int) $m['produto_id'], (int) $m['deposito_id'], $qtd, 'ESTORNO', $custo, (string) $m['origem'], $m['origem_id'] !== null ? (int) $m['origem_id'] : null,
                    $m['documento'], 'Estorno: ' . $motivo, $data, $movimentoId, true);
            }
            Audit::record('estoque_movimentos', $movimentoId, 'ESTORNAR', null, ['estorno_id' => $r['movimento_id'] ?? null], $motivo, (int) $m['empresa_id']);
            return $r;
        });
    }

    /** Ajuste manual (perda, quebra, sobra) com reflexo gerencial: perdas viram custo, sobras viram ganho. */
    public static function ajustar(int $produtoId, int $depositoId, int $qtdMilli, string $motivo, ?int $custoE4 = null, string $origem = 'AJUSTE', ?int $origemId = null): ?array
    {
        $motivo = \Erp\Platform\Repo::motivo($motivo);
        return DB::tx(static function () use ($produtoId, $depositoId, $qtdMilli, $motivo, $custoE4, $origem, $origemId): ?array {
            if ($qtdMilli > 0 && $custoE4 === null) {
                $custoE4 = self::custoMedio($produtoId, $depositoId);
            }
            $r = self::movimentar($produtoId, $depositoId, $qtdMilli, $qtdMilli > 0 ? 'AJUSTE_ENTRADA' : 'AJUSTE_SAIDA', $qtdMilli > 0 ? $custoE4 : null, $origem, $origemId, null, $motivo, null, null, true);
            if ($r && $r['custo_total'] > 0) {
                $empresaId = (int) DB::val('SELECT empresa_id FROM depositos WHERE id = ?', [$depositoId]);
                $produto = (string) DB::val('SELECT nome FROM produtos WHERE id = ?', [$produtoId]);
                $conta = PlanoContas::papelOuNull($qtdMilli < 0 ? 'perdas_estoque' : 'sobras_estoque', $empresaId);
                if ($conta !== null) {
                    Titulos::criar([
                        'empresa_id' => $empresaId,
                        'tipo' => 'PROVISAO',
                        'natureza' => $qtdMilli < 0 ? 'D' : 'C',
                        'descricao' => ($qtdMilli < 0 ? 'Perda de estoque: ' : 'Sobra de estoque: ') . $produto,
                        'plano_conta_id' => $conta,
                        'valor_total' => $r['custo_total'],
                        'data_competencia' => date('Y-m-d'),
                        'origem' => 'ESTOQUE',
                        'origem_id' => $r['movimento_id'],
                        'observacoes' => $motivo,
                    ], false);
                }
            }
            Audit::record('estoque_movimentos', $r['movimento_id'] ?? null, 'AJUSTAR', null, ['produto_id' => $produtoId, 'deposito_id' => $depositoId, 'quantidade' => Dec::qty($qtdMilli)], $motivo);
            return $r;
        });
    }

    /** Transferência entre depósitos da mesma empresa, pelo custo médio da origem. */
    public static function transferir(int $produtoId, int $origemId, int $destinoId, int $qtdMilli, ?string $observacao = null): void
    {
        if ($qtdMilli <= 0) {
            throw ValidationException::one('quantidade', 'Informe uma quantidade positiva.');
        }
        if ($origemId === $destinoId) {
            throw ValidationException::one('deposito_destino_id', 'Escolha um depósito de destino diferente da origem.');
        }
        DB::tx(static function () use ($produtoId, $origemId, $destinoId, $qtdMilli, $observacao): void {
            $emps = DB::col('SELECT DISTINCT empresa_id FROM depositos WHERE id IN (?, ?)', [$origemId, $destinoId]);
            if (count($emps) !== 1) {
                throw ValidationException::one('deposito_destino_id', 'Transferências entre empresas diferentes exigem nota fiscal; use uma venda/compra entre as empresas.');
            }
            $doc = 'TRF-' . date('YmdHis');
            $saida = self::movimentar($produtoId, $origemId, -$qtdMilli, 'TRANSFERENCIA_SAIDA', null, 'TRANSFERENCIA', null, $doc, $observacao);
            if ($saida !== null) {
                self::movimentar($produtoId, $destinoId, $qtdMilli, 'TRANSFERENCIA_ENTRADA', $saida['custo_unitario'], 'TRANSFERENCIA', $saida['movimento_id'], $doc, $observacao);
            }
        });
    }

    public static function reservar(int $produtoId, int $depositoId, int $qtdMilli): void
    {
        if ($qtdMilli === 0) {
            return;
        }
        DB::exec('INSERT IGNORE INTO estoque_saldos (produto_id, deposito_id) VALUES (?, ?)', [$produtoId, $depositoId]);
        DB::exec(
            'UPDATE estoque_saldos SET reservado = GREATEST(0, reservado + ?) WHERE produto_id = ? AND deposito_id = ?',
            [Dec::qty($qtdMilli), $produtoId, $depositoId]
        );
    }

    public static function custoMedio(int $produtoId, int $depositoId): int
    {
        $c = DB::val('SELECT custo_medio FROM estoque_saldos WHERE produto_id = ? AND deposito_id = ?', [$produtoId, $depositoId]);
        $e4 = $c !== null ? Dec::e4((string) $c) : 0;
        if ($e4 === 0) {
            $e4 = Dec::e4((string) (DB::val('SELECT custo_referencia FROM produtos WHERE id = ?', [$produtoId]) ?? '0'));
        }
        return $e4;
    }

    /** @return array{quantidade:int,reservado:int,disponivel:int,custo_medio:int} */
    public static function saldo(int $produtoId, int $depositoId): array
    {
        $s = DB::one('SELECT quantidade, reservado, custo_medio FROM estoque_saldos WHERE produto_id = ? AND deposito_id = ?', [$produtoId, $depositoId]);
        $q = $s ? Dec::milli((string) $s['quantidade']) : 0;
        $r = $s ? Dec::milli((string) $s['reservado']) : 0;
        return ['quantidade' => $q, 'reservado' => $r, 'disponivel' => $q - $r, 'custo_medio' => $s ? Dec::e4((string) $s['custo_medio']) : 0];
    }

    /** Depósito padrão da empresa ativa (cria um se não houver). */
    public static function depositoPadrao(?int $empresaId = null): int
    {
        $empresaId ??= Empresa::id();
        $id = DB::val('SELECT id FROM depositos WHERE empresa_id = ? AND ativo = 1 ORDER BY padrao DESC, id LIMIT 1', [$empresaId]);
        if ($id) {
            return (int) $id;
        }
        return DB::insert('depositos', ['empresa_id' => $empresaId, 'nome' => 'Depósito principal', 'padrao' => 1]);
    }
}
