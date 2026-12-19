<?php

declare(strict_types=1);

namespace Erp\Http\Producao;

use Erp\Core\Controller;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Programacao;
use Erp\Domain\Producao\Recursos;
use Erp\Platform\Auth;

/** Grade semanal por recurso, carga, OPs em risco/atrasadas e reprogramação. */
final class ProgramacaoController extends Controller
{
    public function index(Request $req): Response
    {
        $ref = preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('semana')) ? $req->query('semana') : date('Y-m-d');
        $segunda = Calendario::segunda($ref);
        $dom = Calendario::somar($segunda, 6);
        $recursos = array_values(array_filter(Recursos::listar(true), static fn (array $r): bool => $r['tipo'] !== 'TERCEIRO'));
        $etapas = Programacao::etapasNoPeriodo($segunda, $dom);
        $porRecurso = [];
        foreach ($etapas as $e) {
            $porRecurso[(int) ($e['recurso_id'] ?? 0)][] = $e;
        }
        return $this->view('producao/programacao/index', [
            'title' => 'Programação e carga', 'segunda' => $segunda, 'domingo' => $dom, 'recursos' => $recursos, 'porRecurso' => $porRecurso,
            'carga' => Programacao::carga($segunda), 'risco' => Programacao::risco(), 'podeEditar' => Auth::can('producao.editar'),
            'todosRecursos' => Recursos::listar(true), 'semAlocacao' => $porRecurso[0] ?? [],
        ]);
    }

    public function mover(Request $req): Response
    {
        $r = Programacao::mover((int) $req->param('id'), $req->str('inicio'), $req->int('recurso_id') ?: null);
        if ($req->wantsJson()) {
            return $this->json(['ok' => true] + $r);
        }
        $this->flash('success', 'Etapa reprogramada para ' . d($r['inicio']) . ' a ' . d($r['fim']) . '.');
        return $this->back($req, '/producao/programacao');
    }
}
