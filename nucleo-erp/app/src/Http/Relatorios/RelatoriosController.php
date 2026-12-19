<?php

declare(strict_types=1);

namespace Erp\Http\Relatorios;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Relatorios\Comercial;
use Erp\Domain\Relatorios\Gestao;
use Erp\Platform\Auth;
use Erp\Support\Dec;

/** Relatórios gerenciais: cada um tem filtros, totais, gráfico, CSV (?formato=csv) e versão para impressão. */
final class RelatoriosController extends Controller
{
    /** slug => [título, descrição, ícone, permissão extra] */
    public const RELATORIOS = [
        'faturamento' => ['Faturamento por período e tipo', 'Quanto foi faturado por mês/semana/dia e quanto veio de moldes, estampos, peças, serviços e componentes.', 'chart', null],
        'clientes' => ['Faturamento por cliente', 'Ranking dos clientes industriais com recência, frequência e valor (RFV).', 'building', null],
        'abc' => ['Curva ABC de produtos e serviços', 'O que sustenta o faturamento: classe A (80%), B (15%) e C (5%).', 'layers', null],
        'propostas' => ['Propostas técnicas', 'Quantas propostas viraram pedido, valor perdido e os motivos de perda.', 'doc', null],
        'carteira' => ['Carteira de pedidos', 'Pedidos aprovados ainda não faturados, por prazo de entrega.', 'clipboard', null],
        'vendedores' => ['Vendas por vendedor', 'Faturamento, ticket médio e comissão de cada vendedor.', 'users', null],
        'aging' => ['Contas a receber e a pagar por vencimento', 'Aging: a vencer, 1–30, 31–60, 61–90 e mais de 90 dias, por cliente/fornecedor.', 'calendar', 'financeiro.ver'],
        'nfe' => ['NF-e emitidas', 'Notas autorizadas por mês e por CFOP (produção própria, revenda, industrialização).', 'receipt', 'fiscal.ver'],
        'producao' => ['Horas de máquina e custo das OPs', 'Horas apontadas por máquina e custo real × orçado de cada ordem de produção.', 'wrench', 'producao.ver'],
    ];

    public function index(Request $req): Response
    {
        $lista = [];
        foreach (self::RELATORIOS as $slug => $r) {
            if ($this->permitido($slug)) {
                $lista[$slug] = $r;
            }
        }
        return $this->view('relatorios/index', ['title' => 'Relatórios', 'relatorios' => $lista]);
    }

    public function ver(Request $req): Response
    {
        $slug = $req->param('relatorio');
        if (!isset(self::RELATORIOS[$slug])) {
            $this->notFound();
        }
        if (!$this->permitido($slug)) {
            throw new HttpException(403, 'Seu perfil não tem acesso a este relatório.');
        }
        [$de, $ate] = $this->periodo($req);
        $f = ['de' => $de, 'ate' => $ate, 'agrupar' => in_array($req->query('agrupar'), ['dia', 'semana', 'mes'], true) ? $req->query('agrupar') : 'mes',
            'tipo' => $req->query('tipo') === 'PAGAR' ? 'PAGAR' : 'RECEBER'];
        $d = match ($slug) {
            'faturamento' => ['periodos' => Comercial::porPeriodo($de, $ate, $f['agrupar']), 'tipos' => Comercial::porTipo($de, $ate)],
            'clientes' => ['linhas' => Comercial::porCliente($de, $ate)],
            'abc' => ['linhas' => Comercial::abc($de, $ate)],
            'propostas' => ['p' => Comercial::propostas($de, $ate)],
            'carteira' => Comercial::carteira(),
            'vendedores' => ['linhas' => Comercial::porVendedor($de, $ate)],
            'aging' => ['a' => Gestao::aging($f['tipo'])],
            'nfe' => ['n' => Gestao::nfe($de, $ate)],
            'producao' => ['recursos' => Gestao::horasPorRecurso($de, $ate), 'ordens' => Auth::can('producao.custos') ? Gestao::custoOrdens($de, $ate) : null],
        };
        if ($req->query('formato') === 'csv') {
            return $this->csv($slug, $d, $f);
        }
        return $this->view('relatorios/' . $slug, $d + ['title' => self::RELATORIOS[$slug][0], 'slug' => $slug, 'f' => $f, 'info' => self::RELATORIOS[$slug]]);
    }

