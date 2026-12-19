<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;

/**
 * Busca global (Ctrl+K): procura nas entidades que o usuário pode ver, na empresa ativa.
 */
final class Busca
{
    /** @return list<array{grupo:string,itens:list<array{t:string,s:string,u:string,i:string}>}> */
    public static function buscar(string $q): array
    {
        $q = mb_substr($q, 0, 80);
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $digits = preg_replace('/\D/', '', $q) ?? '';
        $out = [];
        try {
            $empresaId = Empresa::id();
        } catch (\Throwable) {
            return [];
        }

        if (Auth::can('cadastros.ver') && self::tableExists('parceiros')) {
            $rows = DB::all(
                "SELECT id, nome, documento, cidade, uf, cliente, fornecedor FROM parceiros
                  WHERE ativo = 1 AND (nome LIKE ? OR fantasia LIKE ? OR (? <> '' AND documento LIKE ?) OR email LIKE ?)
                  ORDER BY nome LIMIT 6",
                [$like, $like, $digits, $digits . '%', $like]
            );
            $itens = [];
            foreach ($rows as $r) {
                $tipo = (int) $r['cliente'] ? 'clientes' : 'fornecedores';
                $itens[] = ['t' => (string) $r['nome'], 's' => trim(doc_fmt((string) $r['documento']) . ' · ' . $r['cidade'] . '/' . $r['uf'], ' ·/'),
                    'u' => '/cadastros/' . $tipo . '/' . $r['id'], 'i' => (int) $r['cliente'] ? 'user' : 'building'];
            }
            if ($itens) {
                $out[] = ['grupo' => 'Clientes e fornecedores', 'itens' => $itens];
            }
        }
        if (Auth::can('cadastros.ver') && self::tableExists('produtos')) {
            $rows = DB::all(
                'SELECT id, codigo, nome, preco_venda FROM produtos WHERE ativo = 1 AND (nome LIKE ? OR codigo LIKE ? OR gtin = ?) ORDER BY nome LIMIT 6',
                [$like, $like, $q]
            );
            $itens = [];
            foreach ($rows as $r) {
                $itens[] = ['t' => (string) $r['nome'], 's' => 'Cód. ' . $r['codigo'] . ' · ' . money((string) $r['preco_venda']), 'u' => '/cadastros/produtos/' . $r['id'], 'i' => 'box'];
            }
            if ($itens) {
                $out[] = ['grupo' => 'Produtos', 'itens' => $itens];
            }
        }
        if (Auth::can('vendas.ver') && self::tableExists('vendas')) {
            $num = ctype_digit($q) ? (int) $q : -1;
            $rows = DB::all(
                'SELECT v.id, v.numero, v.tipo, v.status, v.total, p.nome AS cliente FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id
                  WHERE v.empresa_id = ? AND (v.numero = ? OR p.nome LIKE ?)' . (Auth::can('vendas.todas') ? '' : ' AND v.vendedor_id = ' . (int) Auth::id()) . '
                  ORDER BY v.id DESC LIMIT 6',
                [$empresaId, $num, $like]
            );
            $itens = [];
            foreach ($rows as $r) {
                $itens[] = ['t' => ($r['tipo'] === 'ORCAMENTO' ? 'Orçamento ' : 'Pedido ') . '#' . $r['numero'] . ($r['cliente'] ? ' — ' . $r['cliente'] : ''),
                    's' => money((string) $r['total']) . ' · ' . mb_strtolower((string) $r['status']), 'u' => '/vendas/' . $r['id'], 'i' => 'cart'];
            }
            if ($itens) {
                $out[] = ['grupo' => 'Vendas', 'itens' => $itens];
            }
        }
        if (Auth::can('financeiro.ver') && self::tableExists('lancamentos')) {
            $rows = DB::all(
                "SELECT l.id, l.tipo, l.descricao, l.valor_total, l.data_vencimento, l.status FROM lancamentos l
                  WHERE l.empresa_id = ? AND l.tipo IN ('RECEBER','PAGAR') AND (l.descricao LIKE ? OR l.documento LIKE ?)
                  ORDER BY l.data_vencimento DESC LIMIT 6",
                [$empresaId, $like, $like]
            );
            $itens = [];
            foreach ($rows as $r) {
                $itens[] = ['t' => (string) $r['descricao'], 's' => ($r['tipo'] === 'RECEBER' ? 'A receber' : 'A pagar') . ' · ' . money((string) $r['valor_total']) . ' · vence ' . d((string) $r['data_vencimento']),
                    'u' => '/financeiro/' . ($r['tipo'] === 'RECEBER' ? 'receber' : 'pagar') . '/' . $r['id'], 'i' => $r['tipo'] === 'RECEBER' ? 'trending-up' : 'trending-down'];
            }
            if ($itens) {
                $out[] = ['grupo' => 'Financeiro', 'itens' => $itens];
            }
        }
        if (Auth::can('fiscal.ver') && self::tableExists('nfes') && ctype_digit($q)) {
            $rows = DB::all('SELECT id, numero, serie, status, valor_total FROM nfes WHERE empresa_id = ? AND numero = ? ORDER BY id DESC LIMIT 4', [$empresaId, (int) $q]);
            $itens = [];
            foreach ($rows as $r) {
                $itens[] = ['t' => 'NF-e ' . $r['numero'] . ' série ' . $r['serie'], 's' => money((string) $r['valor_total']) . ' · ' . mb_strtolower((string) $r['status']), 'u' => '/fiscal/nfe/' . $r['id'], 'i' => 'receipt'];
            }
            if ($itens) {
                $out[] = ['grupo' => 'Notas fiscais', 'itens' => $itens];
            }
        }
        return $out;
    }

    private static function tableExists(string $t): bool
    {
        static $cache = [];
        return $cache[$t] ??= (bool) DB::val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t]);
    }
}
