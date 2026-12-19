<?php

declare(strict_types=1);

namespace Erp\Http\Crm;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Crm;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Funil em kanban (oportunidades abertas por etapa) e lista com as fechadas. */
final class FunilController extends Controller
{
    public const PERIODOS = [
        '' => 'Qualquer previsão', 'atrasadas' => 'Previsão vencida', 'mes' => 'Fecha este mês',
        'proximo' => 'Fecha no próximo mês', '90' => 'Próximos 90 dias', 'sem' => 'Sem previsão',
    ];

    public function index(Request $req): Response
    {
        $f = self::filtrosDe($req);
        [$where, $params] = self::where($f);
        $etapas = Crm::etapas();
        $cards = DB::all(
            "SELECT o.id, o.titulo, o.etapa_id, o.valor_estimado, o.previsao_fechamento, o.origem, o.ordem, o.versao, o.demo,
                    o.etapa_desde, o.contato_nome, o.rfq_peca, p.nome AS cliente, u.nome AS responsavel
             FROM oportunidades o LEFT JOIN parceiros p ON p.id = o.parceiro_id LEFT JOIN usuarios u ON u.id = o.responsavel_id
             WHERE o.status = 'ABERTA' AND $where ORDER BY o.ordem, o.id LIMIT 600",
            $params
        );
        $proximas = self::proximas(array_map(static fn (array $c): int => (int) $c['id'], $cards));
        $agora = date('Y-m-d H:i:s');
        $colunas = [];
        foreach ($etapas as $e) {
            $colunas[(int) $e['id']] = $e + ['cards' => [], 'total' => 0, 'ponderado' => 0];
        }
        $resumo = ['total' => 0, 'ponderado' => 0, 'qtd' => 0, 'atrasadas' => 0, 'sem_atividade' => 0];
        foreach ($cards as $c) {
            $col = (int) $c['etapa_id'];
            if (!isset($colunas[$col])) {
                continue;
            }
            $valor = Dec::cents((string) $c['valor_estimado']);
            $c['valor'] = $valor;
            $c['proxima'] = $proximas[(int) $c['id']] ?? null;
            $c['atrasada'] = $c['proxima'] !== null && $c['proxima']['vencimento'] !== null && $c['proxima']['vencimento'] < $agora;
            $colunas[$col]['cards'][] = $c;
            $colunas[$col]['total'] += $valor;
            $colunas[$col]['ponderado'] += Crm::ponderado($valor, (int) $colunas[$col]['probabilidade']);
            $resumo['total'] += $valor;
            $resumo['qtd']++;
            $resumo['atrasadas'] += $c['atrasada'] ? 1 : 0;
            $resumo['sem_atividade'] += $c['proxima'] === null ? 1 : 0;
        }
        foreach ($colunas as $col) {
            $resumo['ponderado'] += $col['ponderado'];
        }
        $ganhas = DB::one(
            "SELECT COUNT(*) qtd, COALESCE(SUM(valor_estimado), 0) valor FROM oportunidades WHERE empresa_id = ? AND status = 'GANHA' AND fechada_em >= ?",
            [Empresa::id(), date('Y-m-01')]
        ) ?? [];
        $resumo['ganhas_qtd'] = (int) ($ganhas['qtd'] ?? 0);
        $resumo['ganhas_valor'] = Dec::cents((string) ($ganhas['valor'] ?? '0'));
        $sugestoes = [];
        foreach ($etapas as $e) {
            $sugestoes[(int) $e['id']] = Crm::sugestao($e) + ['etapa' => $e['nome']];
        }
        return $this->view('crm/funil', [
            'title' => 'Funil de oportunidades', 'colunas' => array_values($colunas), 'resumo' => $resumo, 'f' => $f,
            'responsaveis' => self::responsaveis(), 'origens' => self::origens(), 'sugestoes' => $sugestoes,
            'podeEditar' => Auth::can('crm.editar'),
        ]);
    }

    public function lista(Request $req): Response
    {
        $f = self::filtrosDe($req);
        [$where, $params] = self::where($f);
        $status = in_array($req->query('status'), ['ABERTA', 'GANHA', 'PERDIDA'], true) ? $req->query('status') : '';
        if ($status !== '') {
            $where .= ' AND o.status = ?';
            $params[] = $status;
        }
        $lista = Lista::paginar($req,
            'FROM oportunidades o LEFT JOIN parceiros p ON p.id = o.parceiro_id LEFT JOIN usuarios u ON u.id = o.responsavel_id
             LEFT JOIN crm_etapas e ON e.id = o.etapa_id LEFT JOIN vendas v ON v.id = o.venda_id WHERE ' . $where,
            $params,
            'o.*, p.nome AS cliente, u.nome AS responsavel, e.nome AS etapa, e.probabilidade, v.numero AS venda_numero',
            ['titulo' => 'o.titulo', 'cliente' => 'cliente', 'valor' => 'o.valor_estimado', 'previsao' => 'o.previsao_fechamento',
                'status' => 'o.status', 'criado' => 'o.criado_em', 'fechada' => 'o.fechada_em'],
            '-criado'
        );
        $f['status'] = $status;
        return $this->view('crm/lista', [
            'title' => 'Oportunidades', 'lista' => $lista, 'f' => $f,
            'responsaveis' => self::responsaveis(), 'origens' => self::origens(), 'podeEditar' => Auth::can('crm.editar'),
        ]);
    }