    private function permitido(string $slug): bool
    {
        $extra = self::RELATORIOS[$slug][3];
        if ($slug === 'producao' && !Gestao::temProducao()) {
            return false;
        }
        return $extra === null || Auth::can($extra);
    }

    /** @return array{0:string,1:string} */
    private function periodo(Request $req): array
    {
        $ok = static fn (string $v): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
        $de = $ok($req->query('de')) ?? date('Y-m-01', (int) strtotime('-2 months'));
        $ate = $ok($req->query('ate')) ?? date('Y-m-d');
        if ($de > $ate) {
            [$de, $ate] = [$ate, $de];
        }
        return [$de, $ate];
    }

    /** @param array<string,mixed> $d @param array<string,string> $f */
    private function csv(string $slug, array $d, array $f): Response
    {
        $m = static fn (int $c): string => money($c, false);
        $p = static fn (int $e4): string => Dec::format($e4, 4, 2, 2);
        $nome = $slug . '-' . $f['de'] . '-a-' . $f['ate'] . '.csv';
        [$cab, $linhas] = match ($slug) {
            'faturamento' => [['Período', 'Pedidos', 'Faturado (R$)'], array_map(static fn (array $r): array => [$r['rotulo'], $r['qtd'], $m($r['total'])], $d['periodos'])],
            'clientes' => [['Cliente', 'Pedidos', 'Faturado (R$)', 'Ticket médio (R$)', 'Participação %', 'Último faturamento', 'Dias sem comprar'],
                array_map(static fn (array $r): array => [$r['nome'], $r['qtd'], $m($r['total']), $m($r['ticket']), $p($r['participacao']), d($r['ultima']), $r['dias']], $d['linhas'])],
            'abc' => [['Classe', 'Código', 'Produto/serviço', 'Quantidade', 'Faturado (R$)', 'Participação %', 'Acumulado %'],
                array_map(static fn (array $r): array => [$r['classe'], $r['codigo'], $r['nome'], Dec::format($r['quantidade'], 3, 0, 3), $m($r['total']), $p($r['participacao']), $p($r['acumulado'])], $d['linhas'])],
            'propostas' => [['Motivo da perda', 'Propostas', 'Valor (R$)'], array_map(static fn (array $r): array => [$r['motivo'], $r['qtd'], $m($r['valor'])], $d['p']['motivos'])],
            'carteira' => [['Pedido', 'Cliente', 'Vendedor', 'Aprovado em', 'Entrega prevista', 'Dias para a entrega', 'Valor (R$)'],
                array_map(static fn (array $r): array => [$r['numero'], $r['cliente'], $r['vendedor'], d($r['aprovado_em']), d($r['previsao_entrega']), $r['dias'] ?? '', $m($r['total'])], $d['pedidos'])],
            'vendedores' => [['Vendedor', 'Pedidos', 'Faturado (R$)', 'Ticket médio (R$)', 'Comissão (R$)', 'Participação %'],
                array_map(static fn (array $r): array => [$r['nome'], $r['qtd'], $m($r['total']), $m($r['ticket']), $m($r['comissao']), $p($r['participacao'])], $d['linhas'])],
            'aging' => [array_merge([$f['tipo'] === 'PAGAR' ? 'Fornecedor' : 'Cliente', 'Títulos'], array_values(Gestao::FAIXAS), ['Total (R$)']),
                array_map(static fn (array $r): array => array_merge([$r['nome'], $r['qtd']], array_map($m, array_values($r['faixas'])), [$m($r['total'])]), $d['a']['parceiros'])],
            'nfe' => [['CFOP', 'Notas', 'Valor dos itens (R$)', 'Participação %'], array_map(static fn (array $r): array => [$r['cfop'], $r['qtd'], $m($r['total']), $p($r['participacao'])], $d['n']['cfops'])],
            'producao' => [['Máquina/recurso', 'Código', 'Horas', 'Custo (R$)', 'OPs'],
                array_map(static fn (array $r): array => [$r['nome'], $r['codigo'], Dec::format(Dec::mulDiv($r['minutos'], 100, 60), 2, 2, 2), $m($r['custo']), $r['ordens']], $d['recursos'])],
        };
        return Csv::response($nome, $cab, $linhas);
    }
}
