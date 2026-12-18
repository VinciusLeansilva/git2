<?php

declare(strict_types=1);

namespace Erp\Http\Vendas;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Vendas;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;
use Erp\Support\Status;

/**
 * Lista de propostas e pedidos. A data de referência é a do faturamento para vendas faturadas
 * (como no painel) e a da emissão para as demais.
 */
final class ListaController extends Controller
{
    public const PERIODOS = [
        '' => 'Todo o período', 'hoje' => 'Hoje', 'semana' => 'Esta semana', 'mes' => 'Este mês',
        'mes_anterior' => 'Mês anterior', '90d' => 'Últimos 90 dias', 'personalizado' => 'Personalizado',
    ];

    private const DATA_REF = 'COALESCE(DATE(v.data_faturamento), v.data_emissao)';

    public function index(Request $req): Response
    {
        $f = $this->filtrosInformados($req);
        [$where, $params] = $this->filtros($f);
        $from = 'FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id LEFT JOIN usuarios u ON u.id = v.vendedor_id WHERE ' . $where;
        $lista = Lista::paginar($req, $from, $params,
            'v.id, v.numero, v.tipo, v.status, v.data_emissao, v.data_faturamento, v.validade, v.previsao_entrega, v.total, v.demo, v.cliente_id,
             v.referencia_cliente, ' . self::DATA_REF . " AS data_ref, COALESCE(p.nome, v.cliente_nome, 'Consumidor final') AS cliente, p.fantasia, u.nome AS vendedor,
             (SELECT COUNT(*) FROM vendas_itens vi WHERE vi.venda_id = v.id) AS qtd_itens,
             (SELECT vi.descricao FROM vendas_itens vi WHERE vi.venda_id = v.id ORDER BY vi.total DESC, vi.id LIMIT 1) AS principal",
            ['numero' => 'v.numero', 'data' => 'data_ref', 'cliente' => 'cliente', 'total' => 'v.total', 'situacao' => 'v.status', 'validade' => 'v.validade', 'entrega' => 'v.previsao_entrega'],
            '-data'
        );

        // Abas por situação: contagem do mesmo filtro, sem o filtro de situação.
        [$whereSem, $paramsSem] = $this->filtros(['status' => ''] + $f);
        $porSituacao = [];
        foreach (DB::all('SELECT v.status, COUNT(*) n FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id WHERE ' . $whereSem . ' GROUP BY v.status', $paramsSem) as $r) {
            $porSituacao[(string) $r['status']] = (int) $r['n'];
        }
        $incluiEncerradas = in_array($f['status'], ['CANCELADO', 'PERDIDO'], true);
        $t = DB::one(
            "SELECT SUM(v.status NOT IN ('CANCELADO','PERDIDO')) AS n, COALESCE(SUM(CASE WHEN v.status NOT IN ('CANCELADO','PERDIDO') THEN v.total END), 0) AS total,
                    SUM(v.status IN ('CANCELADO','PERDIDO')) AS nx, COALESCE(SUM(CASE WHEN v.status IN ('CANCELADO','PERDIDO') THEN v.total END), 0) AS total_x,
                    SUM(v.status IN ('FATURADO','ENTREGUE')) AS nf, COALESCE(SUM(CASE WHEN v.status IN ('FATURADO','ENTREGUE') THEN v.total END), 0) AS total_f
             FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id WHERE " . $where,
            $params
        ) ?? [];
        $qtd = (int) ($t['n'] ?? 0) + ($incluiEncerradas ? (int) ($t['nx'] ?? 0) : 0);
        $total = Dec::cents((string) ($t['total'] ?? '0')) + ($incluiEncerradas ? Dec::cents((string) ($t['total_x'] ?? '0')) : 0);
        $totais = [
            'qtd' => $qtd, 'total' => $total, 'ticket' => $qtd > 0 ? intdiv($total, $qtd) : 0,
            'encerradas' => $incluiEncerradas ? 0 : (int) ($t['nx'] ?? 0),
            'faturadas' => (int) ($t['nf'] ?? 0), 'faturado' => Dec::cents((string) ($t['total_f'] ?? '0')),
        ];
        [$de, $ate] = $this->intervalo($f);
        return $this->view('vendas/index', [
            'title' => 'Vendas', 'lista' => $lista, 'f' => $f, 'totais' => $totais, 'porSituacao' => $porSituacao,
            'intervalo' => [$de, $ate], 'vendedores' => $this->vendedores(), 'todas' => Auth::can('vendas.todas'),
            'clienteNome' => $f['cliente_id'] ? (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$f['cliente_id']]) : '',
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$where, $params] = $this->filtros($this->filtrosInformados($req));
        $rows = DB::all(
            'SELECT v.*, ' . self::DATA_REF . " AS data_ref, COALESCE(p.nome, v.cliente_nome, 'Consumidor final') AS cliente, p.documento, u.nome AS vendedor,
                    (SELECT COUNT(*) FROM vendas_itens vi WHERE vi.venda_id = v.id) AS qtd_itens
             FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id LEFT JOIN usuarios u ON u.id = v.vendedor_id
             WHERE $where ORDER BY data_ref DESC, v.id DESC LIMIT 20000",
            $params
        );
        return Csv::response('vendas-' . date('Y-m-d') . '.csv',
            ['Número', 'Tipo', 'Situação', 'Emissão', 'Faturamento', 'Validade', 'Previsão de entrega', 'Cliente', 'CPF/CNPJ', 'Referência do cliente',
                'Vendedor', 'Itens', 'Subtotal', 'Descontos', 'Frete', 'Total', 'Demonstração'],
            (static function () use ($rows): \Generator {
                foreach ($rows as $r) {
                    yield [$r['numero'], Status::VENDA_TIPO[$r['tipo']][0] ?? $r['tipo'], Status::VENDA[$r['status']][0] ?? $r['status'], d($r['data_emissao']),
                        d($r['data_faturamento']), d($r['validade']), d($r['previsao_entrega']), $r['cliente'], doc_fmt($r['documento'] ?? $r['cliente_documento']),
                        $r['referencia_cliente'], $r['vendedor'], (int) $r['qtd_itens'], money($r['subtotal'], false),
                        money(Dec::cents((string) $r['desconto_itens']) + Dec::cents((string) $r['desconto']), false), money($r['frete'], false), money($r['total'], false),
                        $r['demo'] ? 'Sim' : 'Não'];
                }
            })());
    }

