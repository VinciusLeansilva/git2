<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Catálogo de produtos e serviços: busca do autocompletar e do leitor de código de barras
 * (contrato GET /api/produtos e /api/produtos/codigo/{codigo}). O cadastro fica em Cadastros\ProdutosCadastro.
 *
 * Formato de cada item (valores inteiros escalados, nunca float):
 *   id, label, sub, right, codigo, ean, unidade, fracionavel, tipo,
 *   preco (centavos: tabela/promoção vigente, Precos::preco), preco_base (centavos: preço de venda cadastrado),
 *   promocao (a promoção é o preço aplicado), custo_medio (escala 4; null sem produtos.ver_custos),
 *   estoque (milésimos no depósito informado ou no padrão), controla_estoque
 * e, como complemento: disponivel (estoque − reservado), estoque_minimo, sob_encomenda, ultimo_custo
 * (escala 4; null sem permissão), deposito_id e, com fornecedor_id, fornecedor {codigo, unidade,
 * fator_conversao, ultimo_custo, prazo_entrega_dias} ou null.
 */
final class Produtos
{
    public const TIPOS = ['PRODUTO' => 'Produto', 'SERVICO' => 'Serviço'];
    public const LIMITE_PADRAO = 15;
    public const LIMITE_MAXIMO = 50;

    /**
     * Busca do autocompletar: várias palavras em qualquer ordem (descrição, código, EAN, marca ou
     * categoria), só produtos ativos, do mais relevante para o menos relevante.
     *
     * @param array<string,mixed> $opcoes deposito_id, tabela_id, tipo (PRODUTO|SERVICO), limit, ids ("1,2,3" ou lista),
     *                                    fornecedor_id, data (AAAA-MM-DD; padrão hoje)
     * @return list<array<string,mixed>>
     */
    public static function buscar(string $q, array $opcoes = []): array
    {
        $ctx = self::contexto($opcoes);
        $q = self::termo($q);
        [$sql, $params] = self::select($ctx);
        $where = ['p.ativo = 1'];
        if ($ctx['tipo'] !== null) {
            $where[] = 'p.tipo = ?';
            $params[] = $ctx['tipo'];
        }
        if ($ctx['ids']) {
            $where[] = 'p.id IN (' . DB::in($ctx['ids']) . ')';
            array_push($params, ...$ctx['ids']);
        }
        $ordem = 'p.nome, p.id';
        if ($q !== '') {
            [$cond, $condParams] = self::condicao($q);
            $where[] = $cond;
            array_push($params, ...$condParams);
            [$ordem, $ordemParams] = self::relevancia($q);
            array_push($params, ...$ordemParams);
        } elseif ($ctx['ids']) {
            $ordem = 'FIELD(p.id, ' . DB::in($ctx['ids']) . ')';
            array_push($params, ...$ctx['ids']);
        }
        $rows = DB::all($sql . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $ordem . ' LIMIT ' . $ctx['limit'], $params);
        return self::itens($rows, $ctx);
    }

    /**
     * Produto ativo pelo código interno ou pelo EAN exato (leitor de código de barras).
     * O EAN é comparado sem zeros à esquerda (GTIN-8/12/13/14 do mesmo item são equivalentes).
     *
     * @param array<string,mixed> $opcoes as mesmas de buscar()
     * @return array<string,mixed>|null
     */
    public static function porCodigo(string $codigo, array $opcoes = []): ?array
    {
        $codigo = trim($codigo);
        if ($codigo === '' || mb_strlen($codigo) > 60) {
            return null;
        }
        $ctx = self::contexto($opcoes);
        [$sql, $params] = self::select($ctx);
        $gtins = self::variantesGtin($codigo);
        $sql .= ' WHERE p.ativo = 1 AND (p.codigo = ?' . ($gtins ? ' OR p.gtin IN (' . DB::in($gtins) . ')' : '') . ')';
        array_push($params, $codigo, ...$gtins);
        if ($ctx['tipo'] !== null) {
            $sql .= ' AND p.tipo = ?';
            $params[] = $ctx['tipo'];
        }
        $sql .= ' ORDER BY (p.codigo = ?) DESC, p.id LIMIT 1';
        $params[] = $codigo;
        return self::itens(DB::all($sql, $params), $ctx)[0] ?? null;
    }

