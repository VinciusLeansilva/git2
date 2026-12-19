<?php

declare(strict_types=1);

namespace Erp\Http\Controladoria;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Orcamento;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Support\Dec;

/** Fila de despesas bloqueadas pelo orçamento: o aprovador decide e, se aprovar, o título é criado no contas a pagar. */
final class SolicitacoesController extends Controller
{
    public const STATUS = ['PENDENTE' => ['Pendente', 'yellow'], 'APROVADA' => ['Aprovada', 'green'], 'REJEITADA' => ['Rejeitada', 'red']];

    public function index(Request $req): Response
    {
        $grupo = Empresa::grupo();
        $status = $req->query('status', 'PENDENTE');
        if ($status !== 'todas' && !isset(self::STATUS[$status])) {
            $status = 'PENDENTE';
        }
        $where = 'FROM solicitacoes_despesa s JOIN usuarios u ON u.id = s.solicitante_id JOIN plano_contas pc ON pc.id = s.plano_conta_id
                  LEFT JOIN centros_custo cc ON cc.id = s.centro_custo_id WHERE s.empresa_id IN (' . DB::in($grupo) . ')';
        $params = $grupo;
        if ($status !== 'todas') {
            $where .= ' AND s.status = ?';
            $params[] = $status;
        }
        $lista = Lista::paginar($req, $where, $params,
            's.*, u.nome AS solicitante, pc.codigo AS conta_codigo, pc.nome AS conta_nome, cc.codigo AS cc_codigo, cc.nome AS cc_nome',
            ['criado_em' => 's.criado_em', 'valor' => 's.valor_total', 'excedente' => 's.excedente'], $status === 'PENDENTE' ? 'criado_em' : '-criado_em');
        $contagem = [];
        foreach (DB::all('SELECT status, COUNT(*) n FROM solicitacoes_despesa WHERE empresa_id IN (' . DB::in($grupo) . ') GROUP BY status', $grupo) as $r) {
            $contagem[$r['status']] = (int) $r['n'];
        }
        return $this->view('controladoria/orcamento/solicitacoes/index', ['title' => 'Solicitações acima do orçamento', 'lista' => $lista, 'status' => $status, 'contagem' => $contagem]);
    }

    public function ver(Request $req): Response
    {
        $s = $this->carregar((int) $req->param('id'));
        $podeDecidir = Auth::can('controladoria.aprovar');
        if (!$podeDecidir && (int) $s['solicitante_id'] !== Auth::id()) {
            throw new HttpException(403, 'Somente aprovadores do orçamento ou quem fez o pedido podem ver esta solicitação.');
        }
        $payload = json_decode((string) $s['payload'], true) ?: [];
        $rateio = [];
        foreach ((array) ($payload['rateio'] ?? []) as $r) {
            $ccId = (int) ($r['centro_custo_id'] ?? 0);
            $rateio[] = ['centro' => $ccId ? (string) DB::val("SELECT CONCAT(codigo, ' ', nome) FROM centros_custo WHERE id = ?", [$ccId]) : '—',
                'valor' => isset($r['valor']) ? (int) $r['valor'] : null, 'percentual' => $r['percentual'] ?? null];
        }
        $parceiro = !empty($payload['parceiro_id']) ? DB::val('SELECT nome FROM parceiros WHERE id = ?', [(int) $payload['parceiro_id']]) : null;
        $parcelas = isset($payload['parcelas_lista']) && is_array($payload['parcelas_lista']) ? $payload['parcelas_lista'] : [];
        // Consumo atual do orçamento da conta/centro na competência pedida.
        $consumo = null;
        $comp = (string) ($payload['data_competencia'] ?? $payload['data_vencimento'] ?? '');
        if ($s['centro_custo_id'] && preg_match('/^(\d{4})-(\d{2})/', $comp, $m)) {
            $ano = (int) $m[1];
            $mes = (int) $m[2];
            $versao = Orcamento::versaoVigente($ano, Empresa::raiz((int) $s['empresa_id']));
            $previsto = $versao ? Dec::cents((string) DB::val('SELECT COALESCE(SUM(valor_previsto), 0) FROM orcamentos WHERE versao_id = ? AND plano_conta_id = ? AND centro_custo_id = ? AND mes = ?',
                [$versao, (int) $s['plano_conta_id'], (int) $s['centro_custo_id'], $mes])) : 0;
            $realizado = Orcamento::realizadoMes(Empresa::raiz((int) $s['empresa_id']), (int) $s['plano_conta_id'], (int) $s['centro_custo_id'], $ano, $mes);
            $consumo = ['ano' => $ano, 'mes' => $mes, 'previsto' => $previsto, 'realizado' => $realizado, 'sem' => Orcamento::semaforo($previsto, $realizado)];
        }
        return $this->view('controladoria/orcamento/solicitacoes/show', [
            'title' => 'Solicitação #' . (int) $s['id'], 's' => $s, 'payload' => $payload, 'rateio' => $rateio, 'parceiro' => $parceiro, 'parcelas' => $parcelas,
            'consumo' => $consumo, 'podeDecidir' => $podeDecidir && $s['status'] === 'PENDENTE',
            'propria' => (int) $s['solicitante_id'] === Auth::id() && !Auth::isAdmin(),
            'historico' => Historico::de('solicitacoes_despesa', (int) $s['id'], 20), 'podeTitulo' => Auth::can('financeiro.ver'),
        ]);
    }

    public function aprovar(Request $req): Response
    {
        $s = $this->carregar((int) $req->param('id'));
        $parecer = trim($req->str('parecer'));
        $lanc = Orcamento::aprovar((int) $s['id'], $parecer !== '' ? $parecer : null);
        $this->flash('success', 'Despesa aprovada e lançada no contas a pagar (título #' . $lanc . '). O solicitante foi avisado.');
        return $this->redirect('/controladoria/orcamento/solicitacoes/' . (int) $s['id']);
    }

    public function rejeitar(Request $req): Response
    {
        $s = $this->carregar((int) $req->param('id'));
        Orcamento::rejeitar((int) $s['id'], $req->str('motivo'));
        $this->flash('success', 'Solicitação rejeitada. O solicitante recebeu o parecer.');
        return $this->redirect('/controladoria/orcamento/solicitacoes');
    }

    /** @return array<string,mixed> */
    private function carregar(int $id): array
    {
        $grupo = Empresa::grupo();
        $s = DB::one(
            'SELECT s.*, u.nome AS solicitante, d.nome AS decisor, pc.codigo AS conta_codigo, pc.nome AS conta_nome, cc.codigo AS cc_codigo, cc.nome AS cc_nome
             FROM solicitacoes_despesa s JOIN usuarios u ON u.id = s.solicitante_id LEFT JOIN usuarios d ON d.id = s.decidido_por
             JOIN plano_contas pc ON pc.id = s.plano_conta_id LEFT JOIN centros_custo cc ON cc.id = s.centro_custo_id
             WHERE s.id = ? AND s.empresa_id IN (' . DB::in($grupo) . ')',
            array_merge([$id], $grupo)
        );
        if (!$s) {
            throw new HttpException(404, 'Solicitação não encontrada.');
        }
        return $s;
    }
}
