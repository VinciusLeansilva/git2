<?php

declare(strict_types=1);

namespace Erp\Http\Controladoria;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\CentrosCusto;
use Erp\Domain\Orcamento;
use Erp\Domain\PlanoContas;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;

/** Orçamento empresarial: orçado x realizado com semáforo, versões, grade conta x 12 meses e políticas de controle. */
final class OrcamentoController extends Controller
{
    public function index(Request $req): Response
    {
        $raiz = Empresa::raiz();
        $ano = preg_match('/^20\d{2}$/', $req->query('ano')) ? (int) $req->query('ano') : (int) date('Y');
        $mes = (int) $req->query('mes', (string) ($ano === (int) date('Y') ? (int) date('n') : 12));
        $mes = max(1, min(12, $mes));
        $versoes = DB::all(
            'SELECT v.*, u.nome AS aprovado_por_nome, (SELECT COUNT(*) FROM orcamentos o WHERE o.versao_id = v.id) AS celulas,
                    (SELECT COALESCE(SUM(o.valor_previsto), 0) FROM orcamentos o WHERE o.versao_id = v.id) AS total
             FROM orcamentos_versoes v LEFT JOIN usuarios u ON u.id = v.aprovado_por WHERE v.empresa_id = ? ORDER BY v.ano DESC, v.vigente DESC, v.id DESC',
            [$raiz]
        );
        $doAno = array_values(array_filter($versoes, static fn (array $v): bool => (int) $v['ano'] === $ano));
        $versaoId = (int) $req->query('versao');
        if (!in_array($versaoId, array_map(static fn (array $v): int => (int) $v['id'], $doAno), true)) {
            $versaoId = 0;
        }
        $esc = Filtros::escopo($req);
        $cc = $esc['cc'] ? CentrosCusto::descendentes($esc['cc']) : null;
        $acomp = Orcamento::acompanhamento($ano, $mes, $versaoId ?: null, $cc);
        $anos = array_values(array_unique(array_merge([(int) date('Y'), (int) date('Y') + 1], array_map(static fn (array $v): int => (int) $v['ano'], $versoes))));
        rsort($anos);
        return $this->view('controladoria/orcamento/index', [
            'title' => 'Orçado x realizado', 'ano' => $ano, 'mes' => $mes, 'acomp' => $acomp, 'versoes' => $versoes, 'doAno' => $doAno, 'versaoId' => $versaoId,
            'esc' => $esc, 'centros' => Filtros::opcoesCentros(), 'anos' => $anos, 'restrito' => Auth::centrosPermitidos() !== null,
            'politicas' => Orcamento::politicas(), 'contas' => PlanoContas::analiticas(null, Orcamento::TIPOS_GRADE),
            'centrosTodos' => CentrosCusto::arvore(null, false), 'aba' => in_array($req->query('aba'), ['versoes', 'politicas'], true) ? $req->query('aba') : 'acompanhamento',
            'pendentes' => Auth::can('controladoria.aprovar') ? (int) DB::val("SELECT COUNT(*) FROM solicitacoes_despesa WHERE empresa_id IN (" . DB::in(Empresa::grupo()) . ") AND status = 'PENDENTE'", Empresa::grupo()) : 0,
            'podeEditar' => Auth::can('controladoria.orcamento'), 'podeAprovar' => Auth::can('controladoria.aprovar'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        $ano = preg_match('/^20\d{2}$/', $req->query('ano')) ? (int) $req->query('ano') : (int) date('Y');
        $mes = max(1, min(12, (int) $req->query('mes', (string) date('n'))));
        $esc = Filtros::escopo($req);
        $a = Orcamento::acompanhamento($ano, $mes, ((int) $req->query('versao')) ?: null, $esc['cc'] ? CentrosCusto::descendentes($esc['cc']) : null);
        $rows = [];
        foreach ($a['linhas'] as $l) {
            $rows[] = [$l['codigo'], $l['nome'], $l['receita'] ? 'Receita' : 'Custo/despesa', Filtros::csvMoney($l['mes_prev']), Filtros::csvMoney($l['mes_real']), Filtros::csvPct($l['mes_sem']['pct']), $l['mes_sem']['rotulo'],
                Filtros::csvMoney($l['ac_prev']), Filtros::csvMoney($l['ac_real']), Filtros::csvPct($l['ac_sem']['pct']), $l['ac_sem']['rotulo'], Filtros::csvMoney($l['ano_prev'])];
        }
        return Csv::response(sprintf('orcado-realizado-%04d-%02d.csv', $ano, $mes),
            ['Código', 'Conta', 'Natureza', 'Orçado no mês', 'Realizado no mês', '% do mês', 'Situação no mês', 'Orçado acumulado', 'Realizado acumulado', '% acumulado', 'Situação acumulada', 'Orçado no ano'], $rows);
    }

    public function criarVersao(Request $req): Response
    {
        $id = Orcamento::criarVersao($req->int('ano'), $req->str('nome'), $req->str('observacoes'));
        $this->flash('success', 'Versão criada em rascunho. Preencha a grade de cada centro de custo e envie para aprovação.');
        return $this->redirect('/controladoria/orcamento/versoes/' . $id);
    }

    public function copiarVersao(Request $req): Response
    {
        $id = Orcamento::copiarVersao((int) $req->param('id'), $req->str('nome'));
        $this->flash('success', 'Revisão criada em rascunho com os valores da versão de origem.');
        return $this->redirect('/controladoria/orcamento/versoes/' . $id);
    }

    public function aprovarVersao(Request $req): Response
    {
        $id = (int) $req->param('id');
        Orcamento::aprovarVersao($id);
        $this->flash('success', 'Versão aprovada: agora é a vigente para alertas e bloqueios de despesas deste ano.');
        return $this->redirect('/controladoria/orcamento/versoes/' . $id);
    }

    public function grade(Request $req): Response
    {
        $id = (int) $req->param('id');
        $centros = array_values(array_filter(Filtros::centros(), static fn (array $c): bool => (int) $c['analitico'] === 1 && (int) $c['ativo'] === 1));
        $cc = (int) $req->query('cc');
        if (!in_array($cc, array_map(static fn (array $c): int => (int) $c['id'], $centros), true)) {
            $cc = (int) ($centros[0]['id'] ?? 0);
        }
        if ($cc === 0) {
            $this->flash('warning', 'Você não gerencia nenhum centro de custo analítico ativo para orçar.');
            return $this->redirect('/controladoria/orcamento?aba=versoes');
        }
        $g = Orcamento::grade($id, $cc);
        $totaisCc = [];
        foreach (DB::all('SELECT centro_custo_id, SUM(valor_previsto) t FROM orcamentos WHERE versao_id = ? GROUP BY centro_custo_id', [$id]) as $r) {
            $totaisCc[(int) $r['centro_custo_id']] = \Erp\Support\Dec::cents((string) $r['t']);
        }
        // Rótulos legíveis para a trilha de auditoria da grade (chaves "conta/mês").
        $rotulos = ['centro_custo_id' => 'Centro de custo', 'celulas' => 'Células gravadas'];
        foreach (DB::all('SELECT id, codigo, nome FROM plano_contas WHERE empresa_id = ? AND analitica = 1', [Empresa::raiz()]) as $c) {
            for ($m = 1; $m <= 12; $m++) {
                $rotulos[$c['id'] . '/' . $m] = $c['codigo'] . ' ' . $c['nome'] . ' · ' . mes_nome($m, true);
            }
        }
        return $this->view('controladoria/orcamento/grade', [
            'rotulos' => $rotulos,
            'title' => $g['versao']['nome'] . ' — ' . $g['centro']['nome'], 'g' => $g, 'centros' => $centros, 'cc' => $cc, 'totaisCc' => $totaisCc,
            'editavel' => $g['versao']['status'] === 'RASCUNHO' && Auth::can('controladoria.orcamento'),
            'podeAprovar' => Auth::can('controladoria.aprovar'), 'podeEditar' => Auth::can('controladoria.orcamento'),
            'historico' => Historico::de('orcamentos_versoes', $id, 30),
        ]);
    }

    public function salvarGrade(Request $req): Response
    {
        $id = (int) $req->param('id');
        $cc = $req->int('cc');
        $n = Orcamento::salvarGrade($id, $cc, $req->arr('v'), $req->int('versao') ?: null);
        $this->flash('success', $n > 0 ? plural($n, 'célula alterada', 'células alteradas') . ($n === 1 ? ' e registrada' : ' e registradas') . ' na auditoria.' : 'Nenhum valor foi alterado.');
        return $this->redirect('/controladoria/orcamento/versoes/' . $id . '?cc=' . $cc);
    }

    public function salvarPolitica(Request $req): Response
    {
        Orcamento::salvarPolitica($req->post);
        $this->flash('success', 'Política de controle salva. Ela vale para os próximos lançamentos.');
        return $this->redirect('/controladoria/orcamento?aba=politicas');
    }

    public function removerPolitica(Request $req): Response
    {
        Orcamento::removerPolitica((int) $req->param('id'), $req->str('motivo'));
        $this->flash('success', 'Política removida. Passa a valer a regra mais geral.');
        return $this->redirect('/controladoria/orcamento?aba=politicas');
    }
}
