<?php

declare(strict_types=1);

namespace Erp\Http\Compras;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Compras;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/** Pedidos de compra: lista, exportação, pedido (novo/edição), ficha e ações do ciclo. */
final class ComprasController extends Controller
{
    public function index(Request $req): Response
    {
        [$where, $params, $f] = $this->filtros($req);
        $from = 'FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id LEFT JOIN usuarios u ON u.id = c.comprador_id WHERE ' . $where;
        $lista = Lista::paginar($req, $from, $params,
            'c.id, c.numero, c.status, c.data_emissao, c.previsao_entrega, c.recebido_em, c.total, c.nfe_numero, c.demo, c.plano_conta_id,
             fo.nome AS fornecedor_nome, fo.documento AS fornecedor_doc, u.nome AS comprador_nome,
             (SELECT COUNT(*) FROM compras_itens i WHERE i.compra_id = c.id) AS itens_qtd', [
                'numero' => 'c.numero', 'emissao' => 'c.data_emissao', 'fornecedor' => 'fo.nome',
                'entrega' => 'COALESCE(c.recebido_em, c.previsao_entrega)', 'total' => 'c.total', 'status' => 'c.status',
            ], '-numero');

        // Contagem por situação com os demais filtros aplicados (abas).
        [$whereSemStatus, $paramsSemStatus] = $this->filtros($req, false);
        $porStatus = [];
        foreach (DB::all('SELECT c.status, COUNT(*) AS n FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id WHERE ' . $whereSemStatus . ' GROUP BY c.status', $paramsSemStatus) as $s) {
            $porStatus[(string) $s['status']] = (int) $s['n'];
        }
        $verCustos = Auth::can('produtos.ver_custos');
        $empresa = Empresa::id();
        $kpi = DB::one(
            "SELECT SUM(status = 'AGUARDANDO_APROVACAO') AS aguardando_qtd, COALESCE(SUM(CASE WHEN status = 'AGUARDANDO_APROVACAO' THEN total END), 0) AS aguardando_valor,
                    SUM(status = 'APROVADO') AS receber_qtd, COALESCE(SUM(CASE WHEN status = 'APROVADO' THEN total END), 0) AS receber_valor,
                    SUM(status = 'APROVADO' AND previsao_entrega < CURDATE()) AS atrasados,
                    SUM(status = 'RECEBIDO' AND recebido_em >= ?) AS mes_qtd, COALESCE(SUM(CASE WHEN status = 'RECEBIDO' AND recebido_em >= ? THEN total END), 0) AS mes_valor
             FROM compras WHERE empresa_id = ?",
            [date('Y-m-01'), date('Y-m-01'), $empresa]
        ) ?? [];
        $totalFiltrado = $verCustos ? (string) DB::val('SELECT COALESCE(SUM(c.total), 0) ' . $from, $params) : '0';