    /** @return array<string,mixed> */
    private function filtrosInformados(Request $req): array
    {
        $periodo = $req->query('periodo');
        $tipo = $req->query('tipo');
        $status = $req->query('status');
        return [
            'periodo' => isset(self::PERIODOS[$periodo]) ? $periodo : '',
            'de' => $this->dataIso($req->query('de')), 'ate' => $this->dataIso($req->query('ate')),
            'tipo' => isset(Status::VENDA_TIPO[$tipo]) ? $tipo : '',
            'status' => isset(Status::VENDA[$status]) ? $status : '',
            'vendedor_id' => max(0, (int) $req->query('vendedor_id')),
            'cliente_id' => max(0, (int) $req->query('cliente_id')),
            'q' => mb_substr($req->query('q'), 0, 80),
        ];
    }

    /** @param array<string,mixed> $f @return array{0:string,1:list<mixed>} */
    private function filtros(array $f): array
    {
        $where = ['v.empresa_id = ?'];
        $params = [Empresa::id()];
        if (!Auth::can('vendas.todas')) {
            $where[] = 'v.vendedor_id = ?';
            $params[] = (int) Auth::id();
        } elseif ($f['vendedor_id'] > 0) {
            $where[] = 'v.vendedor_id = ?';
            $params[] = $f['vendedor_id'];
        }
        [$de, $ate] = $this->intervalo($f);
        if ($de !== null && $ate !== null) {
            $where[] = '((v.data_faturamento IS NOT NULL AND v.data_faturamento BETWEEN ? AND ?) OR (v.data_faturamento IS NULL AND v.data_emissao BETWEEN ? AND ?))';
            array_push($params, $de . ' 00:00:00', $ate . ' 23:59:59', $de, $ate);
        }
        if ($f['tipo'] !== '') {
            $where[] = 'v.tipo = ?';
            $params[] = $f['tipo'];
        }
        if ($f['status'] !== '') {
            $where[] = 'v.status = ?';
            $params[] = $f['status'];
        }
        if ($f['cliente_id'] > 0) {
            $where[] = 'v.cliente_id = ?';
            $params[] = $f['cliente_id'];
        }
        $q = trim((string) $f['q']);
        if ($q !== '') {
            $num = ltrim($q, '#');
            $w = '(p.nome LIKE ? OR p.fantasia LIKE ? OR v.cliente_nome LIKE ? OR v.referencia_cliente LIKE ?
                   OR EXISTS (SELECT 1 FROM vendas_itens vi WHERE vi.venda_id = v.id AND vi.descricao LIKE ?)';
            array_push($params, Lista::like($q), Lista::like($q), Lista::like($q), Lista::like($q), Lista::like($q));
            $dig = preg_replace('/\D/', '', $q) ?? '';
            if (strlen($dig) >= 5) {
                $w .= ' OR p.documento LIKE ?';
                $params[] = $dig . '%';
            }
            if (ctype_digit($num)) {
                $w .= ' OR v.numero = ?';
                $params[] = (int) $num;
            }
            $where[] = $w . ')';
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $f @return array{0:?string,1:?string} */
    private function intervalo(array $f): array
    {
        $hoje = date('Y-m-d');
        return match ($f['periodo']) {
            'hoje' => [$hoje, $hoje],
            'semana' => [date('Y-m-d', (int) strtotime('monday this week')), $hoje],
            'mes' => [date('Y-m-01'), $hoje],
            'mes_anterior' => [date('Y-m-01', (int) strtotime('first day of last month')), date('Y-m-t', (int) strtotime('first day of last month'))],
            '90d' => [date('Y-m-d', (int) strtotime('-89 days')), $hoje],
            'personalizado' => [$f['de'] ?? $f['ate'], $f['ate'] ?? $f['de']],
            default => [null, null],
        };
    }

    private function dataIso(string $v): ?string
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $dt && $dt->format('Y-m-d') === $v ? $v : null;
    }

    /** @return array<int,string> vendedores com vendas na empresa ou ativos */
    private function vendedores(): array
    {
        if (!Auth::can('vendas.todas')) {
            return [];
        }
        $rows = DB::all(
            'SELECT u.id, u.nome, u.ativo FROM usuarios u WHERE u.ativo = 1 OR EXISTS (SELECT 1 FROM vendas v WHERE v.vendedor_id = u.id AND v.empresa_id = ?) ORDER BY u.ativo DESC, u.nome',
            [Empresa::id()]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $r['nome'] . ((int) $r['ativo'] ? '' : ' (inativo)');
        }
        return $out;
    }

    /** Vendas::sobEncomenda e afins ficam no domínio; aqui só a leitura da lista. */
    public static function situacaoTexto(array $r): string
    {
        if ($r['status'] === 'ORCAMENTO' && $r['validade'] !== null && (string) $r['validade'] < date('Y-m-d')) {
            return 'vencida';
        }
        return '';
    }
}
