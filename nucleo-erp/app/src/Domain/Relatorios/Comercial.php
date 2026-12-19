<?php

declare(strict_types=1);

namespace Erp\Domain\Relatorios;

use Erp\Core\DB;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Relatórios comerciais da ferramentaria: faturamento (período, cliente, tipo, vendedor), curva ABC,
 * propostas técnicas (conversão) e carteira de pedidos em aberto. Valores em centavos; percentuais em escala 4.
 * "Faturado" = pedidos FATURADO/ENTREGUE pela data de faturamento (ou emissão, se faltar).
 */
final class Comercial
{
    private const FATURADO = "v.status IN ('FATURADO','ENTREGUE')";
    private const DATA = 'DATE(COALESCE(v.data_faturamento, v.data_emissao))';

    /** @return list<array{chave:string,rotulo:string,qtd:int,total:int}> */
    public static function porPeriodo(string $de, string $ate, string $agrupar = 'mes'): array
    {
        $expr = match ($agrupar) {
            'dia' => self::DATA,
            'semana' => "DATE_SUB(" . self::DATA . ", INTERVAL WEEKDAY(" . self::DATA . ") DAY)",
            default => "DATE_FORMAT(" . self::DATA . ", '%Y-%m-01')",
        };
        $rows = DB::all("SELECT $expr AS chave, COUNT(*) AS qtd, COALESCE(SUM(v.total), 0) AS total FROM vendas v
                          WHERE v.empresa_id = ? AND " . self::FATURADO . ' AND ' . self::DATA . " BETWEEN ? AND ? GROUP BY chave ORDER BY chave",
            [Empresa::id(), $de, $ate]);
        return array_map(static fn (array $r): array => [
            'chave' => (string) $r['chave'], 'qtd' => (int) $r['qtd'], 'total' => Dec::cents((string) $r['total']),
            'rotulo' => match ($agrupar) {
                'dia' => d((string) $r['chave']),
                'semana' => 'Semana de ' . d((string) $r['chave']),
                default => mes_nome((int) substr((string) $r['chave'], 5, 2)) . '/' . substr((string) $r['chave'], 0, 4),
            },
        ], $rows);
    }

