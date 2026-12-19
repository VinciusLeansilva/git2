<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Baixas (recebimentos/pagamentos): individual, parcial, em lote, estorno e taxa sugerida do cartão. */
final class BaixasController extends Controller
{
    public function baixar(Request $req): Response
    {
        $t = Tela::carregar($req);
        $id = (int) $t['id'];
        $liqId = BaixaForm::registrar($id, $req->post);
        $valor = Dec::cents((string) DB::val('SELECT valor FROM lancamentos_liquidacoes WHERE id = ?', [$liqId]));
        $depois = DB::one('SELECT valor_total, valor_liquidado FROM lancamentos WHERE id = ?', [$id]) ?? [];
        $saldo = Dec::cents((string) $depois['valor_total']) - Dec::cents((string) $depois['valor_liquidado']);
        $verbo = $t['tipo'] === 'RECEBER' ? 'Recebimento' : 'Pagamento';
        $this->flash('success', $saldo > 0
            ? sprintf('%s parcial de %s registrado. Ainda em aberto: %s.', $verbo, money($valor), money($saldo))
            : sprintf('%s de %s registrado. Título liquidado.', $verbo, money($valor)));
        return $this->back($req, '/financeiro/' . Tela::rota((string) $t['tipo']) . '/' . $id);
    }

    public function lote(Request $req): Response
    {
        $tipo = Tela::tipo($req);
        $r = BaixaForm::lote($tipo, $req->arr('ids'), $req->post);
        $this->flash('success', sprintf('%s em lote: %s, total de %s.', $tipo === 'RECEBER' ? 'Recebimento' : 'Pagamento',
            plural($r['quantidade'], 'título baixado', 'títulos baixados'), money($r['total'])));
        return $this->back($req, '/financeiro/' . Tela::rota($tipo));
    }

    public function estornar(Request $req): Response
    {
        $q = DB::one('SELECT q.id, q.lancamento_id, l.tipo, l.empresa_id, l.id AS lid FROM lancamentos_liquidacoes q JOIN lancamentos l ON l.id = q.lancamento_id WHERE q.id = ?',
            [(int) $req->param('id')]);
        if (!$q || (int) $q['empresa_id'] !== Empresa::id() || !in_array($q['tipo'], ['RECEBER', 'PAGAR'], true)) {
            throw new HttpException(404, 'Baixa não encontrada nesta empresa.');
        }
        if (!Titulos::visivel(['id' => (int) $q['lid'], 'empresa_id' => (int) $q['empresa_id']])) {
            throw new HttpException(403, 'Este título é de um centro de custo que você não acompanha.');
        }
        Titulos::estornarBaixa((int) $q['id'], $req->str('motivo'));
        $this->flash('success', 'Baixa estornada: o valor voltou para o saldo do título e da conta.');
        return $this->redirect('/financeiro/' . Tela::rota((string) $q['tipo']) . '/' . (int) $q['lancamento_id']);
    }

    /** GET /api/financeiro/taxa?forma_id=&valor= → taxa sugerida da forma (cartão) para o valor, em centavos. */
    public function taxa(Request $req): Response
    {
        $valor = Dec::parse($req->query('valor'), 2);
        if ($valor === null || $valor < 0) {
            return $this->json(['ok' => false, 'error' => 'Valor inválido.', 'errors' => ['valor' => 'Valor inválido.']], 422);
        }
        $forma = (int) $req->query('forma_id');
        $taxa = Titulos::taxaSugerida($forma > 0 ? $forma : null, $valor);
        return $this->json(['ok' => true, 'taxa' => $taxa, 'taxa_formatada' => money_input($taxa)]);
    }
}
