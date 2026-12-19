<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Domain\Titulos;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Consultas das telas de contas a receber/pagar (números do topo e listas).
 */
final class Carteira
{
    public const SITUACOES = ['abertos' => 'Em aberto', 'vencidos' => 'Vencidos', 'proximos' => 'Próximos 7 dias', 'liquidados' => 'Liquidados', 'todos' => 'Todos'];
    public const DATAS = ['vencimento' => 'Vencimento', 'competencia' => 'Competência', 'pagamento' => 'Pagamento'];
    /** Ordenações permitidas (chave pública => expressão SQL). */
    public const ORDENS = [
        'vencimento' => 'l.data_vencimento', 'competencia' => 'l.data_competencia', 'pagamento' => 'l.data_pagamento',
        'parceiro' => 'p.nome', 'descricao' => 'l.descricao', 'documento' => 'l.documento',
        'valor' => 'l.valor_total', 'saldo' => '(l.valor_total - l.valor_liquidado)',
    ];
    public const SELECT = 'l.id, l.tipo, l.descricao, l.documento, l.parcela, l.parcelas, l.parceiro_id, p.nome AS parceiro, p.fantasia,
        l.plano_conta_id, pc.codigo AS pc_codigo, pc.nome AS pc_nome, pc.papel AS pc_papel, l.forma_pagamento_id, fp.nome AS forma, fp.tipo AS forma_tipo,
        l.conta_financeira_id, l.valor_total, l.valor_liquidado, (l.valor_total - l.valor_liquidado) AS saldo, l.data_emissao, l.data_competencia,
        l.data_vencimento, l.data_pagamento, l.status, l.estornado, l.sinal, l.origem, l.origem_id, l.observacoes, l.demo, l.versao';
    private const FROM = 'FROM lancamentos l
        LEFT JOIN parceiros p ON p.id = l.parceiro_id
        LEFT JOIN plano_contas pc ON pc.id = l.plano_conta_id
        LEFT JOIN formas_pagamento fp ON fp.id = l.forma_pagamento_id';