    /**
     * Ranking de clientes com recência, frequência e valor (RFV).
     * @return list<array{id:int,nome:string,qtd:int,total:int,ticket:int,ultima:string,dias:int,participacao:int}>
     */
    public static function porCliente(string $de, string $ate): array
    {
        $rows = DB::all('SELECT v.cliente_id AS id, COALESCE(p.nome, MAX(v.cliente_nome), \'Consumidor\') AS nome, COUNT(*) AS qtd, SUM(v.total) AS total,
                                MAX(' . self::DATA . ') AS ultima
                           FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id
                          WHERE v.empresa_id = ? AND ' . self::FATURADO . ' AND ' . self::DATA . ' BETWEEN ? AND ?
                          GROUP BY v.cliente_id, p.nome ORDER BY total DESC', [Empresa::id(), $de, $ate]);
        $out = [];
        foreach ($rows as $r) {
            $t = Dec::cents((string) $r['total']);
            $out[] = ['id' => (int) $r['id'], 'nome' => (string) $r['nome'], 'qtd' => (int) $r['qtd'], 'total' => $t,
                'ticket' => intdiv($t, max(1, (int) $r['qtd'])), 'ultima' => (string) $r['ultima'],
                'dias' => (int) floor((strtotime(date('Y-m-d')) - strtotime((string) $r['ultima'])) / 86400), 'participacao' => 0];
        }
        return self::participacao($out);
    }

    /**
     * Faturamento por tipo (categoria do produto: moldes, componentes, serviços...), pelo valor dos itens.
     * @return list<array{nome:string,qtd:int,total:int,participacao:int}>
     */
    public static function porTipo(string $de, string $ate): array
    {
        $rows = DB::all("SELECT COALESCE(c.nome, CASE pr.tipo WHEN 'SERVICO' THEN 'Serviços' ELSE 'Sem categoria' END) AS nome,
                                COUNT(DISTINCT v.id) AS qtd, SUM(i.total) AS total
                           FROM vendas v JOIN vendas_itens i ON i.venda_id = v.id LEFT JOIN produtos pr ON pr.id = i.produto_id
                           LEFT JOIN categorias_produto c ON c.id = pr.categoria_id
                          WHERE v.empresa_id = ? AND " . self::FATURADO . ' AND ' . self::DATA . ' BETWEEN ? AND ?
                          GROUP BY nome ORDER BY total DESC', [Empresa::id(), $de, $ate]);
        return self::participacao(array_map(static fn (array $r): array => ['nome' => (string) $r['nome'], 'qtd' => (int) $r['qtd'],
            'total' => Dec::cents((string) $r['total']), 'participacao' => 0], $rows));
    }

    /** @return list<array{id:int,nome:string,qtd:int,total:int,comissao:int,ticket:int,participacao:int}> */
    public static function porVendedor(string $de, string $ate): array
    {
        $rows = DB::all('SELECT v.vendedor_id AS id, COALESCE(u.nome, \'Sem vendedor\') AS nome, COUNT(*) AS qtd, SUM(v.total) AS total, SUM(v.comissao_valor) AS comissao
                           FROM vendas v LEFT JOIN usuarios u ON u.id = v.vendedor_id
                          WHERE v.empresa_id = ? AND ' . self::FATURADO . ' AND ' . self::DATA . ' BETWEEN ? AND ?
                          GROUP BY v.vendedor_id, u.nome ORDER BY total DESC', [Empresa::id(), $de, $ate]);
        return self::participacao(array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'nome' => (string) $r['nome'], 'qtd' => (int) $r['qtd'],
            'total' => $t = Dec::cents((string) $r['total']), 'comissao' => Dec::cents((string) ($r['comissao'] ?? '0')),
            'ticket' => intdiv($t, max(1, (int) $r['qtd'])), 'participacao' => 0], $rows));
    }

    /**
     * Curva ABC por produto/serviço: participações somam exatamente 100% (maior resto); a classe vem do
     * acumulado ANTES do item (A até 80%, B até 95%, C o resto) — assim o item que cruza 80% ainda é A.
     * @return list<array{id:int,codigo:string,nome:string,quantidade:int,total:int,participacao:int,acumulado:int,classe:string}>
     */
    public static function abc(string $de, string $ate): array
    {
        $rows = DB::all('SELECT i.produto_id AS id, COALESCE(p.codigo, \'—\') AS codigo, COALESCE(p.nome, MAX(i.descricao)) AS nome,
                                SUM(i.quantidade) AS quantidade, SUM(i.total) AS total
                           FROM vendas v JOIN vendas_itens i ON i.venda_id = v.id LEFT JOIN produtos p ON p.id = i.produto_id
                          WHERE v.empresa_id = ? AND ' . self::FATURADO . ' AND ' . self::DATA . ' BETWEEN ? AND ?
                          GROUP BY i.produto_id, p.codigo, p.nome HAVING total > 0 ORDER BY total DESC, nome', [Empresa::id(), $de, $ate]);
        $itens = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'codigo' => (string) $r['codigo'], 'nome' => (string) $r['nome'],
            'quantidade' => Dec::milli((string) $r['quantidade']), 'total' => Dec::cents((string) $r['total']), 'participacao' => 0, 'acumulado' => 0, 'classe' => 'C'], $rows);
        $itens = self::participacao($itens);
        $acum = 0;
        foreach ($itens as &$it) {
            $it['classe'] = $acum < 800_000 ? 'A' : ($acum < 950_000 ? 'B' : 'C');
            $acum += $it['participacao'];
            $it['acumulado'] = $acum;
        }
        return $itens;
    }

