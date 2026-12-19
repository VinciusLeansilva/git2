<?php

declare(strict_types=1);

namespace Erp\Domain\Cadastros;

use Erp\Domain\Precos;
use Erp\Support\Dec;

/**
 * Consulta da lista de produtos (tela e exportação): filtros, estoque da empresa ativa (soma dos
 * depósitos dela), preço vigente e margem sobre o custo médio — ordenação só por lista branca.
 */
final class ProdutosLista
{
    public const ESTOQUE = ['com_estoque' => 'Com estoque', 'zerado' => 'Zerado ou negativo', 'abaixo_minimo' => 'Abaixo do mínimo', 'sob_encomenda' => 'Sob encomenda'];
    public const FILTROS = ['promocao' => 'Em promoção', 'sem_preco' => 'Sem preço de venda', 'sem_ncm' => 'Sem NCM', 'demo' => 'Demonstração'];

    private const PROMO = '(p.preco_promocional > 0 AND (p.promocao_inicio IS NULL OR p.promocao_inicio <= CURDATE()) AND (p.promocao_fim IS NULL OR p.promocao_fim >= CURDATE()))';
    private const PRECO = '(CASE WHEN ' . self::PROMO . ' THEN p.preco_promocional ELSE p.preco_venda END)';
    private const CUSTO = '(CASE WHEN COALESCE(e.qtd, 0) > 0 AND e.valor > 0 THEN e.valor / e.qtd ELSE p.custo_referencia END)';
    private const CONTROLA = "(p.tipo = 'PRODUTO' AND p.controla_estoque = 1)";

    /**
     * @param array<string,string> $f q, situacao, tipo, categoria_id, estoque, filtro
     * @return array{0:string,1:list<mixed>} "FROM … WHERE …" e parâmetros
     */
    public static function fromWhere(array $f, int $empresaId): array
    {
        $params = [$empresaId];
        $from = 'FROM produtos p LEFT JOIN categorias_produto c ON c.id = p.categoria_id
                 LEFT JOIN (SELECT s.produto_id, SUM(s.quantidade) AS qtd, SUM(s.reservado) AS reservado, SUM(s.quantidade * s.custo_medio) AS valor
                            FROM estoque_saldos s JOIN depositos d ON d.id = s.deposito_id WHERE d.empresa_id = ? GROUP BY s.produto_id) e ON e.produto_id = p.id';
        $where = ['1 = 1'];
        $sit = $f['situacao'] ?? 'ativos';
        if ($sit !== 'todos') {
            $where[] = $sit === 'inativos' ? 'p.ativo = 0' : 'p.ativo = 1';
        }
        if (in_array($f['tipo'] ?? '', ['PRODUTO', 'SERVICO'], true)) {
            $where[] = 'p.tipo = ?';
            $params[] = $f['tipo'];
        }
        if (($cat = (int) ($f['categoria_id'] ?? 0)) > 0) {
            $ids = Categorias::comDescendentes($cat);
            $where[] = 'p.categoria_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        $q = mb_substr(trim((string) ($f['q'] ?? '')), 0, 80);
        foreach (array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8) as $w) {
            $l = '%' . addcslashes($w, '%_\\') . '%';
            $where[] = '(p.nome LIKE ? OR p.codigo LIKE ? OR p.gtin LIKE ? OR p.marca LIKE ? OR p.ncm LIKE ?)';
            array_push($params, $l, $l, $l, $l, $l);
        }
        $where[] = match ($f['estoque'] ?? '') {
            'com_estoque' => self::CONTROLA . ' AND COALESCE(e.qtd, 0) > 0',
            'zerado' => self::CONTROLA . ' AND COALESCE(e.qtd, 0) <= 0',
            'abaixo_minimo' => self::CONTROLA . ' AND p.estoque_minimo > 0 AND COALESCE(e.qtd, 0) < p.estoque_minimo',
            'sob_encomenda' => "p.tipo = 'PRODUTO' AND p.controla_estoque = 0",
            default => '1 = 1',
        };
        $where[] = match ($f['filtro'] ?? '') {
            'promocao' => self::PROMO,
            'sem_preco' => 'p.preco_venda = 0',
            'sem_ncm' => "p.tipo = 'PRODUTO' AND (p.ncm IS NULL OR p.ncm = '')",
            'demo' => 'p.demo = 1',
            default => '1 = 1',
        };
        return [$from . ' WHERE ' . implode(' AND ', $where), $params];
    }

    public static function select(): string
    {
        return 'p.*, c.nome AS categoria_nome, COALESCE(e.qtd, 0) AS estoque_qtd, COALESCE(e.reservado, 0) AS estoque_reservado, ROUND(' . self::CUSTO . ', 4) AS custo_atual';
    }

    /** Colunas ordenáveis (lista branca). @return array<string,string> */
    public static function ordens(bool $custos): array
    {
        $o = ['codigo' => 'p.codigo', 'nome' => 'p.nome', 'preco' => self::PRECO, 'estoque' => 'estoque_qtd', 'categoria' => 'c.nome'];
        if ($custos) {
            $o['margem'] = '(CASE WHEN ' . self::PRECO . ' > 0 THEN (' . self::PRECO . ' - ' . self::CUSTO . ') / ' . self::PRECO . ' END)';
        }
        return $o;
    }

    /**
     * Preço vigente (centavos), promoção e margem (escala 4, só com permissão de custos) de cada linha.
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function enriquecer(array $rows, bool $custos): array
    {
        foreach ($rows as &$r) {
            $r['preco_atual'] = Precos::preco($r);
            $r['em_promocao'] = Precos::emPromocao($r);
            $r['margem'] = $custos ? Precos::margem($r['preco_atual'], Dec::e4((string) $r['custo_atual'])) : null;
            $r['controla'] = $r['tipo'] === 'PRODUTO' && (int) $r['controla_estoque'] === 1;
        }
        return $rows;
    }

    /** Resumo do catálogo para o cabeçalho da lista. @return array{ativos:int,abaixo:int,promocao:int,zerados:int} */
    public static function resumo(int $empresaId): array
    {
        [$from, $params] = self::fromWhere(['situacao' => 'ativos'], $empresaId);
        $r = \Erp\Core\DB::one(
            'SELECT COUNT(*) AS ativos,
                    COALESCE(SUM(' . self::CONTROLA . ' AND p.estoque_minimo > 0 AND COALESCE(e.qtd, 0) < p.estoque_minimo), 0) AS abaixo,
                    COALESCE(SUM(' . self::CONTROLA . ' AND COALESCE(e.qtd, 0) <= 0), 0) AS zerados,
                    COALESCE(SUM(' . self::PROMO . '), 0) AS promocao ' . $from,
            $params
        ) ?? [];
        return ['ativos' => (int) ($r['ativos'] ?? 0), 'abaixo' => (int) ($r['abaixo'] ?? 0), 'promocao' => (int) ($r['promocao'] ?? 0), 'zerados' => (int) ($r['zerados'] ?? 0)];
    }
}