    /**
     * Filtros da lista lidos da URL (tudo validado; o que não reconhece é ignorado).
     * @return array{situacao:string,q:string,parceiro_id:int,parceiro_nome:string,data:string,de:string,ate:string,plano_conta_id:int,centro_custo_id:int,forma_pagamento_id:int,origem:string,financiamentos:bool}
     */
    public static function filtros(Request $req, string $tipo): array
    {
        $data = static function (string $v): string {
            $v = trim($v);
            if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
                $v = "$m[3]-$m[2]-$m[1]";
            }
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : '';
        };
        $f = [
            'situacao' => isset(self::SITUACOES[$req->query('situacao')]) ? $req->query('situacao') : 'abertos',
            'q' => mb_substr(trim($req->query('q')), 0, 80),
            'parceiro_id' => max(0, (int) $req->query('parceiro_id')),
            'parceiro_nome' => '',
            'data' => isset(self::DATAS[$req->query('data')]) ? $req->query('data') : 'vencimento',
            'de' => $data($req->query('de')),
            'ate' => $data($req->query('ate')),
            'plano_conta_id' => max(0, (int) $req->query('plano_conta_id')),
            'centro_custo_id' => max(0, (int) $req->query('centro_custo_id')),
            'forma_pagamento_id' => max(0, (int) $req->query('forma_pagamento_id')),
            'origem' => isset(Titulos::ORIGENS[$req->query('origem')]) ? $req->query('origem') : '',
            'financiamentos' => $tipo === 'PAGAR' && $req->query('financiamentos') === '1',
        ];
        if ($f['parceiro_id'] > 0) {
            $f['parceiro_nome'] = (string) (DB::val('SELECT nome FROM parceiros WHERE id = ?', [$f['parceiro_id']]) ?? '');
        }
        return $f;
    }

    /**
     * WHERE da lista (empresa ativa, tipo, centros visíveis e filtros); a situação entra só quando pedida.
     * @param array<string,mixed> $f
     * @return array{0:string,1:list<mixed>} "FROM ... WHERE ..." e parâmetros
     */
    public static function consulta(string $tipo, array $f, bool $comSituacao = true): array
    {
        $w = ['l.empresa_id = ?', 'l.tipo = ?', 'l.sinal = 1'];
        $params = [Empresa::id(), $tipo];
        if ($f['q'] !== '') {
            $w[] = '(l.descricao LIKE ? OR l.documento LIKE ? OR p.nome LIKE ? OR p.fantasia LIKE ?)';
            array_push($params, ...array_fill(0, 4, Lista::like($f['q'])));
        }
        foreach (['parceiro_id', 'plano_conta_id', 'forma_pagamento_id'] as $campo) {
            if ($f[$campo] > 0) {
                $w[] = 'l.' . $campo . ' = ?';
                $params[] = $f[$campo];
            }
        }
        if ($f['centro_custo_id'] > 0) {
            $w[] = 'EXISTS (SELECT 1 FROM lancamentos_rateio fr WHERE fr.lancamento_id = l.id AND fr.centro_custo_id = ?)';
            $params[] = $f['centro_custo_id'];
        }
        $col = 'l.data_' . $f['data'];
        if ($f['de'] !== '') {
            $w[] = $col . ' >= ?';
            $params[] = $f['de'];
        }
        if ($f['ate'] !== '') {
            $w[] = $col . ' <= ?';
            $params[] = $f['ate'];
        }
        if ($f['origem'] !== '') {
            $w[] = 'l.origem = ?';
            $params[] = $f['origem'];
        }
        if ($f['financiamentos']) {
            $contas = Titulos::contasFinanciamento();
            $w[] = $contas ? 'l.plano_conta_id IN (' . DB::in($contas) . ')' : '1 = 0';
            array_push($params, ...$contas);
        }
        if ($comSituacao) {
            [$sql, $p] = self::situacao($f['situacao']);
            $w[] = $sql;
            array_push($params, ...$p);
        }
        [$cc, $ccp] = Titulos::filtroCentros('l');
        return [self::FROM . ' WHERE ' . implode(' AND ', $w) . $cc, array_merge($params, $ccp)];
    }

    /**
     * Quantos títulos e quanto em cada aba (mesmos filtros, sem a situação).
     * @param array<string,mixed> $f
     * @return array<string,int>
     */
    public static function contagens(string $tipo, array $f): array
    {
        [$fromWhere, $params] = self::consulta($tipo, $f, false);
        $case = [];
        $p = [];
        foreach (array_keys(self::SITUACOES) as $s) {
            [$sql, $sp] = self::situacao($s);
            $case[] = "COALESCE(SUM($sql), 0) AS $s";
            array_push($p, ...$sp);
        }
        $r = DB::one('SELECT ' . implode(', ', $case) . ' ' . $fromWhere, array_merge($p, $params)) ?? [];
        return array_map('intval', $r);
    }

    /**
     * Totais do filtro inteiro (todas as páginas), em centavos.
     * @param array<string,mixed> $f
     * @return array{qtd:int,valor:int,liquidado:int,saldo:int}
     */
    public static function totais(string $tipo, array $f): array
    {
        [$fromWhere, $params] = self::consulta($tipo, $f);
        $r = DB::one('SELECT COUNT(*) n, COALESCE(SUM(l.valor_total), 0) v, COALESCE(SUM(l.valor_liquidado), 0) q,
            COALESCE(SUM(CASE WHEN l.status IN (\'ABERTO\',\'PARCIAL\') AND l.estornado = 0 THEN l.valor_total - l.valor_liquidado END), 0) s ' . $fromWhere, $params) ?? [];
        return ['qtd' => (int) ($r['n'] ?? 0), 'valor' => Dec::cents((string) ($r['v'] ?? '0')), 'liquidado' => Dec::cents((string) ($r['q'] ?? '0')), 'saldo' => Dec::cents((string) ($r['s'] ?? '0'))];
    }

    /**
     * Rótulo e link da origem de cada título (pedido de venda, compra, ordem de produção…) e da nota fiscal
     * que o originou: NF-e emitida para a venda ou NF-e do fornecedor importada na compra.
     * @param list<array<string,mixed>> $rows
     * @return array<int,array{rotulo:string,url:?string,nota:?string,nota_url:?string}> por id do título
     */
    public static function origens(array $rows): array
    {
        $ids = static function (string $origem) use ($rows): array {
            return array_values(array_unique(array_map(static fn (array $r): int => (int) $r['origem_id'],
                array_filter($rows, static fn (array $r): bool => $r['origem'] === $origem && (int) $r['origem_id'] > 0))));
        };
        $info = ['VENDA' => [], 'COMPRA' => [], 'PRODUCAO' => []];
        if ($v = $ids('VENDA')) {
            foreach (DB::all('SELECT v.id, v.numero, (SELECT CONCAT(n.id, \'|\', n.numero, \'|\', n.serie) FROM nfes n WHERE n.venda_id = v.id AND n.status = \'AUTORIZADA\' ORDER BY n.id DESC LIMIT 1) AS nota
                              FROM vendas v WHERE v.id IN (' . DB::in($v) . ')', $v) as $r) {
                $nota = $r['nota'] ? explode('|', (string) $r['nota']) : null;
                $info['VENDA'][(int) $r['id']] = ['Pedido #' . $r['numero'], $nota ? 'NF-e ' . $nota[1] . ' série ' . $nota[2] : null, $nota ? '/fiscal/nfe/' . $nota[0] : null];
            }
        }
        if ($c = $ids('COMPRA')) {
            foreach (DB::all('SELECT id, numero, nfe_numero, nfe_serie FROM compras WHERE id IN (' . DB::in($c) . ')', $c) as $r) {
                $info['COMPRA'][(int) $r['id']] = ['Compra #' . $r['numero'], $r['nfe_numero'] ? 'NF-e ' . $r['nfe_numero'] . ($r['nfe_serie'] !== null ? ' série ' . $r['nfe_serie'] : '') . ' do fornecedor' : null, null];
            }
        }
        if ($o = $ids('PRODUCAO')) {
            foreach (DB::all('SELECT id, numero FROM producao_ordens WHERE id IN (' . DB::in($o) . ')', $o) as $r) {
                $info['PRODUCAO'][(int) $r['id']] = ['OP #' . $r['numero'], null, null];
            }
        }
        $links = ['VENDA' => ['/vendas/', 'vendas.ver'], 'COMPRA' => ['/compras/', 'compras.ver'], 'PRODUCAO' => ['/producao/ordens/', 'producao.ver']];
        $out = [];
        foreach ($rows as $r) {
            $origem = (string) $r['origem'];
            $oid = (int) $r['origem_id'];
            if (isset($links[$origem]) && $oid > 0) {
                [$rotulo, $nota, $notaUrl] = $info[$origem][$oid] ?? [Titulos::ORIGENS[$origem] . ' #' . $oid, null, null];
                $out[(int) $r['id']] = ['rotulo' => $rotulo, 'url' => Auth::can($links[$origem][1]) ? $links[$origem][0] . $oid : null,
                    'nota' => $nota, 'nota_url' => $notaUrl !== null && Auth::can('fiscal.ver') ? $notaUrl : null];
            } elseif ($origem !== 'MANUAL') {
                $out[(int) $r['id']] = ['rotulo' => Titulos::ORIGENS[$origem] ?? ucfirst(mb_strtolower($origem)), 'url' => null, 'nota' => null, 'nota_url' => null];
            }
        }
        return $out;
    }

    /**
     * Baixas do título (as estornadas trazem a data e o motivo do estorno).
     * @return list<array<string,mixed>>
     */
    public static function baixas(int $lancamentoId): array
    {
        return DB::all(
            'SELECT q.id, q.data_pagamento, q.valor, q.juros, q.multa, q.desconto, q.taxa, q.valor_movimentado, q.estornada, q.lote, q.conciliado,
                    q.observacao, q.criado_em, c.nome AS conta, f.nome AS forma, u.nome AS usuario,
                    e.data_pagamento AS estorno_data, e.observacao AS estorno_obs, ue.nome AS estorno_usuario
             FROM lancamentos_liquidacoes q
             JOIN contas_financeiras c ON c.id = q.conta_financeira_id
             LEFT JOIN formas_pagamento f ON f.id = q.forma_pagamento_id
             LEFT JOIN usuarios u ON u.id = q.criado_por
             LEFT JOIN lancamentos_liquidacoes e ON e.estorno_de_id = q.id
             LEFT JOIN usuarios ue ON ue.id = e.criado_por
             WHERE q.lancamento_id = ? AND q.sinal = 1
             ORDER BY q.data_pagamento, q.id',
            [$lancamentoId]
        );
    }

    /** @return array{0:string,1:list<mixed>} condição SQL de cada aba */
    private static function situacao(string $s): array
    {
        $hoje = date('Y-m-d');
        $aberto = "l.status IN ('ABERTO','PARCIAL') AND l.estornado = 0";
        return match ($s) {
            'vencidos' => ["($aberto AND l.data_vencimento < ?)", [$hoje]],
            'proximos' => ["($aberto AND l.data_vencimento BETWEEN ? AND ?)", [$hoje, date('Y-m-d', (int) strtotime('+7 days'))]],
            'liquidados' => ["(l.status = 'LIQUIDADO' AND l.estornado = 0)", []],
            'todos' => ['(1 = 1)', []],
            default => ["($aberto)", []],
        };
    }

    /**
     * Números do topo das listas: em aberto, vencido, próximos 7 dias, realizado no mês e (a pagar) financiamentos.
     * @return array<string,mixed>
     */
    public static function resumo(string $tipo): array
    {
        $empresaId = Empresa::id();
        $hoje = date('Y-m-d');
        $sete = date('Y-m-d', (int) strtotime('+7 days'));
        [$cc, $ccp] = Titulos::filtroCentros('l');
        $abertos = "l.empresa_id = ? AND l.tipo = ? AND l.status IN ('ABERTO','PARCIAL') AND l.sinal = 1 AND l.estornado = 0";
        $r = DB::one(
            "SELECT COUNT(*) n, COALESCE(SUM(l.valor_total - l.valor_liquidado), 0) aberto,
                    COALESCE(SUM(CASE WHEN l.data_vencimento < ? THEN l.valor_total - l.valor_liquidado END), 0) vencido,
                    COALESCE(SUM(l.data_vencimento < ?), 0) qv, MIN(CASE WHEN l.data_vencimento < ? THEN l.data_vencimento END) mais_antigo,
                    COALESCE(SUM(CASE WHEN l.data_vencimento BETWEEN ? AND ? THEN l.valor_total - l.valor_liquidado END), 0) prox,
                    COALESCE(SUM(l.data_vencimento BETWEEN ? AND ?), 0) qp
             FROM lancamentos l WHERE $abertos" . $cc,
            array_merge([$hoje, $hoje, $hoje, $hoje, $sete, $hoje, $sete, $empresaId, $tipo], $ccp)
        ) ?? [];
        $mes = DB::one(
            'SELECT COUNT(DISTINCT q.lancamento_id) n, COALESCE(SUM(q.sinal * q.valor_movimentado), 0) v
             FROM lancamentos_liquidacoes q JOIN lancamentos l ON l.id = q.lancamento_id
             WHERE l.empresa_id = ? AND l.tipo = ? AND q.data_pagamento BETWEEN ? AND ?' . $cc,
            array_merge([$empresaId, $tipo, date('Y-m-01'), $hoje], $ccp)
        ) ?? [];
        $out = [
            'aberto' => Dec::cents((string) ($r['aberto'] ?? '0')), 'qtd' => (int) ($r['n'] ?? 0),
            'vencido' => Dec::cents((string) ($r['vencido'] ?? '0')), 'qtd_vencido' => (int) ($r['qv'] ?? 0), 'mais_antigo' => $r['mais_antigo'] ?? null,
            'proximos' => Dec::cents((string) ($r['prox'] ?? '0')), 'qtd_proximos' => (int) ($r['qp'] ?? 0),
            'mes' => Dec::cents((string) ($mes['v'] ?? '0')), 'qtd_mes' => (int) ($mes['n'] ?? 0),
            'financiamento' => null,
        ];
        $contas = $tipo === 'PAGAR' ? Titulos::contasFinanciamento($empresaId) : [];
        if ($contas) {
            $in = DB::in($contas);
            $prox = DB::val("SELECT MIN(l.data_vencimento) FROM lancamentos l WHERE $abertos AND l.plano_conta_id IN ($in)" . $cc, array_merge([$empresaId, $tipo], $contas, $ccp));
            if ($prox) {
                $f = DB::one(
                    "SELECT COALESCE(SUM(CASE WHEN l.data_vencimento = ? THEN l.valor_total - l.valor_liquidado END), 0) prox_valor,
                            COALESCE(SUM(CASE WHEN l.data_vencimento = ? AND pc.papel = 'emprestimos' THEN l.valor_total - l.valor_liquidado END), 0) prox_amort,
                            COALESCE(SUM(CASE WHEN l.data_vencimento < ? THEN l.valor_total - l.valor_liquidado END), 0) vencido,
                            COALESCE(SUM(CASE WHEN pc.papel = 'emprestimos' THEN l.valor_total - l.valor_liquidado END), 0) saldo_devedor,
                            COALESCE(SUM(pc.papel = 'emprestimos'), 0) parcelas
                     FROM lancamentos l JOIN plano_contas pc ON pc.id = l.plano_conta_id
                     WHERE $abertos AND l.plano_conta_id IN ($in)" . $cc,
                    array_merge([(string) $prox, (string) $prox, $hoje, $empresaId, $tipo], $contas, $ccp)
                ) ?? [];
                $valorProx = Dec::cents((string) ($f['prox_valor'] ?? '0'));
                $amort = Dec::cents((string) ($f['prox_amort'] ?? '0'));
                $out['financiamento'] = [
                    'proximo_vencimento' => (string) $prox, 'proximo_valor' => $valorProx, 'proximo_amortizacao' => $amort, 'proximo_juros' => $valorProx - $amort,
                    'parcelas' => (int) ($f['parcelas'] ?? 0), 'saldo_devedor' => Dec::cents((string) ($f['saldo_devedor'] ?? '0')),
                    'vencido' => Dec::cents((string) ($f['vencido'] ?? '0')),
                ];
            }
        }
        return $out;
    }
}
