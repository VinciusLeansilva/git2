<?php

declare(strict_types=1);

namespace Erp\Http\Producao;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Estoque;
use Erp\Domain\Producao\Custos;
use Erp\Domain\Producao\Ordens;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** JSON da produção: situação das OPs de um pedido, busca de OP e de material. */
final class ApiController extends Controller
{
    /** GET /api/producao/ordens?venda_id= (ou ?q= para autocompletar). */
    public function ordens(Request $req): Response
    {
        $where = ['o.empresa_id = ?'];
        $params = [Empresa::id()];
        if (($v = (int) $req->query('venda_id')) > 0) {
            $where[] = 'o.venda_id = ?';
            $params[] = $v;
        }
        if (($q = trim($req->query('q'))) !== '') {
            $w = '(o.descricao LIKE ? OR p.nome LIKE ?';
            array_push($params, Lista::like($q), Lista::like($q));
            if (ctype_digit($q)) {
                $w .= ' OR o.numero = ?';
                $params[] = (int) $q;
            }
            $where[] = $w . ')';
            $where[] = 'o.status IN (' . DB::in(Ordens::ATIVAS) . ')';
            array_push($params, ...Ordens::ATIVAS);
        } elseif ($v <= 0) {
            return $this->json(['items' => []]);
        }
        $rows = DB::all(
            'SELECT o.id, o.numero, o.descricao, o.status, o.prazo_entrega, o.status, p.nome AS cliente FROM producao_ordens o LEFT JOIN parceiros p ON p.id = o.cliente_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY o.numero DESC LIMIT 15',
            $params
        );
        $items = [];
        foreach ($rows as $r) {
            $o = ['status' => $r['status'], 'prazo_entrega' => $r['prazo_entrega']];
            $items[] = [
                'id' => (int) $r['id'], 'numero' => (int) $r['numero'], 'status' => $r['status'], 'progresso_pct' => Ordens::progresso((int) $r['id']),
                'prazo' => $r['prazo_entrega'], 'previsao' => $r['prazo_entrega'], 'atrasada' => Ordens::atrasada($o), 'url' => url('/producao/ordens/' . (int) $r['id']),
                'label' => 'OP ' . $r['numero'] . ' · ' . $r['descricao'], 'sub' => trim(($r['cliente'] ?? '') . ' · ' . (Ordens::STATUS[$r['status']][0] ?? ''), ' ·'),
                'right' => $r['prazo_entrega'] ? 'Prazo ' . d($r['prazo_entrega']) : '',
            ];
        }
        return $this->json(['items' => $items]);
    }

    /** GET /api/producao/materiais?q= — produtos com estoque para requisição. */
    public function materiais(Request $req): Response
    {
        $q = trim($req->query('q'));
        if ($q === '') {
            return $this->json(['items' => []]);
        }
        $dep = Estoque::depositoPadrao();
        $rows = DB::all(
            "SELECT p.id, p.codigo, p.nome, p.unidade, COALESCE(s.quantidade, 0) AS saldo FROM produtos p LEFT JOIN estoque_saldos s ON s.produto_id = p.id AND s.deposito_id = ?
             WHERE p.ativo = 1 AND p.tipo = 'PRODUTO' AND p.controla_estoque = 1 AND (p.codigo LIKE ? OR p.nome LIKE ?)
             ORDER BY (p.codigo LIKE 'MAT-%' OR p.codigo LIKE 'FER-%') DESC, p.codigo LIMIT 15",
            [$dep, Lista::like($q), Lista::like($q)]
        );
        return $this->json(['items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'label' => $r['codigo'] . ' · ' . $r['nome'], 'sub' => 'Saldo ' . qty($r['saldo']) . ' ' . $r['unidade'], 'right' => $r['unidade'], 'unidade' => $r['unidade'],
        ], $rows)]);
    }

    /** GET /producao/ordens/{id}/custos.json — orçado × realizado (somente com producao.custos). */
    public function custos(Request $req): Response
    {
        $id = (int) $req->param('id');
        if (!DB::val('SELECT 1 FROM producao_ordens WHERE id = ? AND empresa_id = ?', [$id, Empresa::id()])) {
            return $this->json(['ok' => false, 'error' => 'Ordem não encontrada.'], 404);
        }
        return $this->json(['ok' => true, 'custos' => Custos::resumo($id)]);
    }
}
