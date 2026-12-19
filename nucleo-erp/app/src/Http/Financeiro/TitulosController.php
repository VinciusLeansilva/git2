<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Core\ValidationException;
use Erp\Domain\Rateio;
use Erp\Domain\Titulos;
use Erp\Http\Lista;
use Erp\Platform\Historico;
use Erp\Platform\Periodo;
use Erp\Support\Dec;
use Erp\Support\Status;

/** Contas a receber e a pagar: listas, novo título (parcelado e rateado), ficha, edição, cancelamento e estorno. */
final class TitulosController extends Controller
{
    public function index(Request $req): Response
    {
        $tipo = Tela::tipo($req);
        $f = Carteira::filtros($req, $tipo);
        [$fromWhere, $params] = Carteira::consulta($tipo, $f);
        $padrao = $f['situacao'] === 'liquidados' ? '-pagamento' : ($f['situacao'] === 'todos' ? '-vencimento' : 'vencimento');
        $lista = Lista::paginar($req, $fromWhere, $params, Carteira::SELECT, Carteira::ORDENS, $padrao, 50);
        return $this->view('financeiro/titulos/index', [
            'title' => Tela::titulo($tipo),
            'tipo' => $tipo,
            'rota' => Tela::rota($tipo),
            'f' => $f,
            'lista' => $lista,
            'contagens' => Carteira::contagens($tipo, $f),
            'totais' => Carteira::totais($tipo, $f),
            'resumo' => Carteira::resumo($tipo),
            'origens' => Carteira::origens($lista['rows']),
            'opcoes' => Tela::opcoes($tipo),
        ]);
    }

    public function exportar(Request $req): Response
    {
        $tipo = Tela::tipo($req);
        $f = Carteira::filtros($req, $tipo);
        [$fromWhere, $params] = Carteira::consulta($tipo, $f);
        $rows = DB::all('SELECT ' . Carteira::SELECT . ' ' . $fromWhere . ' ORDER BY l.data_vencimento, l.id LIMIT 20000', $params);
        $origens = Carteira::origens($rows);
        return Csv::response(Tela::rota($tipo) . '-' . date('Y-m-d') . '.csv',
            ['Título', 'Vencimento', 'Competência', $tipo === 'RECEBER' ? 'Cliente' : 'Fornecedor', 'Descrição', 'Documento', 'Parcela', 'Conta do plano',
                'Forma', 'Origem', 'Valor', 'Liquidado', 'Saldo', 'Pagamento', 'Situação'],
            (static function () use ($rows, $origens): \Generator {
                foreach ($rows as $r) {
                    $aberto = in_array($r['status'], ['ABERTO', 'PARCIAL'], true) && !(int) $r['estornado'];
                    yield [$r['id'], d($r['data_vencimento']), d($r['data_competencia']), $r['parceiro'], $r['descricao'], $r['documento'],
                        (int) $r['parcelas'] > 1 ? $r['parcela'] . '/' . $r['parcelas'] : '', trim($r['pc_codigo'] . ' ' . $r['pc_nome']),
                        $r['forma'], $origens[(int) $r['id']]['rotulo'] ?? 'Manual', money($r['valor_total'], false), money($r['valor_liquidado'], false),
                        money($aberto ? $r['saldo'] : 0, false), d($r['data_pagamento']), Status::TITULO[Status::titulo($r)][0] ?? $r['status']];
                }
            })());
    }

    public function novo(Request $req): Response
    {
        $tipo = Tela::tipo($req);
        $parceiroId = max(0, (int) $req->query('parceiro_id'));
        $valores = ['parceiro_id' => $parceiroId ?: null, 'parceiro_nome' => $parceiroId ? Tela::parceiroNome($parceiroId) : '',
            'data_competencia' => date('Y-m-d'), 'data_emissao' => date('Y-m-d'), 'data_vencimento' => date('Y-m-d', (int) strtotime('+30 days'))];
        return $this->form($tipo, $valores, null);
    }

    public function criar(Request $req): Response
    {
        $tipo = Tela::tipo($req);
        $anexo = Tela::upload($req, 'anexo');
        $this->conferir($tipo, $req->post, $anexo);
        $ids = TituloForm::lancar($tipo, $req->post);
        if ($anexo !== null) {
            Titulos::anexar($ids[0], $anexo);
        }
        $n = count($ids);
        $msg = $n > 1 ? sprintf('%d parcelas lançadas.', $n) : 'Título lançado.';
        if (Titulos::$alertas) {
            $this->flash('warning', $msg . ' Atenção ao orçamento: ' . Tela::resumoAlertas(Titulos::$alertas));
        } else {
            $this->flash('success', $msg);
        }
        return $this->redirect('/financeiro/' . Tela::rota($tipo) . '/' . $ids[0]);
    }

    public function solicitarAprovacao(Request $req): Response
    {
        $tipo = Tela::tipo($req);
        TituloForm::solicitarAprovacao($tipo, $req->post, $req->str('justificativa'));
        $this->flash('success', 'Solicitação enviada ao controller. O título será lançado quando a despesa for aprovada.');
        return $this->redirect('/financeiro/' . Tela::rota($tipo));
    }

