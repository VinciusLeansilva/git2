<?php

declare(strict_types=1);

namespace Erp\Http\Estoque;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Estoque;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Posição de estoque por produto/depósito (saldo, giro, cobertura) e kardex do produto. */
final class EstoqueController extends Controller
{
    public const FILTROS = ['abaixo_minimo' => 'Abaixo do mínimo', 'sem_giro' => 'Sem giro há 90 dias', 'zerado' => 'Sem saldo', 'negativo' => 'Saldo negativo'];

    public function index(Request $req): Response
    {
        [$from, $params, $f] = $this->consulta($req);
        $ordens = [
            'codigo' => 'p.codigo', 'nome' => 'p.nome', 'saldo' => 'COALESCE(s.quantidade, 0)', 'disponivel' => 'COALESCE(s.quantidade - s.reservado, 0)',
            'cobertura' => 'CASE WHEN COALESCE(g.consumo, 0) > 0 THEN COALESCE(s.quantidade - s.reservado, 0) / g.consumo ELSE 999999 END',
            'consumo' => 'COALESCE(g.consumo, 0)',
        ];
        if (Auth::can('produtos.ver_custos')) {
            $ordens['valor'] = 'COALESCE(s.valor, 0)';
        }
        $lista = Lista::paginar($req, $from, $params, self::SELECT, $ordens, 'codigo', 50);
        $tot = DB::one('SELECT COUNT(*) AS itens, SUM(COALESCE(s.quantidade, 0) > 0) AS com_saldo, SUM(COALESCE(s.valor, 0)) AS valor,
            SUM(p.estoque_minimo > 0 AND COALESCE(s.quantidade - s.reservado, 0) <= p.estoque_minimo) AS abaixo,
            SUM(COALESCE(s.quantidade, 0) > 0 AND (s.ultima_saida IS NULL OR s.ultima_saida < ?)) AS sem_giro ' . $from,
            array_merge([self::limiteGiro()], $params)) ?? [];
        return $this->view('estoque/index', [
            'title' => 'Estoque', 'lista' => $lista, 'f' => $f, 'tot' => $tot, 'verCustos' => Auth::can('produtos.ver_custos'),
            'depositos' => self::depositos(), 'categorias' => array_column(DB::all('SELECT id, nome FROM categorias_produto WHERE ativo = 1 ORDER BY nome'), 'nome', 'id'),
            'podeComprar' => Auth::can('compras.criar'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$from, $params] = $this->consulta($req);
        $rows = DB::all('SELECT ' . self::SELECT . ' ' . $from . ' ORDER BY p.codigo LIMIT 50000', $params);
        $ver = Auth::can('produtos.ver_custos');
        $cab = ['Código', 'Produto', 'Categoria', 'Unidade', 'Saldo', 'Reservado', 'Disponível', 'Mínimo', 'Máximo', 'Consumo 90 dias', 'Cobertura (dias)', 'Última entrada', 'Última saída'];
        if ($ver) {
            array_push($cab, 'Custo médio', 'Valor em estoque');
        }
        return Csv::response('estoque-' . date('Y-m-d') . '.csv', $cab, (static function () use ($rows, $ver): \Generator {
            foreach ($rows as $r) {
                $l = [$r['codigo'], $r['nome'], $r['categoria'], $r['unidade'], qty($r['saldo']), qty($r['reservado']), qty($r['disponivel']),
                    qty($r['estoque_minimo']), $r['estoque_maximo'] !== null ? qty($r['estoque_maximo']) : '', qty($r['consumo']),
                    ($c = self::cobertura($r)) === null ? '' : (string) $c, dt($r['ultima_entrada']), dt($r['ultima_saida'])];
                if ($ver) {
                    array_push($l, Dec::format(self::custoMedio($r), 4, 2, 4), money($r['valor'], false));
                }
                yield $l;
            }
        })());
    }

    public function kardex(Request $req): Response
    {
        $p = $this->produto($req);
        [$where, $params, $f] = $this->filtrosKardex($req, (int) $p['id']);
        $lista = Lista::paginar($req, 'FROM estoque_movimentos m JOIN depositos d ON d.id = m.deposito_id LEFT JOIN usuarios u ON u.id = m.criado_por
            LEFT JOIN estoque_movimentos e ON e.estorno_de_id = m.id WHERE ' . $where, $params,
            'm.*, d.nome AS deposito_nome, u.nome AS usuario_nome, e.id AS estornado_por_id', ['data' => 'm.data, m.id'], '-data', 50);
        $deps = array_keys(self::depositos());
        [$sqlC, $parC] = Estoque::sqlConsumo($deps ?: [0]);
        $consumo = (int) Dec::milli((string) (DB::val('SELECT consumo FROM (' . $sqlC . ') c WHERE c.produto_id = ?', array_merge($parC, [(int) $p['id']])) ?? '0'));
        $saldos = DB::all('SELECT s.*, d.nome AS deposito_nome FROM estoque_saldos s JOIN depositos d ON d.id = s.deposito_id
            WHERE s.produto_id = ? AND d.empresa_id = ? ORDER BY d.padrao DESC, d.nome', [(int) $p['id'], Empresa::id()]);
        $tot = ['quantidade' => 0, 'reservado' => 0, 'valor' => 0];
        foreach ($saldos as $s) {
            $q = Dec::milli((string) $s['quantidade']);
            $tot['quantidade'] += $q;
            $tot['reservado'] += Dec::milli((string) $s['reservado']);
            $tot['valor'] += Dec::lineTotal($q, Dec::e4((string) $s['custo_medio']), 4);
        }
        $disp = $tot['quantidade'] - $tot['reservado'];
        return $this->view('estoque/kardex', [
            'title' => $p['codigo'] . ' — ' . $p['nome'], 'p' => $p, 'lista' => $lista, 'f' => $f, 'saldos' => $saldos, 'tot' => $tot,
            'disponivel' => $disp, 'consumo' => $consumo, 'cobertura' => $consumo > 0 ? intdiv(max(0, $disp) * Estoque::GIRO_DIAS, $consumo) : null,
            'verCustos' => Auth::can('produtos.ver_custos'), 'depositos' => self::depositos(), 'podeComprar' => Auth::can('compras.criar'),
            'origens' => Estoque::ORIGENS,
        ]);
    }

    public function exportarKardex(Request $req): Response
    {
        $p = $this->produto($req);
        [$where, $params] = $this->filtrosKardex($req, (int) $p['id']);
        $rows = DB::all('SELECT m.*, d.nome AS deposito_nome, u.nome AS usuario_nome FROM estoque_movimentos m JOIN depositos d ON d.id = m.deposito_id
            LEFT JOIN usuarios u ON u.id = m.criado_por WHERE ' . $where . ' ORDER BY m.data, m.id LIMIT 50000', $params);
        $ver = Auth::can('produtos.ver_custos');
        $cab = ['Data', 'Depósito', 'Tipo', 'Origem', 'Documento', 'Quantidade', 'Saldo após'];
        if ($ver) {
            array_push($cab, 'Custo unitário', 'Custo total', 'Custo médio após');
        }
        array_push($cab, 'Observação', 'Usuário');
        return Csv::response('kardex-' . $p['codigo'] . '-' . date('Y-m-d') . '.csv', $cab, (static function () use ($rows, $ver): \Generator {
            foreach ($rows as $m) {
                $l = [dt($m['data']), $m['deposito_nome'], Estoque::TIPOS[$m['tipo']] ?? $m['tipo'], Estoque::origemRotulo((string) $m['origem']) . ($m['origem_id'] ? ' #' . $m['origem_id'] : ''),
                    $m['documento'], qty($m['quantidade']), qty($m['saldo_quantidade'])];
                if ($ver) {
                    array_push($l, Dec::format(Dec::e4((string) $m['custo_unitario']), 4, 2, 4), money($m['custo_total'], false), Dec::format(Dec::e4((string) $m['custo_medio']), 4, 2, 4));
                }
                array_push($l, $m['observacao'], $m['usuario_nome']);
                yield $l;
            }
        })());
    }

    private const SELECT = 'p.id, p.codigo, p.nome, p.unidade, p.estoque_minimo, p.estoque_maximo, p.localizacao, cat.nome AS categoria,
        COALESCE(s.quantidade, 0) AS saldo, COALESCE(s.reservado, 0) AS reservado, COALESCE(s.quantidade - s.reservado, 0) AS disponivel,
        COALESCE(s.valor, 0) AS valor, s.ultima_entrada, s.ultima_saida, COALESCE(g.consumo, 0) AS consumo';

    /** @return array{0:string,1:list<mixed>,2:array<string,mixed>} */
    private function consulta(Request $req): array
    {
        $deps = self::depositos();
        $dep = $req->int('deposito_id');
        $alvo = $dep > 0 && isset($deps[$dep]) ? [$dep] : (array_keys($deps) ?: [0]);
        $f = [
            'q' => trim($req->str('q')), 'deposito_id' => $dep > 0 && isset($deps[$dep]) ? $dep : 0, 'categoria_id' => $req->int('categoria_id'),
            'filtro' => isset(self::FILTROS[$req->str('filtro')]) ? $req->str('filtro') : '',
        ];
        [$sqlC, $parC] = Estoque::sqlConsumo($alvo);
        $in = DB::in($alvo);
        $from = 'FROM produtos p LEFT JOIN categorias_produto cat ON cat.id = p.categoria_id
            LEFT JOIN (SELECT s.produto_id, SUM(s.quantidade) AS quantidade, SUM(s.reservado) AS reservado, ROUND(SUM(s.quantidade * s.custo_medio), 2) AS valor,
                MAX(s.ultima_entrada_em) AS ultima_entrada, MAX(s.ultima_saida_em) AS ultima_saida
                FROM estoque_saldos s WHERE s.deposito_id IN (' . $in . ') GROUP BY s.produto_id) s ON s.produto_id = p.id
            LEFT JOIN (' . $sqlC . ') g ON g.produto_id = p.id
            WHERE p.ativo = 1 AND p.tipo = \'PRODUTO\' AND p.controla_estoque = 1';
        $params = array_merge($alvo, $parC);
        if ($f['q'] !== '') {
            $from .= ' AND (p.codigo LIKE ? OR p.nome LIKE ? OR p.gtin = ? OR p.localizacao LIKE ?)';
            array_push($params, Lista::like($f['q']), Lista::like($f['q']), $f['q'], Lista::like($f['q']));
        }
        if ($f['categoria_id'] > 0) {
            $from .= ' AND p.categoria_id = ?';
            $params[] = $f['categoria_id'];
        }
        // Mesmas definições do Painel: mínimo pelo disponível somado; sem giro = saldo e nenhuma saída nos últimos 90 dias.
        $from .= match ($f['filtro']) {
            'abaixo_minimo' => ' AND p.estoque_minimo > 0 AND COALESCE(s.quantidade - s.reservado, 0) <= p.estoque_minimo',
            'sem_giro' => ' AND COALESCE(s.quantidade, 0) > 0 AND (s.ultima_saida IS NULL OR s.ultima_saida < ' . DB::pdo()->quote(self::limiteGiro()) . ')',
            'zerado' => ' AND COALESCE(s.quantidade, 0) = 0',
            'negativo' => ' AND COALESCE(s.quantidade, 0) < 0',
            default => '',
        };
        return [$from, $params, $f];
    }

    /** @return array{0:string,1:list<mixed>,2:array<string,mixed>} */
    private function filtrosKardex(Request $req, int $produtoId): array
    {
        $deps = self::depositos();
        $f = ['deposito_id' => $req->int('deposito_id'), 'origem' => strtoupper($req->str('origem')), 'de' => $req->str('de'), 'ate' => $req->str('ate')];
        $where = 'm.produto_id = ? AND m.empresa_id = ?';
        $params = [$produtoId, Empresa::id()];
        if ($f['deposito_id'] > 0 && isset($deps[$f['deposito_id']])) {
            $where .= ' AND m.deposito_id = ?';
            $params[] = $f['deposito_id'];
        } else {
            $f['deposito_id'] = 0;
        }
        if ($f['origem'] !== '' && isset(Estoque::ORIGENS[$f['origem']])) {
            $where .= ' AND m.origem = ?';
            $params[] = $f['origem'];
        } else {
            $f['origem'] = '';
        }
        foreach (['de' => '>=', 'ate' => '<'] as $k => $op) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f[$k])) {
                $where .= " AND m.data $op ?";
                $params[] = $k === 'ate' ? date('Y-m-d', (int) strtotime($f[$k] . ' +1 day')) : $f[$k];
            } else {
                $f[$k] = '';
            }
        }
        return [$where, $params, $f];
    }

    /** @return array<string,mixed> */
    private function produto(Request $req): array
    {
        $p = DB::one('SELECT p.*, cat.nome AS categoria FROM produtos p LEFT JOIN categorias_produto cat ON cat.id = p.categoria_id WHERE p.id = ?', [(int) $req->param('id')]);
        if (!$p) {
            throw new HttpException(404, 'Produto não encontrado.');
        }
        return $p;
    }

    /** @return array<int,string> depósitos ativos da empresa atual */
    private static function depositos(): array
    {
        return array_column(DB::all('SELECT id, nome FROM depositos WHERE empresa_id = ? AND ativo = 1 ORDER BY padrao DESC, nome', [Empresa::id()]), 'nome', 'id');
    }

    private static function limiteGiro(): string
    {
        return date('Y-m-d H:i:s', (int) strtotime('-' . Estoque::GIRO_DIAS . ' days'));
    }

    /** Dias de cobertura do disponível pelo consumo dos últimos 90 dias (null = sem consumo). @param array<string,mixed> $r */
    public static function cobertura(array $r): ?int
    {
        $consumo = Dec::milli((string) $r['consumo']);
        return $consumo > 0 ? intdiv(max(0, Dec::milli((string) $r['disponivel'])) * Estoque::GIRO_DIAS, $consumo) : null;
    }

    /** @param array<string,mixed> $r */
    public static function custoMedio(array $r): int
    {
        $q = Dec::milli((string) $r['saldo']);
        return $q > 0 ? Dec::mulDiv(Dec::cents((string) $r['valor']), 100_000, $q) : 0;
    }
}