    /**
     * Propostas técnicas emitidas no período: quantas viraram pedido, perdidas (com motivo) e abertas.
     * @return array{emitidas:int,valor:int,ganhas:int,valor_ganho:int,perdidas:int,valor_perdido:int,abertas:int,valor_aberto:int,conversao:int,motivos:list<array{motivo:string,qtd:int,valor:int}>}
     */
    public static function propostas(string $de, string $ate): array
    {
        $r = DB::one("SELECT COUNT(*) AS emitidas, COALESCE(SUM(v.total), 0) AS valor,
                             COALESCE(SUM(v.status IN ('APROVADO','FATURADO','ENTREGUE')), 0) AS ganhas,
                             COALESCE(SUM(CASE WHEN v.status IN ('APROVADO','FATURADO','ENTREGUE') THEN v.total END), 0) AS valor_ganho,
                             COALESCE(SUM(v.status = 'PERDIDO'), 0) AS perdidas, COALESCE(SUM(CASE WHEN v.status = 'PERDIDO' THEN v.total END), 0) AS valor_perdido,
                             COALESCE(SUM(v.status = 'ORCAMENTO'), 0) AS abertas, COALESCE(SUM(CASE WHEN v.status = 'ORCAMENTO' THEN v.total END), 0) AS valor_aberto
                        FROM vendas v WHERE v.empresa_id = ? AND v.tipo = 'ORCAMENTO' AND v.data_emissao BETWEEN ? AND ?", [Empresa::id(), $de, $ate]) ?? [];
        $decididas = (int) $r['ganhas'] + (int) $r['perdidas'];
        $motivos = DB::all("SELECT COALESCE(NULLIF(TRIM(v.motivo_perda), ''), 'Sem motivo informado') AS motivo, COUNT(*) AS qtd, SUM(v.total) AS valor
                              FROM vendas v WHERE v.empresa_id = ? AND v.tipo = 'ORCAMENTO' AND v.status = 'PERDIDO' AND v.data_emissao BETWEEN ? AND ?
                             GROUP BY motivo ORDER BY qtd DESC, valor DESC LIMIT 20", [Empresa::id(), $de, $ate]);
        return [
            'emitidas' => (int) $r['emitidas'], 'valor' => Dec::cents((string) $r['valor']),
            'ganhas' => (int) $r['ganhas'], 'valor_ganho' => Dec::cents((string) $r['valor_ganho']),
            'perdidas' => (int) $r['perdidas'], 'valor_perdido' => Dec::cents((string) $r['valor_perdido']),
            'abertas' => (int) $r['abertas'], 'valor_aberto' => Dec::cents((string) $r['valor_aberto']),
            'conversao' => $decididas > 0 ? Dec::mulDiv((int) $r['ganhas'], 1_000_000, $decididas) : 0,
            'motivos' => array_map(static fn (array $m): array => ['motivo' => (string) $m['motivo'], 'qtd' => (int) $m['qtd'], 'valor' => Dec::cents((string) $m['valor'])], $motivos),
        ];
    }

    /**
     * Carteira: pedidos aprovados ainda não faturados, por prazo de entrega.
     * @return array{faixas:array<string,array{qtd:int,total:int}>,pedidos:list<array<string,mixed>>}
     */
    public static function carteira(): array
    {
        $rows = DB::all("SELECT v.id, v.numero, v.tipo, v.cliente_id, COALESCE(p.nome, v.cliente_nome) AS cliente, v.total, v.data_emissao, v.aprovado_em,
                                v.previsao_entrega, u.nome AS vendedor
                           FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id LEFT JOIN usuarios u ON u.id = v.vendedor_id
                          WHERE v.empresa_id = ? AND v.status = 'APROVADO' ORDER BY v.previsao_entrega IS NULL, v.previsao_entrega, v.id", [Empresa::id()]);
        $faixas = ['atrasado' => ['qtd' => 0, 'total' => 0], '0-7' => ['qtd' => 0, 'total' => 0], '8-30' => ['qtd' => 0, 'total' => 0],
            '31+' => ['qtd' => 0, 'total' => 0], 'sem_prazo' => ['qtd' => 0, 'total' => 0]];
        $hoje = strtotime(date('Y-m-d'));
        foreach ($rows as &$r) {
            $r['total'] = Dec::cents((string) $r['total']);
            if ($r['previsao_entrega'] === null) {
                $f = 'sem_prazo';
                $r['dias'] = null;
            } else {
                $r['dias'] = (int) round((strtotime((string) $r['previsao_entrega']) - $hoje) / 86400);
                $f = $r['dias'] < 0 ? 'atrasado' : ($r['dias'] <= 7 ? '0-7' : ($r['dias'] <= 30 ? '8-30' : '31+'));
            }
            $r['faixa'] = $f;
            $faixas[$f]['qtd']++;
            $faixas[$f]['total'] += $r['total'];
        }
        return ['faixas' => $faixas, 'pedidos' => $rows];
    }

    /**
     * Participação de cada linha no total, em escala 4, somando exatamente 100%.
     * @template T of array{total:int,participacao:int}
     * @param list<T> $linhas
     * @return list<T>
     */
    public static function participacao(array $linhas): array
    {
        $soma = array_sum(array_column($linhas, 'total'));
        if ($soma <= 0 || !$linhas) {
            return $linhas;
        }
        $partes = Dec::allocate(1_000_000, array_map(static fn (array $l): int => max(0, $l['total']), $linhas));
        foreach ($linhas as $i => &$l) {
            $l['participacao'] = $partes[$i];
        }
        return $linhas;
    }
}
