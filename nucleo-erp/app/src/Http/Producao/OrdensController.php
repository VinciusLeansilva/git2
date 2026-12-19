<?php

declare(strict_types=1);

namespace Erp\Http\Producao;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Producao\Apontamentos;
use Erp\Domain\Producao\Custos;
use Erp\Domain\Producao\Ordens;
use Erp\Domain\Producao\Recursos;
use Erp\Domain\Producao\Requisicoes;
use Erp\Domain\Producao\Roteiros;
use Erp\Domain\Producao\Terceiros;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Support\Dec;
use chillerlan\QRCode\QRCode;

/** Ordens de produção: lista, abertura, ficha, ações do ciclo de vida, requisições e custos de terceiros. */
final class OrdensController extends Controller
{
    private const PROGRESSO_SQL = "COALESCE((SELECT ROUND(100 * SUM(CASE WHEN e.status = 'CONCLUIDA' THEN e.minutos_previstos ELSE 0 END) / NULLIF(SUM(e.minutos_previstos), 0))
        FROM producao_ordens_etapas e WHERE e.ordem_id = o.id),
        (SELECT ROUND(100 * SUM(e.status = 'CONCLUIDA') / NULLIF(COUNT(*), 0)) FROM producao_ordens_etapas e WHERE e.ordem_id = o.id), 0)";

    public function index(Request $req): Response
    {
        $where = ['o.empresa_id = ?'];
        $params = [Empresa::id()];
        $status = $req->query('status', 'ativas');
        if ($status === 'ativas') {
            $where[] = 'o.status IN (' . DB::in(Ordens::ATIVAS) . ')';
            array_push($params, ...Ordens::ATIVAS);
        } elseif (isset(Ordens::STATUS[$status])) {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }
        $prazo = $req->query('prazo');
        if ($prazo === 'atrasadas') {
            $where[] = 'o.prazo_entrega < CURDATE() AND o.status IN (' . DB::in(Ordens::ATIVAS) . ')';
            array_push($params, ...Ordens::ATIVAS);
        } elseif ($prazo === 'semana') {
            $where[] = 'o.prazo_entrega BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)';
        } elseif ($prazo === 'mes') {
            $where[] = 'o.prazo_entrega BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)';
        } elseif ($prazo === 'sem_prazo') {
            $where[] = 'o.prazo_entrega IS NULL';
        }
        if (($cli = (int) $req->query('cliente_id')) > 0) {
            $where[] = 'o.cliente_id = ?';
            $params[] = $cli;
        }
        if (isset(Ordens::PRIORIDADES[$req->query('prioridade')])) {
            $where[] = 'o.prioridade = ?';
            $params[] = $req->query('prioridade');
        }
        if (($q = trim($req->query('q'))) !== '') {
            $w = '(o.descricao LIKE ? OR p.nome LIKE ?';
            array_push($params, Lista::like($q), Lista::like($q));
            if (ctype_digit($q)) {
                $w .= ' OR o.numero = ? OR v.numero = ?';
                array_push($params, (int) $q, (int) $q);
            }
            $where[] = $w . ')';
        }
        $lista = Lista::paginar(
            $req,
            'FROM producao_ordens o LEFT JOIN parceiros p ON p.id = o.cliente_id LEFT JOIN vendas v ON v.id = o.venda_id WHERE ' . implode(' AND ', $where),
            $params,
            'o.*, p.nome AS cliente_nome, v.numero AS venda_numero, ' . self::PROGRESSO_SQL . " AS progresso,
             (SELECT MAX(e.fim_prog) FROM producao_ordens_etapas e WHERE e.ordem_id = o.id AND e.status <> 'CONCLUIDA') AS termino_prog",
            ['numero' => 'o.numero', 'prazo' => 'o.prazo_entrega', 'cliente' => 'p.nome', 'status' => 'o.status', 'abertura' => 'o.data_abertura', 'prioridade' => 'o.prioridade'],
            'prazo'
        );
        $cli = (int) $req->query('cliente_id');
        return $this->view('producao/ordens/index', [
            'title' => 'Ordens de produção', 'lista' => $lista, 'contadores' => Ordens::contadores(),
            'f' => ['q' => $req->query('q'), 'status' => $status, 'prazo' => $prazo, 'prioridade' => $req->query('prioridade'), 'cliente_id' => $cli,
                'cliente_nome' => $cli > 0 ? (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$cli]) : ''],
            'verValores' => Auth::can('producao.custos'), 'podeEditar' => Auth::can('producao.editar'),
        ]);
    }

    public function nova(Request $req): Response
    {
        $vendaId = (int) $req->query('venda_id');
        $itemId = (int) $req->query('item_id');
        $origem = null;
        if ($vendaId > 0 && $itemId === 0) {
            $itens = $this->itensElegiveis($vendaId);
            if (count($itens) === 1) {
                return $this->redirect('/producao/ordens/nova?venda_id=' . $vendaId . '&item_id=' . $itens[0]['id']);
            }
            return $this->view('producao/ordens/escolher', [
                'title' => 'Abrir OP do pedido', 'itens' => $itens,
                'venda' => DB::one('SELECT v.id, v.numero, v.status, p.nome AS cliente FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id WHERE v.id = ? AND v.empresa_id = ?', [$vendaId, Empresa::id()]) ?? $this->notFound(),
            ]);
        }
        if ($itemId > 0) {
            $origem = DB::tx(fn (): array => Ordens::itemDoPedido($itemId, $vendaId));
            $origem['cliente_nome'] = (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$origem['cliente_id']]);
        }
        return $this->form(['id' => null, 'status' => 'PLANEJADA', 'prioridade' => 'NORMAL', 'versao' => null, 'quantidade' => $origem ? Dec::qty($origem['quantidade']) : '1.000',
            'descricao' => $origem['descricao'] ?? '', 'prazo_entrega' => $origem['prazo'] ?? '', 'cliente_id' => $origem['cliente_id'] ?? null], $origem);
    }

    public function criar(Request $req): Response
    {
        $id = Ordens::salvar(null, $req->post);
        $this->flash('success', 'Ordem de produção aberta. Revise o roteiro e libere quando estiver pronta.');
        return $this->redirect('/producao/ordens/' . $id);
    }

    public function editar(Request $req): Response
    {
        $o = $this->ordem((int) $req->param('id'));
        if (!in_array($o['status'], Ordens::ATIVAS, true)) {
            throw new HttpException(409, 'Ordem encerrada não pode ser editada.');
        }
        $o['cliente_nome'] = (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$o['cliente_id']]);
        return $this->form($o, null);
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Ordens::salvar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Ordem atualizada.');
        return $this->redirect('/producao/ordens/' . $id);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $o = $this->cabecalho($id);
        $verCustos = Auth::can('producao.custos');
        $dados = $this->dadosFicha($id, $o, $verCustos);
        $dados += [
            'title' => 'OP ' . $o['numero'], 'o' => $o, 'verCustos' => $verCustos, 'podeEditar' => Auth::can('producao.editar'), 'podeApontar' => Auth::can('producao.apontar'),
            'historico' => Historico::de('producao_ordens', $id, 80),
            'fornecedores' => $verCustos ? DB::all('SELECT id, nome FROM parceiros WHERE fornecedor = 1 AND ativo = 1 ORDER BY nome LIMIT 500') : [],
        ];
        return $this->view('producao/ordens/show', $dados);
    }

    public function ficha(Request $req): Response
    {
        $id = (int) $req->param('id');
        $o = $this->cabecalho($id);
        $dados = $this->dadosFicha($id, $o, false);
        $url = abs_url('/producao/apontamentos?ordem=' . $id);
        $dados += ['title' => 'Ficha de processo — OP ' . $o['numero'], 'o' => $o, 'qr' => (new QRCode())->render($url), 'urlQr' => $url];
        return $this->view('producao/ordens/ficha', $dados);
    }

    /** Ações do ciclo de vida: liberar, pausar, retomar, tryout, concluir, cancelar. */
    public function acao(Request $req): Response
    {
        $id = (int) $req->param('id');
        $acao = $req->param('acao');
        $this->ordem($id);
        match ($acao) {
            'liberar' => Ordens::liberar($id),
            'pausar' => Ordens::pausar($id, $req->str('motivo')),
            'retomar' => Ordens::retomar($id),
            'tryout' => Ordens::enviarTryOut($id),
            'concluir' => Ordens::concluir($id, $req->str('motivo') ?: null),
            'cancelar' => Ordens::cancelar($id, $req->str('motivo')),
            default => $this->notFound(),
        };
        $msg = ['liberar' => 'Ordem liberada para a produção.', 'pausar' => 'Ordem pausada.', 'retomar' => 'Ordem retomada.', 'tryout' => 'Ordem enviada a try-out.',
            'concluir' => 'Ordem concluída. O custo real foi gravado no item do pedido.', 'cancelar' => 'Ordem cancelada.'][$acao];
        $this->flash('success', $msg);
        return $this->redirect('/producao/ordens/' . $id);
    }

    public function etapa(Request $req): Response
    {
        $etapa = DB::one('SELECT id, ordem_id FROM producao_ordens_etapas WHERE id = ?', [(int) $req->param('id')]) ?? $this->notFound();
        $this->ordem((int) $etapa['ordem_id']);
        if ($req->param('acao') === 'concluir') {
            Ordens::concluirEtapa((int) $etapa['id']);
            $this->flash('success', 'Etapa concluída.');
        } else {
            Ordens::reabrirEtapa((int) $etapa['id']);
            $this->flash('success', 'Etapa reaberta.');
        }
        return $this->back($req, '/producao/ordens/' . $etapa['ordem_id']);
    }

    public function requisitar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->ordem($id);
        Requisicoes::requisitar($id, $req->post);
        $this->flash('success', 'Material requisitado: saída do estoque e provisão de consumo lançadas.');
        return $this->back($req, '/producao/ordens/' . $id);
    }

    public function estornarRequisicao(Request $req): Response
    {
        $r = DB::one('SELECT id, ordem_id FROM producao_requisicoes WHERE id = ?', [(int) $req->param('id')]) ?? $this->notFound();
        Requisicoes::estornar((int) $r['id'], $req->str('motivo'));
        $this->flash('success', 'Requisição estornada: o material voltou ao estoque e a provisão foi revertida.');
        return $this->back($req, '/producao/ordens/' . $r['ordem_id']);
    }

    public function estornarApontamento(Request $req): Response
    {
        $a = DB::one('SELECT id, ordem_id FROM producao_apontamentos WHERE id = ?', [(int) $req->param('id')]) ?? $this->notFound();
        Apontamentos::estornar((int) $a['id'], $req->str('motivo'));
        $this->flash('success', 'Apontamento estornado.');
        return $this->back($req, '/producao/ordens/' . $a['ordem_id']);
    }

    public function terceiro(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->ordem($id);
        Terceiros::lancar($id, $req->post);
        $this->flash('success', 'Custo de terceiro lançado como título a pagar e incluído no realizado da OP.');
        return $this->redirect('/producao/ordens/' . $id);
    }

    public function cancelarTerceiro(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->ordem($id);
        Terceiros::cancelar($id, (int) $req->param('titulo'), $req->str('motivo'));
        $this->flash('success', 'Título de terceiro cancelado.');
        return $this->redirect('/producao/ordens/' . $id);
    }

    /** @param array<string,mixed> $o @param array<string,mixed>|null $origem */
    private function form(array $o, ?array $origem): Response
    {
        $novo = empty($o['id']);
        $roteiros = Roteiros::listar();
        $previa = [];
        foreach ($roteiros as $r) {
            $previa[(int) $r['id']] = Roteiros::etapasParaOrdem((int) $r['id']);
        }
        $etapas = $novo ? [] : array_map(static fn (array $e): array => [
            'id' => (int) $e['id'], 'operacao' => $e['operacao'], 'recurso_id' => $e['recurso_id'], 'horas' => Dec::format(Dec::mulDiv((int) $e['minutos_previstos'], 100, 60), 2, 0),
            'valor_terceiro' => Dec::cents((string) $e['valor_terceiro']) > 0 ? money_input((string) $e['valor_terceiro']) : '', 'inicio_prog' => $e['inicio_prog'], 'fim_prog' => $e['fim_prog'], 'status' => $e['status'],
        ], Ordens::etapas((int) $o['id']));
        $materiais = $novo ? [] : array_map(static fn (array $m): array => ['produto_id' => (int) $m['produto_id'], 'rotulo' => $m['codigo'] . ' · ' . $m['nome'], 'quantidade' => Dec::format(Dec::milli((string) $m['quantidade']), 3, 0, 3), 'unidade' => $m['unidade']],
            DB::all('SELECT m.*, p.codigo, p.nome, p.unidade FROM producao_ordens_materiais m JOIN produtos p ON p.id = m.produto_id WHERE m.ordem_id = ? ORDER BY m.id', [(int) $o['id']]));
        return $this->view('producao/ordens/form', [
            'title' => $novo ? 'Nova ordem de produção' : 'Editar OP ' . $o['numero'], 'o' => $o, 'novo' => $novo, 'origem' => $origem, 'roteiros' => $roteiros, 'previa' => $previa,
            'etapas' => $etapas, 'materiais' => $materiais, 'recursos' => array_values(array_filter(Recursos::listar(true), static fn (array $r): bool => true)),
            'usuarios' => DB::all('SELECT id, nome FROM usuarios WHERE ativo = 1 ORDER BY nome'), 'congelado' => !$novo && $o['status'] !== 'PLANEJADA',
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function itensElegiveis(int $vendaId): array
    {
        $itens = DB::all(
            "SELECT i.id, i.descricao, i.quantidade, i.total, p.codigo FROM vendas_itens i JOIN vendas v ON v.id = i.venda_id JOIN produtos p ON p.id = i.produto_id
             WHERE v.id = ? AND v.empresa_id = ? AND v.status IN ('APROVADO','FATURADO') AND v.tipo <> 'PDV' AND p.controla_estoque = 0 AND p.tipo = 'PRODUTO' ORDER BY i.ordem, i.id",
            [$vendaId, Empresa::id()]
        );
        foreach ($itens as &$i) {
            $i['op'] = DB::one('SELECT id, numero, status FROM producao_ordens WHERE venda_item_id = ? AND status IN (' . DB::in(Ordens::ATIVAS) . ') LIMIT 1', array_merge([(int) $i['id']], Ordens::ATIVAS));
        }
        return $itens;
    }

    /** @return array<string,mixed> */
    private function ordem(int $id): array
    {
        return DB::one('SELECT * FROM producao_ordens WHERE id = ? AND empresa_id = ?', [$id, Empresa::id()]) ?? $this->notFound();
    }

    /** @return array<string,mixed> */
    private function cabecalho(int $id): array
    {
        $o = DB::one(
            'SELECT o.*, p.nome AS cliente_nome, v.numero AS venda_numero, pr.codigo AS produto_codigo, u.nome AS responsavel_nome, rt.nome AS roteiro_nome
             FROM producao_ordens o LEFT JOIN parceiros p ON p.id = o.cliente_id LEFT JOIN vendas v ON v.id = o.venda_id LEFT JOIN produtos pr ON pr.id = o.produto_id
             LEFT JOIN usuarios u ON u.id = o.responsavel_id LEFT JOIN producao_roteiros rt ON rt.id = o.roteiro_id WHERE o.id = ? AND o.empresa_id = ?',
            [$id, Empresa::id()]
        ) ?? $this->notFound();
        $o['progresso'] = Ordens::progresso($id);
        $o['dias_prazo'] = Ordens::diasParaPrazo($o['prazo_entrega']);
        $o['atrasada'] = Ordens::atrasada($o);
        return $o;
    }

    /** @param array<string,mixed> $o @return array<string,mixed> */
    private function dadosFicha(int $id, array $o, bool $verCustos): array
    {
        return [
            'etapas' => Ordens::etapas($id), 'apontamentos' => Apontamentos::da($id), 'requisicoes' => Requisicoes::da($id), 'terceiros' => Terceiros::da($id),
            'emAndamento' => Apontamentos::emAndamento($id), 'resumo' => $verCustos ? Custos::resumo($id) : null,
            'materiais' => DB::all('SELECT m.*, p.codigo, p.nome, p.unidade FROM producao_ordens_materiais m JOIN produtos p ON p.id = m.produto_id WHERE m.ordem_id = ? ORDER BY m.id', [$id]),
        ];
    }
}
