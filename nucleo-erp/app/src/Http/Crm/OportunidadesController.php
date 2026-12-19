<?php

declare(strict_types=1);

namespace Erp\Http\Crm;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Crm;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Platform\Repo;

/** Ficha da oportunidade: cadastro com dados da RFQ, atividades, mudança de etapa, ganho e perda. */
final class OportunidadesController extends Controller
{
    public function atalhoNova(Request $req): Response
    {
        return $this->redirect('/crm/oportunidades/nova' . ($req->query('parceiro_id') !== '' ? '?parceiro_id=' . (int) $req->query('parceiro_id') : ''));
    }

    public function novo(Request $req): Response
    {
        $etapas = Crm::etapas();
        if (!$etapas) {
            throw new HttpException(409, 'Nenhuma etapa do funil cadastrada. Peça ao administrador para configurar as etapas do CRM.');
        }
        $etapa = (int) $req->query('etapa_id') ?: (int) $etapas[0]['id'];
        $o = ['id' => null, 'etapa_id' => $etapa, 'responsavel_id' => Auth::id(), 'status' => 'ABERTA',
            'previsao_fechamento' => date('Y-m-d', strtotime('+30 days'))];
        if (($pid = (int) $req->query('parceiro_id')) > 0) {
            $p = DB::one('SELECT id, nome FROM parceiros WHERE id = ? AND ativo = 1', [$pid]);
            if ($p) {
                $o['parceiro_id'] = (int) $p['id'];
                $o['cliente'] = $p['nome'];
            }
        }
        $sel = array_values(array_filter($etapas, static fn (array $e): bool => (int) $e['id'] === $etapa))[0] ?? $etapas[0];
        return $this->form($o, Crm::sugestao($sel));
    }

    public function criar(Request $req): Response
    {
        $id = Crm::salvar(null, $req->post);
        $this->flash('success', 'Oportunidade criada no funil com a próxima atividade agendada.');
        return $this->redirect($req->str('_depois') === 'novo' ? '/crm/oportunidades/nova' : '/crm/oportunidades/' . $id);
    }

    public function editar(Request $req): Response
    {
        $o = $this->carregar((int) $req->param('id'));
        return $this->form($o, null);
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->carregar($id);
        Crm::salvar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Oportunidade atualizada.');
        return $this->redirect('/crm/oportunidades/' . $id);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $o = $this->carregar($id);
        $atividades = DB::all(
            'SELECT a.*, u.nome AS responsavel, c.nome AS criado_por_nome FROM atividades a
             LEFT JOIN usuarios u ON u.id = a.responsavel_id LEFT JOIN usuarios c ON c.id = a.criado_por
             WHERE a.oportunidade_id = ? ORDER BY a.concluida_em IS NOT NULL, COALESCE(a.concluida_em, a.vencimento) DESC, a.id DESC',
            [$id]
        );
        $pendentes = array_values(array_filter($atividades, static fn (array $a): bool => $a['concluida_em'] === null && $a['tipo'] !== 'NOTA'));
        usort($pendentes, static fn (array $a, array $b): int => [$a['vencimento'] === null, $a['vencimento']] <=> [$b['vencimento'] === null, $b['vencimento']]);
        $feitas = array_values(array_filter($atividades, static fn (array $a): bool => $a['concluida_em'] !== null || $a['tipo'] === 'NOTA'));
        $propostas = DB::all(
            "SELECT id, numero, tipo, status, total, data_emissao FROM vendas
             WHERE empresa_id = ? AND (oportunidade_id = ? OR id = ?) ORDER BY id DESC LIMIT 20",
            [Empresa::id(), $id, (int) ($o['venda_id'] ?? 0)]
        );
        $doCliente = $o['parceiro_id'] ? DB::all(
            "SELECT id, numero, status, total, data_emissao FROM vendas WHERE empresa_id = ? AND cliente_id = ? AND oportunidade_id IS NULL
               AND status IN ('ORCAMENTO','APROVADO') ORDER BY id DESC LIMIT 10",
            [Empresa::id(), (int) $o['parceiro_id']]
        ) : [];
        $etapas = Crm::etapas();
        $sugestoes = [];
        foreach ($etapas as $e) {
            $sugestoes[(int) $e['id']] = Crm::sugestao($e) + ['etapa' => $e['nome']];
        }
        return $this->view('crm/show', [
            'title' => $o['titulo'], 'o' => $o, 'pendentes' => $pendentes, 'feitas' => $feitas, 'propostas' => $propostas,
            'propostasCliente' => $doCliente, 'etapas' => $etapas, 'sugestoes' => $sugestoes,
            'historico' => array_merge(Historico::de('oportunidades', $id)),
            'podeEditar' => Auth::can('crm.editar'), 'podeVender' => Auth::can('vendas.criar'),
        ]);
    }