    public function ver(Request $req): Response
    {
        $t = Tela::carregar($req);
        $id = (int) $t['id'];
        $parcelas = Titulos::parcelasDoGrupo($t);
        return $this->view('financeiro/titulos/show', [
            'title' => ($t['tipo'] === 'RECEBER' ? 'A receber' : 'A pagar') . ' #' . $id,
            't' => $t,
            'tipo' => (string) $t['tipo'],
            'rota' => Tela::rota((string) $t['tipo']),
            'rateio' => Rateio::doLancamento($id),
            'baixas' => Carteira::baixas($id),
            'parcelas' => $parcelas,
            'anexos' => Titulos::anexosDe(array_map('intval', array_column($parcelas, 'id')) ?: [$id]),
            'origem' => Carteira::origens([$t])[$id] ?? null,
            'historico' => Historico::de('lancamentos', $id),
            'periodoAberto' => Periodo::aberto((string) $t['data_competencia'], (int) $t['empresa_id']),
            'opcoes' => Tela::opcoes((string) $t['tipo']),
        ]);
    }

    public function editar(Request $req): Response
    {
        $t = Tela::carregar($req);
        if (!Tela::editavel($t)) {
            $this->flash('error', 'Somente títulos em aberto e sem baixas podem ser editados. Use o estorno para corrigir.');
            return $this->redirect('/financeiro/' . Tela::rota((string) $t['tipo']) . '/' . (int) $t['id']);
        }
        $valores = $t;
        $valores['parceiro_nome'] = (string) ($t['parceiro'] ?? '');
        $valores['valor_total'] = money_input($t['valor_total']);
        $valores['rateio'] = array_map(static fn (array $r): array => ['centro_custo_id' => $r['centro_custo_id'], 'percentual' => Dec::format(Dec::e4((string) $r['percentual']), 4, 0, 4), 'valor' => money_input($r['valor'])], Rateio::doLancamento((int) $t['id']));
        return $this->form((string) $t['tipo'], $valores, $t);
    }

    public function atualizar(Request $req): Response
    {
        $t = Tela::carregar($req);
        $versao = $req->str('versao') !== '' ? $req->int('versao') : null;
        TituloForm::editar((int) $t['id'], $req->post, $versao);
        $this->flash('success', 'Título atualizado.');
        return $this->redirect('/financeiro/' . Tela::rota((string) $t['tipo']) . '/' . (int) $t['id']);
    }

    public function cancelar(Request $req): Response
    {
        $t = Tela::carregar($req);
        Titulos::cancelar((int) $t['id'], $req->str('motivo'));
        $this->flash('success', 'Título cancelado. O motivo ficou registrado no histórico.');
        return $this->redirect('/financeiro/' . Tela::rota((string) $t['tipo']) . '/' . (int) $t['id']);
    }

    public function estornar(Request $req): Response
    {
        $t = Tela::carregar($req);
        Titulos::estornar((int) $t['id'], $req->str('motivo'));
        $this->flash('success', 'Título estornado: o lançamento de correção foi registrado em período aberto.');
        return $this->redirect('/financeiro/' . Tela::rota((string) $t['tipo']) . '/' . (int) $t['id']);
    }

    /**
     * @param array<string,mixed> $valores
     * @param array<string,mixed>|null $t título em edição
     */
    private function form(string $tipo, array $valores, ?array $t): Response
    {
        $excedido = Session::getFlash('orcamento_excedido');
        return $this->view('financeiro/titulos/form', [
            'title' => $t ? 'Editar título #' . (int) $t['id'] : ($tipo === 'RECEBER' ? 'Nova conta a receber' : 'Nova conta a pagar'),
            'tipo' => $tipo,
            'rota' => Tela::rota($tipo),
            'v' => $valores,
            't' => $t,
            'manual' => $t === null || $t['origem'] === 'MANUAL',
            'opcoes' => Tela::opcoes($tipo),
            'excedido' => is_array($excedido) ? $excedido : null,
            'intervalos' => Titulos::INTERVALOS,
            'maxParcelas' => Titulos::MAX_PARCELAS,
        ]);
    }

    /**
     * Valida formulário e anexo juntos (todos os erros de uma vez) antes de gravar qualquer coisa.
     * @param array<string,mixed> $post
     * @param array<string,mixed>|null $anexo
     */
    private function conferir(string $tipo, array $post, ?array $anexo): void
    {
        $erros = [];
        try {
            TituloForm::validar($tipo, $post);
        } catch (ValidationException $e) {
            $erros = $e->errors;
        }
        if ($anexo !== null) {
            try {
                Titulos::conferirAnexo($anexo);
            } catch (ValidationException $e) {
                $erros += $e->errors;
            }
        }
        if ($erros) {
            throw new ValidationException($erros, count($erros) === 1 ? (string) reset($erros) : 'Verifique os campos destacados.');
        }
    }
}