    /** EAN/GTIN com 8, 12, 13 ou 14 dígitos e dígito verificador correto (módulo 10, pesos 3 e 1). */
    public static function gtinValido(string $gtin): bool
    {
        if (!preg_match('/^(\d{8}|\d{12,14})$/', $gtin) || ltrim($gtin, '0') === '') {
            return false;
        }
        $soma = 0;
        foreach (str_split(strrev(substr($gtin, 0, -1))) as $i => $d) {
            $soma += (int) $d * ($i % 2 === 0 ? 3 : 1);
        }
        return (10 - $soma % 10) % 10 === (int) substr($gtin, -1);
    }

    // ------------------------------------------------------------------ busca: partes internas

    /**
     * @param array<string,mixed> $o
     * @return array{deposito_id:int,tabela_id:?int,tipo:?string,limit:int,ids:list<int>,fornecedor_id:?int,data:string,custos:bool}
     */
    private static function contexto(array $o): array
    {
        $e = [];
        $empresa = Empresa::id();
        $deposito = (int) ($o['deposito_id'] ?? 0);
        if ($deposito > 0 && !DB::val('SELECT 1 FROM depositos WHERE id = ? AND empresa_id = ?', [$deposito, $empresa])) {
            $e['deposito_id'] = 'Depósito não encontrado nesta empresa.';
        }
        $tabela = null;
        if (($t = (int) ($o['tabela_id'] ?? 0)) > 0) {
            $ativa = DB::val('SELECT ativo FROM tabelas_preco WHERE id = ?', [$t]);
            if ($ativa === null) {
                $e['tabela_id'] = 'Tabela de preço não encontrada.';
            } elseif ((int) $ativa === 1) {
                $tabela = $t; // tabela inativa: vale o preço de venda padrão
            }
        }
        $data = trim((string) ($o['data'] ?? ''));
        if ($data === '') {
            $data = date('Y-m-d');
        } elseif (!self::dataValida($data)) {
            $e['data'] = 'Data inválida (use AAAA-MM-DD).';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os filtros da busca de produtos.');
        }
        $tipo = strtoupper(trim((string) ($o['tipo'] ?? '')));
        $limit = (int) ($o['limit'] ?? 0);
        $ids = is_array($o['ids'] ?? null) ? $o['ids'] : explode(',', (string) ($o['ids'] ?? ''));
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0))), 0, 100);
        $fornecedor = (int) ($o['fornecedor_id'] ?? 0);
        return [
            'deposito_id' => $deposito > 0 ? $deposito : Estoque::depositoPadrao($empresa),
            'tabela_id' => $tabela,
            'tipo' => isset(self::TIPOS[$tipo]) ? $tipo : null,
            'limit' => $limit < 1 ? self::LIMITE_PADRAO : min($limit, self::LIMITE_MAXIMO),
            'ids' => $ids,
            'fornecedor_id' => $fornecedor > 0 ? $fornecedor : null,
            'data' => $data,
            'custos' => Auth::can('produtos.ver_custos'),
        ];
    }

    /**
     * @param array{deposito_id:int,fornecedor_id:?int} $ctx
     * @return array{0:string,1:list<mixed>}
     */
    private static function select(array $ctx): array
    {
        // Antes da migração 110 (bancos ainda não migrados) a unidade decide sozinha.
        $frac = self::temColuna('produtos', 'fracionavel') ? 'COALESCE(p.fracionavel, u.fracionavel, 0)' : 'COALESCE(u.fracionavel, 0)';
        $cols = "p.id, p.tipo, p.codigo, p.gtin, p.nome, p.unidade, p.preco_venda, p.preco_promocional, p.promocao_inicio, p.promocao_fim,
                 p.custo_referencia, p.controla_estoque, p.estoque_minimo, $frac AS fracionavel, s.quantidade AS saldo, s.reservado AS saldo_reservado,
                 p.ncm, p.cest, p.origem, p.grupo_tributario_id, g.cfop_interno, g.cfop_interestadual"
            . (self::temColuna('produtos', 'unidade_tributavel') ? ', p.unidade_tributavel, p.fator_tributavel' : ', NULL AS unidade_tributavel, NULL AS fator_tributavel');
        $joins = ' LEFT JOIN unidades_medida u ON u.sigla = p.unidade LEFT JOIN categorias_produto c ON c.id = p.categoria_id'
            . ' LEFT JOIN grupos_tributarios g ON g.id = p.grupo_tributario_id'
            . ' LEFT JOIN estoque_saldos s ON s.produto_id = p.id AND s.deposito_id = ?';
        $params = [$ctx['deposito_id']];
        if ($ctx['fornecedor_id'] !== null) {
            $prazo = self::temColuna('produtos_fornecedores', 'prazo_entrega_dias') ? 'pf.prazo_entrega_dias' : 'NULL';
            $cols .= ", pf.id AS pf_id, pf.codigo_fornecedor, pf.unidade_fornecedor, pf.fator_conversao, pf.ultimo_custo AS pf_ultimo_custo, $prazo AS pf_prazo";
            // Um único vínculo por fornecedor (o da compra mais recente), para não repetir o produto.
            $joins .= ' LEFT JOIN produtos_fornecedores pf ON pf.id = (SELECT pf2.id FROM produtos_fornecedores pf2 WHERE pf2.produto_id = p.id
                        AND pf2.parceiro_id = ? ORDER BY pf2.ultima_compra_em IS NULL, pf2.ultima_compra_em DESC, pf2.id DESC LIMIT 1)';
            $params[] = $ctx['fornecedor_id'];
        }
        return ['SELECT ' . $cols . ' FROM produtos p' . $joins, $params];
    }

    /**
     * Todas as palavras precisam aparecer (em qualquer ordem e campo); o código ou EAN exato também acha.
     * @return array{0:string,1:list<mixed>}
     */
    private static function condicao(string $q): array
    {
        $e = [];
        $params = [];
        foreach (self::palavras($q) as $w) {
            $like = '%' . self::escLike($w) . '%';
            $digitos = ctype_digit($w) && strlen($w) >= 4;
            $e[] = '(p.nome LIKE ? OR p.codigo LIKE ? OR p.marca LIKE ? OR c.nome LIKE ?' . ($digitos ? ' OR p.gtin LIKE ?' : '') . ')';
            array_push($params, $like, $like, $like, $like);
            if ($digitos) {
                $params[] = $w . '%';
            }
        }
        $sql = '((' . implode(' AND ', $e) . ') OR p.codigo = ?';
        $params[] = $q;
        if ($gtins = self::variantesGtin($q)) {
            $sql .= ' OR p.gtin IN (' . DB::in($gtins) . ')';
            array_push($params, ...$gtins);
        }
        return [$sql . ')', $params];
    }

    /**
     * Relevância: código/EAN exato > código que começa com o termo > descrição que começa com o termo >
     * descrição que contém a frase > palavras no início de palavras da descrição.
     * @return array{0:string,1:list<mixed>}
     */
    private static function relevancia(string $q): array
    {
        $l = self::escLike($q);
        $sql = '(CASE WHEN p.codigo = ? OR p.gtin = ? THEN 1000 ELSE 0 END + CASE WHEN p.codigo LIKE ? THEN 400 ELSE 0 END'
            . ' + CASE WHEN p.nome LIKE ? THEN 300 ELSE 0 END + CASE WHEN p.nome LIKE ? THEN 150 ELSE 0 END';
        $params = [$q, $q, $l . '%', $l . '%', '%' . $l . '%'];
        foreach (self::palavras($q) as $w) {
            $sql .= ' + CASE WHEN p.nome LIKE ? OR p.nome LIKE ? THEN 20 ELSE 0 END';
            array_push($params, self::escLike($w) . '%', '% ' . self::escLike($w) . '%');
        }
        return [$sql . ') DESC, p.nome, p.id', $params];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>
     */
    private static function itens(array $rows, array $ctx): array
    {
        if (!$rows) {
            return [];
        }
        $fixos = [];
        if ($ctx['tabela_id'] !== null) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $fixos = array_flip(array_map('intval', DB::col(
                'SELECT produto_id FROM tabelas_preco_itens WHERE tabela_id = ? AND produto_id IN (' . DB::in($ids) . ')',
                array_merge([$ctx['tabela_id']], $ids)
            )));
        }
        return array_map(static fn (array $r): array => self::item($r, $ctx, isset($fixos[(int) $r['id']])), $rows);
    }

    /**
     * @param array<string,mixed> $r
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    private static function item(array $r, array $ctx, bool $precoFixoNaTabela): array
    {
        $id = (int) $r['id'];
        $preco = Precos::preco($r, $ctx['tabela_id'], $ctx['data']);
        $promocao = !$precoFixoNaTabela && Precos::emPromocao($r, $ctx['data']);
        $servico = $r['tipo'] === 'SERVICO';
        $controla = !$servico && (int) $r['controla_estoque'] === 1;
        $saldo = $r['saldo'] !== null ? Dec::milli((string) $r['saldo']) : 0;
        $reservado = $r['saldo_reservado'] !== null ? Dec::milli((string) $r['saldo_reservado']) : 0;
        $sub = [(string) $r['codigo']];
        if (!empty($r['gtin'])) {
            $sub[] = 'EAN ' . $r['gtin'];
        }
        $sub[] = (string) $r['unidade'];
        $sub[] = match (true) {
            $servico => 'Serviço',
            !$controla => 'Sob encomenda',
            $saldo === 0 => 'Sem estoque',
            default => 'Estoque ' . qty($saldo),
        };
        $item = [
            'id' => $id,
            'label' => (string) $r['nome'],
            'sub' => implode(' · ', $sub),
            'right' => money($preco) . ($promocao ? ' · promoção' : ''),
            'codigo' => (string) $r['codigo'],
            'ean' => !empty($r['gtin']) ? (string) $r['gtin'] : null,
            'unidade' => (string) $r['unidade'],
            'fracionavel' => (int) $r['fracionavel'] === 1,
            'tipo' => (string) $r['tipo'],
            'preco' => $preco,
            'preco_base' => Dec::cents((string) $r['preco_venda']),
            'promocao' => $promocao,
            'custo_medio' => $ctx['custos'] ? Estoque::custoMedio($id, $ctx['deposito_id']) : null,
            'estoque' => $saldo,
            'controla_estoque' => $controla,
            'disponivel' => $saldo - $reservado,
            'estoque_minimo' => Dec::milli((string) $r['estoque_minimo']),
            'sob_encomenda' => !$servico && !$controla,
            'ultimo_custo' => $ctx['custos'] ? Dec::e4((string) $r['custo_referencia']) : null,
            'deposito_id' => $ctx['deposito_id'],
            // Dados fiscais do item para a NF-e (fator_tributavel: qTrib = quantidade x fator, escala 6).
            'fiscal' => [
                'ncm' => $r['ncm'] ?? null, 'cest' => $r['cest'] ?? null, 'origem' => (int) ($r['origem'] ?? 0),
                'grupo_tributario_id' => $r['grupo_tributario_id'] !== null ? (int) $r['grupo_tributario_id'] : null,
                'cfop_interno' => $r['cfop_interno'] ?? null, 'cfop_interestadual' => $r['cfop_interestadual'] ?? null,
                'unidade_tributavel' => $r['unidade_tributavel'] ?? $r['unidade'],
                'fator_tributavel' => $r['fator_tributavel'] !== null ? Dec::toScaled((string) $r['fator_tributavel'], 6) : 1_000_000,
            ],
        ];
        if ($ctx['fornecedor_id'] !== null) {
            $item['fornecedor'] = $r['pf_id'] === null ? null : [
                'codigo' => $r['codigo_fornecedor'] !== null ? (string) $r['codigo_fornecedor'] : null,
                'unidade' => $r['unidade_fornecedor'] !== null ? (string) $r['unidade_fornecedor'] : null,
                'fator_conversao' => Dec::e4((string) $r['fator_conversao']),
                'ultimo_custo' => $ctx['custos'] && $r['pf_ultimo_custo'] !== null ? Dec::e4((string) $r['pf_ultimo_custo']) : null,
                'prazo_entrega_dias' => $r['pf_prazo'] !== null ? (int) $r['pf_prazo'] : null,
            ];
        }
        return $item;
    }

    private static function termo(string $q): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $q) ?? ''), 0, 80);
    }

    /** @return list<string> */
    private static function palavras(string $q): array
    {
        $ws = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_slice(array_values(array_unique(array_map(static fn (string $w): string => mb_substr($w, 0, 40), $ws))), 0, 8);
    }

    /** Mesmo GTIN com e sem zeros à esquerda (EAN-13 lido como GTIN-14 pelo leitor, por exemplo). @return list<string> */
    public static function variantesGtin(string $codigo): array
    {
        if (!preg_match('/^\d{8,14}$/', $codigo) || ($base = ltrim($codigo, '0')) === '') {
            return [];
        }
        $out = [$codigo];
        foreach ([8, 12, 13, 14] as $n) {
            if (strlen($base) <= $n) {
                $out[] = str_pad($base, $n, '0', STR_PAD_LEFT);
            }
        }
        return array_values(array_unique($out));
    }

    private static function escLike(string $s): string
    {
        return addcslashes($s, '%_\\');
    }

    private static function temColuna(string $tabela, string $coluna): bool
    {
        return in_array($coluna, Repo::columns($tabela), true);
    }

    private static function dataValida(string $v): bool
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $dt !== false && $dt->format('Y-m-d') === $v;
    }
}
