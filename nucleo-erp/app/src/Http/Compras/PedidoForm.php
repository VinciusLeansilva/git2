<?php

declare(strict_types=1);

namespace Erp\Http\Compras;

use Erp\Core\DB;
use Erp\Core\Session;
use Erp\Domain\CentrosCusto;
use Erp\Domain\Compras;
use Erp\Domain\Estoque;
use Erp\Domain\PlanoContas;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Monta os dados da tela do pedido de compra (novo, edição e retorno com erro):
 * linhas de itens com as informações do produto, parcelas e opções dos campos.
 */
final class PedidoForm
{
    /**
     * @param array<string,mixed> $c cabeçalho (compra existente ou padrões do novo)
     * @param list<array<string,mixed>> $itens linhas brutas (do banco, da sugestão ou do formulário recusado)
     * @param list<array<string,mixed>> $parcelas
     * @return array<string,mixed>
     */
    public static function dados(array $c, array $itens, array $parcelas, bool $doBanco): array
    {
        $empresa = Empresa::id();
        if (Session::hasOld()) {
            $itens = array_values(array_filter((array) Session::old('itens', []), 'is_array'));
            $parcelas = array_values(array_filter((array) Session::old('parcelas', []), 'is_array'));
            $doBanco = false;
        }
        $fornecedorId = (int) (Session::hasOld() ? Session::old('fornecedor_id', 0) : ($c['fornecedor_id'] ?? 0));
        $depositoId = (int) (Session::hasOld() ? Session::old('deposito_id', 0) : ($c['deposito_id'] ?? 0)) ?: Estoque::depositoPadrao($empresa);
        $verCustos = Auth::can('produtos.ver_custos');

        $ids = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) ($l['produto_id'] ?? 0), $itens))));
        $produtos = self::produtos($ids, $depositoId);
        $custos = $verCustos ? Compras::ultimosCustos($ids, $fornecedorId ?: null) : [];
        $linhas = [];
        foreach ($itens as $l) {
            $pid = (int) ($l['produto_id'] ?? 0);
            $p = $produtos[$pid] ?? null;
            if ($p === null) {
                if (!$doBanco && (trim((string) ($l['quantidade'] ?? '')) !== '' || trim((string) ($l['custo_unitario'] ?? '')) !== '')) {
                    $linhas[] = ['produto' => null, 'v' => self::valores($l, false, '')];
                }
                continue;
            }
            $p['custo_medio'] = $verCustos ? $p['custo_medio'] : null;
            $linhas[] = ['produto' => $p + ['custos' => $custos[$pid] ?? null], 'v' => self::valores($l, $doBanco, (string) $p['nome'])];
        }
        $formas = DB::all('SELECT id, nome FROM formas_pagamento WHERE ativo = 1 ORDER BY ordem, nome');
        $pLinhas = [];
        foreach ($parcelas as $p) {
            $pLinhas[] = [
                'vencimento' => (string) ($p['vencimento'] ?? ''),
                'valor' => $doBanco ? money_input((string) $p['valor']) : (string) ($p['valor'] ?? ''),
                'forma_pagamento_id' => (string) ($p['forma_pagamento_id'] ?? ''),
            ];
        }
        $contas = [];
        foreach (PlanoContas::analiticas($empresa, PlanoContas::TIPOS_DESPESA) as $pc) {
            $contas[(string) ($pc['grupo'] ?? 'Outras')][(int) $pc['id']] = $pc['codigo'] . ' — ' . $pc['nome'];
        }
        return [
            'linhas' => $linhas, 'parcelas' => $pLinhas, 'verCustos' => $verCustos, 'depositoId' => $depositoId,
            'fornecedorNome' => $fornecedorId > 0 ? (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$fornecedorId]) : '',
            'depositos' => DB::all('SELECT id, nome FROM depositos WHERE empresa_id = ? AND (ativo = 1 OR id = ?) ORDER BY padrao DESC, nome', [$empresa, $depositoId]),
            'contas' => $contas, 'centros' => CentrosCusto::opcoes($empresa), 'formas' => array_column($formas, 'nome', 'id'),
            'formaPadrao' => DB::val("SELECT id FROM formas_pagamento WHERE ativo = 1 AND tipo = 'BOLETO' ORDER BY ordem, id LIMIT 1"),
        ];
    }

    /**
     * Valores dos campos de uma linha: do banco (formatados) ou como o usuário digitou.
     * @param array<string,mixed> $l
     * @return array<string,string>
     */
    private static function valores(array $l, bool $doBanco, string $nomeProduto): array
    {
        if (!$doBanco) {
            $out = [];
            foreach (['produto_id', 'descricao', 'codigo_fornecedor', 'quantidade', 'custo_unitario', 'desconto', 'ipi', 'icms_st'] as $k) {
                $v = $l[$k] ?? '';
                $out[$k] = is_scalar($v) ? (string) $v : '';
            }
            return $out;
        }
        $int = static fn (mixed $v, int $escala): ?int => $v === null || $v === '' ? null : (is_int($v) ? $v : Dec::toScaled((string) $v, $escala));
        $qtd = $int($l['quantidade'] ?? null, 3);
        $custo = $int($l['custo_unitario'] ?? null, 4);
        $din = static function (mixed $v) use ($int): string {
            $c = $int($v, 2);
            return $c ? Dec::format($c, 2, 2) : '';
        };
        $desc = trim((string) ($l['descricao'] ?? ''));
        return [
            'produto_id' => (string) (int) $l['produto_id'],
            'descricao' => $desc === $nomeProduto ? '' : $desc,
            'codigo_fornecedor' => (string) ($l['codigo_fornecedor'] ?? ''),
            'quantidade' => $qtd !== null ? Dec::format($qtd, 3, 0, 3) : '',
            'custo_unitario' => $custo !== null ? Dec::format($custo, 4, 2, 4) : '',
            'desconto' => $din($l['desconto'] ?? null), 'ipi' => $din($l['ipi'] ?? null), 'icms_st' => $din($l['icms_st'] ?? null),
        ];
    }

    /**
     * Informações dos produtos das linhas (saldo no depósito, mínimo, custo médio).
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public static function produtos(array $ids, int $depositoId): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        $rows = DB::all(
            'SELECT p.id, p.codigo, p.nome, p.unidade, p.tipo, p.controla_estoque, p.estoque_minimo, COALESCE(u.fracionavel, 1) AS fracionavel,
                    s.quantidade AS saldo, s.custo_medio
             FROM produtos p LEFT JOIN unidades_medida u ON u.sigla = p.unidade
             LEFT JOIN estoque_saldos s ON s.produto_id = p.id AND s.deposito_id = ?
             WHERE p.id IN (' . DB::in($ids) . ')',
            array_merge([$depositoId], $ids)
        );
        foreach ($rows as $p) {
            $out[(int) $p['id']] = [
                'id' => (int) $p['id'], 'codigo' => (string) $p['codigo'], 'nome' => (string) $p['nome'], 'unidade' => (string) $p['unidade'],
                'tipo' => (string) $p['tipo'], 'controla_estoque' => (bool) (int) $p['controla_estoque'], 'fracionavel' => (bool) (int) $p['fracionavel'],
                'estoque' => Dec::milli((string) ($p['saldo'] ?? '0')), 'minimo' => Dec::milli((string) $p['estoque_minimo']),
                'custo_medio' => Dec::e4((string) ($p['custo_medio'] ?? '0')),
            ];
        }
        return $out;
    }
}