    /** Formulário "Mover para…" da ficha (sem JS). */
    public function mover(Request $req): Response
    {
        $id = (int) $req->param('id');
        $proxima = ['tipo' => $req->str('proxima_tipo'), 'titulo' => $req->str('proxima_titulo'), 'vencimento' => $req->str('proxima_vencimento')];
        Crm::mover($id, $req->int('etapa_id'), 0, $req->int('versao') ?: null, array_filter($proxima) ? $proxima : null);
        $this->flash('success', 'Etapa alterada.');
        return $this->redirect('/crm/oportunidades/' . $id);
    }

    public function atividade(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->carregar($id);
        $in = $req->post;
        $in['oportunidade_id'] = $id;
        $aid = Crm::registrarAtividade($in);
        if ($req->wantsJson()) {
            return $this->json(['ok' => true, 'id' => $aid]);
        }
        $this->flash('success', !empty($in['concluida']) || ($in['tipo'] ?? '') === 'NOTA' ? 'Atividade registrada na linha do tempo.' : 'Atividade agendada.');
        return $this->redirect('/crm/oportunidades/' . $id);
    }

    public function concluir(Request $req): Response
    {
        $aid = (int) $req->param('id');
        $a = DB::one('SELECT id, oportunidade_id FROM atividades WHERE id = ? AND empresa_id = ?', [$aid, Empresa::id()]) ?? $this->notFound();
        Crm::concluirAtividade($aid, $req->str('resultado'));
        if ($req->wantsJson()) {
            return $this->json(['ok' => true]);
        }
        $this->flash('success', 'Atividade concluída.');
        return $a['oportunidade_id'] ? $this->redirect('/crm/oportunidades/' . (int) $a['oportunidade_id']) : $this->back($req, '/crm');
    }

    /** Ganhar: vincula uma proposta existente ou abre a proposta técnica nova em vendas, já com o cliente. */
    public function ganhar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $o = $this->carregar($id);
        if ($o['status'] !== 'ABERTA') {
            throw new HttpException(409, 'Esta oportunidade já está fechada.');
        }
        $vendaId = $req->int('venda_id');
        if ($vendaId > 0) {
            Crm::ganhar($id, $vendaId);
            $this->flash('success', 'Oportunidade ganha e vinculada à proposta.');
            return $this->redirect('/vendas/' . $vendaId);
        }
        if (!Auth::can('vendas.criar')) {
            throw new HttpException(403, 'Seu perfil não pode criar propostas em vendas. Peça a um vendedor para montar a proposta técnica.');
        }
        $this->flash('info', 'Monte a proposta técnica. Quando o cliente aprovar, a oportunidade é marcada como ganha automaticamente.');
        return $this->redirect('/vendas/nova?oportunidade_id=' . $id);
    }

    public function perder(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->carregar($id);
        Crm::perder($id, $req->str('motivo_tipo'), $req->str('motivo'));
        $this->flash('success', 'Oportunidade marcada como perdida. O motivo entra no relatório de perdas.');
        return $this->redirect('/crm/oportunidades/' . $id);
    }

    public function reabrir(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->carregar($id);
        Crm::reabrir($id, $req->str('motivo'));
        $this->flash('success', 'Oportunidade reaberta e de volta ao funil.');
        return $this->redirect('/crm/oportunidades/' . $id);
    }

    /** @return array<string,mixed> */
    private function carregar(int $id): array
    {
        $o = DB::one(
            'SELECT o.*, p.nome AS cliente, p.celular AS cliente_celular, p.telefone AS cliente_telefone, p.email AS cliente_email,
                    u.nome AS responsavel, e.nome AS etapa, e.probabilidade, e.cor AS etapa_cor, v.numero AS venda_numero, v.status AS venda_status
             FROM oportunidades o LEFT JOIN parceiros p ON p.id = o.parceiro_id LEFT JOIN usuarios u ON u.id = o.responsavel_id
             LEFT JOIN crm_etapas e ON e.id = o.etapa_id LEFT JOIN vendas v ON v.id = o.venda_id
             WHERE o.id = ? AND o.empresa_id = ?',
            [$id, Empresa::id()]
        );
        return $o ?? $this->notFound();
    }

    /** @param array<string,mixed> $o @param array<string,string>|null $sugestao */
    private function form(array $o, ?array $sugestao): Response
    {
        return $this->view('crm/form', [
            'title' => !empty($o['id']) ? 'Editar oportunidade' : 'Nova oportunidade', 'o' => $o, 'sugestao' => $sugestao,
            'etapas' => Crm::etapas(), 'responsaveis' => FunilController::responsaveis(), 'origens' => FunilController::origens(),
        ]);
    }
}