        return $this->view('compras/index', [
            'title' => 'Compras', 'lista' => $lista, 'f' => $f, 'porStatus' => $porStatus, 'kpi' => $kpi,
            'verCustos' => $verCustos, 'totalFiltrado' => $totalFiltrado,
            'fornecedorNome' => $f['fornecedor_id'] > 0 ? (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$f['fornecedor_id']]) : '',
            'podeCriar' => Auth::can('compras.criar'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$where, $params] = $this->filtros($req);
        $rows = DB::all(
            'SELECT c.*, fo.nome AS fornecedor_nome, fo.documento AS fornecedor_doc, u.nome AS comprador_nome
             FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id LEFT JOIN usuarios u ON u.id = c.comprador_id
             WHERE ' . $where . ' ORDER BY c.numero DESC LIMIT 20000',
            $params
        );
        $verCustos = Auth::can('produtos.ver_custos');
        $cab = ['Número', 'Emissão', 'Fornecedor', 'CNPJ/CPF', 'Situação', 'Previsão de entrega', 'Recebido em', 'NF-e', 'Série', 'Chave de acesso', 'Comprador', 'Condição de pagamento'];
        if ($verCustos) {
            array_push($cab, 'Subtotal', 'Desconto', 'Frete', 'Seguro', 'Outras despesas', 'IPI', 'ICMS-ST', 'Total');
        }
        $cab[] = 'Demonstração';
        return Csv::response('compras-' . date('Y-m-d') . '.csv', $cab, (static function () use ($rows, $verCustos): \Generator {
            foreach ($rows as $r) {
                $linha = [
                    $r['numero'], d($r['data_emissao']), $r['fornecedor_nome'], doc_fmt($r['fornecedor_doc']), Compras::STATUS[$r['status']] ?? $r['status'],
                    d($r['previsao_entrega']), dt($r['recebido_em']), $r['nfe_numero'], $r['nfe_serie'], $r['nfe_chave'], $r['comprador_nome'], $r['condicao_pagamento'],
                ];
                if ($verCustos) {
                    foreach (['subtotal', 'desconto', 'frete', 'seguro', 'outras_despesas', 'ipi', 'icms_st', 'total'] as $k) {
                        $linha[] = money($r[$k], false);
                    }
                }
                $linha[] = $r['demo'] ? 'Sim' : 'Não';
                yield $linha;
            }
        })());
    }

    /**
     * Filtros da lista (também usados no CSV). $comStatus = false ignora a situação (contagem das abas).
     * @return array{0:string,1:list<mixed>,2:array<string,mixed>}
     */
    private function filtros(Request $req, bool $comStatus = true): array
    {
        $where = ['c.empresa_id = ?'];
        $params = [Empresa::id()];
        $status = strtoupper($req->query('status'));
        $filtro = $req->query('filtro');
        if ($comStatus) {
            if (isset(Compras::STATUS[$status])) {
                $where[] = 'c.status = ?';
                $params[] = $status;
            } elseif ($status === 'ABERTOS') {
                $where[] = "c.status IN ('RASCUNHO','AGUARDANDO_APROVACAO','APROVADO')";
            }
            if ($filtro === 'atrasados') {
                $where[] = "c.status = 'APROVADO' AND c.previsao_entrega < CURDATE()";
            }
        }
        $fornecedor = max(0, (int) $req->query('fornecedor_id'));
        if ($fornecedor > 0) {
            $where[] = 'c.fornecedor_id = ?';
            $params[] = $fornecedor;
        }
        $de = $this->dataFiltro($req->query('de'));
        $ate = $this->dataFiltro($req->query('ate'));
        if ($de !== '') {
            $where[] = 'c.data_emissao >= ?';
            $params[] = $de;
        }
        if ($ate !== '') {
            $where[] = 'c.data_emissao <= ?';
            $params[] = $ate;
        }
        $q = trim($req->query('q'));
        if ($q !== '') {
            $w = '(fo.nome LIKE ? OR fo.fantasia LIKE ? OR c.observacoes LIKE ?';
            array_push($params, Lista::like($q), Lista::like($q), Lista::like($q));
            $dig = preg_replace('/\D/', '', $q) ?? '';
            if (ctype_digit(ltrim($q, '#'))) {
                $w .= ' OR c.numero = ? OR c.nfe_numero = ?';
                array_push($params, (int) ltrim($q, '#'), (int) ltrim($q, '#'));
            }
            if (strlen($dig) === 44) {
                $w .= ' OR c.nfe_chave = ?';
                $params[] = $dig;
            } elseif (strlen($dig) >= 8) {
                $w .= ' OR fo.documento LIKE ?';
                $params[] = $dig . '%';
            }
            $where[] = $w . ')';
        }
        $f = ['status' => $status, 'filtro' => $filtro, 'fornecedor_id' => $fornecedor, 'de' => $de, 'ate' => $ate, 'q' => $q];
        return [implode(' AND ', $where), $params, $f];
    }

    private function dataFiltro(string $v): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : '';
    }
}
