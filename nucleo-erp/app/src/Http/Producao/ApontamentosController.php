<?php

declare(strict_types=1);

namespace Erp\Http\Producao;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Producao\Apontamentos;
use Erp\Domain\Producao\Ordens;
use Erp\Domain\Producao\Recursos;
use Erp\Domain\Producao\Requisicoes;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/** Chão de fábrica: cronômetro por OP/etapa/máquina/operador, lançamento manual e requisição de material. */
final class ApontamentosController extends Controller
{
    public function index(Request $req): Response
    {
        $ordemId = (int) $req->query('ordem');
        $ordem = null;
        $etapas = [];
        if ($ordemId > 0) {
            $ordem = DB::one('SELECT o.*, p.nome AS cliente_nome FROM producao_ordens o LEFT JOIN parceiros p ON p.id = o.cliente_id WHERE o.id = ? AND o.empresa_id = ?', [$ordemId, Empresa::id()]);
            if ($ordem) {
                $etapas = array_values(array_filter(Ordens::etapas($ordemId), static fn (array $e): bool => $e['status'] !== 'CONCLUIDA' && $e['recurso_tipo'] !== 'TERCEIRO'));
            }
        }
        $dia = preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('dia')) ? $req->query('dia') : date('Y-m-d');
        $colab = (int) $req->query('operador');
        $verCustos = Auth::can('producao.custos');
        $apontamentos = Apontamentos::doDia($dia, $colab ?: null);
        $total = array_sum(array_map(static fn (array $a): int => $a['estornado'] ? 0 : (int) $a['minutos'], $apontamentos));
        return $this->view('producao/apontamentos/index', [
            'title' => 'Apontamentos', 'ordem' => $ordem, 'etapas' => $etapas, 'etapaSel' => (int) $req->query('etapa'),
            'recursos' => array_values(array_filter(Recursos::listar(true), static fn (array $r): bool => $r['tipo'] !== 'TERCEIRO')),
            'colaboradores' => DB::all('SELECT id, nome, cargo FROM colaboradores WHERE empresa_id = ? AND ativo = 1 ORDER BY nome', [Empresa::raiz()]),
            'emAndamento' => Apontamentos::emAndamento(), 'doDia' => $apontamentos, 'dia' => $dia, 'operadorFiltro' => $colab, 'totalDia' => $total,
            'verCustos' => $verCustos, 'podeApontar' => Auth::can('producao.apontar'), 'podeEditar' => Auth::can('producao.editar'),
            'requisicoes' => $ordem ? Requisicoes::da($ordemId) : [], 'agora' => time(),
        ]);
    }

    public function iniciar(Request $req): Response
    {
        $ordem = $req->int('ordem_id');
        Apontamentos::iniciar($ordem, $req->int('etapa_id'), $req->int('recurso_id'), $req->int('colaborador_id'), $req->str('tipo', 'PRODUCAO'), $req->str('observacao'));
        $this->flash('success', 'Cronômetro ligado. Toque em "Parar" ao terminar.');
        return $this->redirect('/producao/apontamentos?ordem=' . $ordem);
    }

    public function parar(Request $req): Response
    {
        $a = DB::one('SELECT ordem_id FROM producao_apontamentos WHERE id = ? AND empresa_id = ?', [(int) $req->param('id'), Empresa::id()]) ?? $this->notFound();
        $r = Apontamentos::parar((int) $req->param('id'));
        $this->flash('success', 'Apontamento encerrado: ' . \Erp\Domain\Producao\Fmt::horas($r['minutos']) . ($this->verCustos() ? ' · ' . money($r['custo']) : '') . '.');
        return $this->redirect('/producao/apontamentos?ordem=' . $a['ordem_id']);
    }

    public function manual(Request $req): Response
    {
        $ordem = $req->int('ordem_id');
        Apontamentos::lancar($req->post);
        $this->flash('success', 'Apontamento lançado.');
        return $this->redirect('/producao/apontamentos?ordem=' . $ordem);
    }

    private function verCustos(): bool
    {
        return Auth::can('producao.custos');
    }
}
