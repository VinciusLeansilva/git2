<?php

declare(strict_types=1);

namespace Erp\Http\Controladoria;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Dre;
use Erp\Http\Financeiro\Carteira;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/** DRE gerencial (competência ou caixa) com colunas mensais, comparativos e drill-down até o lançamento. */
final class DreController extends Controller
{
    public function index(Request $req): Response
    {
        [$f, $per, $esc] = $this->filtros($req);
        $dre = Dre::relatorio($f);
        return $this->view('controladoria/dre/index', [
            'title' => 'DRE gerencial', 'dre' => $dre, 'per' => $per, 'esc' => $esc, 'f' => $f,
            'empresas' => Filtros::empresas(), 'centros' => Filtros::opcoesCentros(), 'unidades' => Empresa::unidadesRateio(),
            'restrito' => Auth::centrosPermitidos() !== null,
        ]);
    }

    public function lancamentos(Request $req): Response
    {
        [$f, $per, $esc] = $this->filtros($req, 'intervalo');
        $conta = (int) $req->query('conta');
        $r = Dre::lancamentos($f, $conta);
        $porPagina = 50;
        $total = count($r['linhas']);
        $pages = max(1, (int) ceil($total / $porPagina));
        $page = min($pages, max(1, (int) $req->query('page', '1')));
        $linhas = array_slice($r['linhas'], ($page - 1) * $porPagina, $porPagina);
        $origens = Carteira::origens(array_map(static fn (array $l): array => ['id' => $l['id'], 'origem' => $l['origem'], 'origem_id' => $l['origem_id']], $linhas));
        return $this->view('controladoria/dre/lancamentos', [
            'title' => 'Lançamentos de ' . $r['conta']['codigo'] . ' ' . $r['conta']['nome'], 'r' => $r, 'linhas' => $linhas, 'origens' => $origens,
            'lista' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'perPage' => $porPagina], 'per' => $per, 'esc' => $esc, 'f' => $f,
            'podeTitulos' => Auth::can('financeiro.ver'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$f, $per] = $this->filtros($req);
        $dre = Dre::relatorio($f);
        $cab = ['Código', 'Linha / conta'];
        $multi = count($dre['meses']) > 1;
        if ($multi) {
            foreach ($dre['meses'] as $ym) {
                $cab[] = competencia($ym . '-01');
            }
        }
        array_push($cab, 'Total', '% receita líquida', 'Período anterior', 'Variação %', 'Orçado', 'Variação x orçado %');
        $linha = static function (string $cod, string $rot, array $x) use ($dre, $multi): array {
            $o = [$cod, $rot];
            if ($multi) {
                foreach ($dre['meses'] as $ym) {
                    $o[] = Filtros::csvMoney($x['meses'][$ym] ?? 0);
                }
            }
            array_push($o, Filtros::csvMoney($x['valor']), Filtros::csvPct($x['av']), Filtros::csvMoney($x['anterior']), Filtros::csvPct($x['ah']),
                Filtros::csvMoney($x['orcado']), Filtros::csvPct($x['var_orcado']));
            return $o;
        };
        $rows = [];
        foreach ($dre['linhas'] as $l) {
            $rows[] = $linha('', str_starts_with($l['rotulo'], '= ') ? mb_strtoupper(substr($l['rotulo'], 2)) : $l['rotulo'], $l);
            foreach ($l['subgrupos'] as $sg) {
                if ($sg['rotulo'] !== null) {
                    $rows[] = $linha('', '   ' . $sg['rotulo'], $sg);
                }
                foreach ($sg['contas'] as $c) {
                    $rows[] = $linha((string) $c['codigo'], '      ' . $c['nome'], $c);
                }
            }
        }
        return Csv::response('dre-' . ($f['regime'] ?? 'competencia') . '-' . $f['de'] . '-a-' . $f['ate'] . '.csv', $cab, $rows);
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>} */
    private function filtros(Request $req, string $padrao = 'mes'): array
    {
        $per = Filtros::periodo($req, $padrao);
        $esc = Filtros::escopo($req);
        $regime = $req->query('regime') === 'caixa' ? 'caixa' : 'competencia';
        $comparar = $req->query('comparar') === 'ano_anterior' ? 'ano_anterior' : 'anterior';
        $f = ['de' => $per['de'], 'ate' => $per['ate'], 'regime' => $regime, 'comparar' => $comparar, 'empresas' => $esc['empresas'],
            'centros' => $esc['centros'], 'unidade_id' => $esc['unidade_id'] ?: null];
        return [$f, $per, $esc];
    }
}
