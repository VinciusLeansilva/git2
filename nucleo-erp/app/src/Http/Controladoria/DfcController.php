<?php

declare(strict_types=1);

namespace Erp\Http\Controladoria;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Dfc;
use Erp\Platform\Auth;

/** Demonstração dos fluxos de caixa: realizado (baixas) e projetado (títulos em aberto e recorrências). */
final class DfcController extends Controller
{
    private const HORIZONTES = ['30' => '30 dias', '60' => '60 dias', '90' => '90 dias', '180' => '180 dias'];

    public function index(Request $req): Response
    {
        $this->exigirVisaoConsolidada();
        $aba = $req->query('aba') === 'projetado' ? 'projetado' : 'realizado';
        $esc = Filtros::escopo($req);
        $dados = ['title' => 'Fluxo de caixa', 'aba' => $aba, 'esc' => $esc, 'empresas' => Filtros::empresas(), 'horizontes' => self::HORIZONTES, 'aviso' => null];
        if ($aba === 'realizado') {
            $per = Filtros::periodo($req);
            [$agrupar, $aviso] = $this->agrupamento($req, $per['de'], $per['ate'], 'mes');
            $dados += ['per' => $per, 'agrupar' => $agrupar, 'r' => Dfc::realizadoPor($per['de'], $per['ate'], $agrupar, $esc['empresas'])];
            $dados['aviso'] = $aviso ?? $per['aviso'];
        } else {
            $horizonte = isset(self::HORIZONTES[$req->query('horizonte')]) ? (int) $req->query('horizonte') : 90;
            $agrupar = isset(Dfc::AGRUPAMENTOS[$req->query('agrupar')]) ? $req->query('agrupar') : 'semana';
            if ($agrupar === 'dia' && $horizonte > 90) {
                $agrupar = 'semana';
                $dados['aviso'] = 'Para horizontes acima de 90 dias o fluxo é agrupado por semana.';
            }
            $vencidos = $req->query('vencidos', '1') === '1';
            $dados += ['horizonte' => $horizonte, 'agrupar' => $agrupar, 'vencidos' => $vencidos,
                'p' => Dfc::projecao($horizonte, $agrupar, $esc['empresas'], $vencidos)];
        }
        return $this->view('controladoria/dfc/index', $dados);
    }

    public function exportar(Request $req): Response
    {
        $this->exigirVisaoConsolidada();
        $esc = Filtros::escopo($req);
        if ($req->query('aba') === 'projetado') {
            $horizonte = isset(self::HORIZONTES[$req->query('horizonte')]) ? (int) $req->query('horizonte') : 90;
            $agrupar = isset(Dfc::AGRUPAMENTOS[$req->query('agrupar')]) ? $req->query('agrupar') : 'semana';
            $p = Dfc::projecao($horizonte, $agrupar, $esc['empresas'], $req->query('vencidos', '1') === '1');
            $cab = ['Início', 'Fim', 'Saldo inicial'];
            foreach (Dfc::GRUPOS as $rot) {
                array_push($cab, $rot . ' — entradas', $rot . ' — saídas');
            }
            array_push($cab, 'Entradas', 'Saídas', 'Saldo final');
            $rows = [];
            foreach ($p['periodos'] as $x) {
                $o = [d($x['inicio']), d($x['fim']), Filtros::csvMoney($x['saldo_inicial'])];
                foreach (array_keys(Dfc::GRUPOS) as $g) {
                    array_push($o, Filtros::csvMoney($x['grupos'][$g]['entradas']), Filtros::csvMoney($x['grupos'][$g]['saidas']));
                }
                array_push($o, Filtros::csvMoney($x['entradas']), Filtros::csvMoney($x['saidas']), Filtros::csvMoney($x['saldo_final']));
                $rows[] = $o;
            }
            return Csv::response('fluxo-projetado-' . $p['hoje'] . '.csv', $cab, $rows);
        }
        $per = Filtros::periodo($req);
        [$agrupar] = $this->agrupamento($req, $per['de'], $per['ate'], 'mes');
        $r = Dfc::realizadoPor($per['de'], $per['ate'], $agrupar, $esc['empresas']);
        $cab = ['Código', 'Linha / conta'];
        foreach ($r['periodos'] as $x) {
            $cab[] = $x['inicio'] === $x['fim'] ? d($x['inicio']) : d($x['inicio']) . ' a ' . d($x['fim']);
        }
        $cab[] = 'Total';
        $rows = [];
        $per0 = static fn (string $rot, array $vals, int $tot): array => array_merge(['', $rot], array_map([Filtros::class, 'csvMoney'], $vals), [Filtros::csvMoney($tot)]);
        $rows[] = $per0('Saldo inicial', array_column($r['periodos'], 'saldo_inicial'), $r['saldo_inicial']);
        foreach ($r['grupos'] as $g) {
            $rows[] = $per0($g['rotulo'], array_values($g['periodos']), $g['total']);
            foreach ($g['contas'] as $c) {
                $rows[] = array_merge([(string) $c['codigo'], '   ' . $c['nome']], array_map([Filtros::class, 'csvMoney'], array_values($c['periodos'])), [Filtros::csvMoney($c['total'])]);
            }
        }
        $rows[] = $per0('Geração de caixa', array_column($r['periodos'], 'geracao'), $r['geracao']);
        $rows[] = $per0('Ajustes de saldo (contas abertas no período)', array_column($r['periodos'], 'ajuste'), $r['ajuste']);
        $rows[] = $per0('Saldo final', array_column($r['periodos'], 'saldo_final'), $r['saldo_final']);
        return Csv::response('fluxo-realizado-' . $per['de'] . '-a-' . $per['ate'] . '.csv', $cab, $rows);
    }

    /** @return array{0:string,1:?string} */
    private function agrupamento(Request $req, string $de, string $ate, string $padrao): array
    {
        $ag = isset(Dfc::AGRUPAMENTOS[$req->query('agrupar')]) ? $req->query('agrupar') : $padrao;
        $dias = (int) ((strtotime($ate) - strtotime($de)) / 86400) + 1;
        if ($ag === 'dia' && $dias > 62) {
            return ['semana', 'Períodos acima de 62 dias são agrupados por semana para caber na tela.'];
        }
        if ($ag === 'semana' && $dias > 370) {
            return ['mes', 'Períodos acima de um ano são agrupados por mês.'];
        }
        return [$ag, null];
    }

    private function exigirVisaoConsolidada(): void
    {
        if (Auth::centrosPermitidos() !== null) {
            throw new HttpException(403, 'O fluxo de caixa é consolidado da empresa e não se divide por centro de custo. Seu perfil vê apenas os centros que gerencia — consulte a DRE e o orçado x realizado.');
        }
    }
}