    /** POST JSON {etapa_id, posicao, versao, proxima?:{tipo,titulo,vencimento}} — arrastar e soltar / teclado / menu. */
    public function mover(Request $req): Response
    {
        $in = $req->json() ?: $req->post;
        $proxima = isset($in['proxima']) && is_array($in['proxima']) ? $in['proxima'] : null;
        $r = Crm::mover((int) $req->param('id'), (int) ($in['etapa_id'] ?? 0), (int) ($in['posicao'] ?? 0),
            isset($in['versao']) && $in['versao'] !== '' ? (int) $in['versao'] : null, $proxima);
        $prox = self::proximas([$r['id']])[$r['id']] ?? null;
        return $this->json(['ok' => true, 'versao' => $r['versao'], 'etapa_id' => $r['etapa_id'], 'proxima' => $prox ? [
            'titulo' => $prox['titulo'], 'tipo' => $prox['tipo'], 'quando' => $prox['vencimento'] ? dt($prox['vencimento']) : null,
            'atrasada' => $prox['vencimento'] !== null && $prox['vencimento'] < date('Y-m-d H:i:s'),
        ] : null]);
    }

    /**
     * Próxima atividade pendente (a de vencimento mais cedo) de cada oportunidade.
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public static function proximas(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (DB::all(
            "SELECT id, oportunidade_id, tipo, titulo, vencimento FROM atividades
             WHERE oportunidade_id IN (" . DB::in($ids) . ") AND concluida_em IS NULL AND tipo <> 'NOTA'
             ORDER BY vencimento IS NULL, vencimento, id",
            $ids
        ) as $a) {
            $out[(int) $a['oportunidade_id']] ??= $a;
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function filtrosDe(Request $req): array
    {
        $resp = $req->query('responsavel');
        return [
            'q' => trim($req->query('q')),
            'responsavel' => $resp === 'meus' || ctype_digit($resp) ? $resp : '',
            'origem' => mb_substr(trim($req->query('origem')), 0, 40),
            'periodo' => array_key_exists($req->query('periodo'), self::PERIODOS) ? $req->query('periodo') : '',
        ];
    }

    /** @param array<string,string> $f @return array{0:string,1:list<mixed>} */
    private static function where(array $f): array
    {
        $w = ['o.empresa_id = ?'];
        $p = [Empresa::id()];
        if ($f['q'] !== '') {
            $w[] = '(o.titulo LIKE ? OR o.contato_nome LIKE ? OR o.rfq_peca LIKE ? OR o.rfq_referencia LIKE ? OR o.parceiro_id IN (SELECT id FROM parceiros WHERE nome LIKE ? OR fantasia LIKE ?))';
            array_push($p, ...array_fill(0, 6, Lista::like($f['q'])));
        }
        if ($f['responsavel'] === 'meus') {
            $w[] = 'o.responsavel_id = ?';
            $p[] = Auth::id();
        } elseif ($f['responsavel'] !== '') {
            $w[] = 'o.responsavel_id = ?';
            $p[] = (int) $f['responsavel'];
        }
        if ($f['origem'] !== '') {
            $w[] = 'o.origem = ?';
            $p[] = $f['origem'];
        }
        $hoje = date('Y-m-d');
        switch ($f['periodo']) {
            case 'atrasadas':
                $w[] = 'o.previsao_fechamento < ?';
                $p[] = $hoje;
                break;
            case 'mes':
                $w[] = 'o.previsao_fechamento BETWEEN ? AND ?';
                array_push($p, date('Y-m-01'), date('Y-m-t'));
                break;
            case 'proximo':
                $t = strtotime(date('Y-m-01') . ' +1 month');
                $w[] = 'o.previsao_fechamento BETWEEN ? AND ?';
                array_push($p, date('Y-m-01', $t), date('Y-m-t', $t));
                break;
            case '90':
                $w[] = 'o.previsao_fechamento BETWEEN ? AND ?';
                array_push($p, $hoje, date('Y-m-d', strtotime('+90 days')));
                break;
            case 'sem':
                $w[] = 'o.previsao_fechamento IS NULL';
                break;
        }
        return [implode(' AND ', $w), $p];
    }

    /** @return array<int|string,string> */
    public static function responsaveis(): array
    {
        return array_column(DB::all('SELECT id, nome FROM usuarios WHERE ativo = 1 ORDER BY nome'), 'nome', 'id');
    }

    /** @return array<string,string> origens da lista + as já usadas nesta empresa */
    public static function origens(): array
    {
        $o = Crm::ORIGENS;
        foreach (DB::col('SELECT DISTINCT origem FROM oportunidades WHERE empresa_id = ? AND origem IS NOT NULL ORDER BY origem', [Empresa::id()]) as $x) {
            if (!in_array($x, $o, true)) {
                $o[] = (string) $x;
            }
        }
        return array_combine($o, $o);
    }
}
