<?php

declare(strict_types=1);

namespace Erp\Http\Fiscal;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Fiscal\Configuracao;
use Erp\Domain\Fiscal\Remessa;
use Erp\Domain\Producao\Ordens;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Remessas e retornos (tratamento térmico, conserto) com saldo a retornar. */
final class RemessasController extends Controller
{
    public function index(Request $req): Response
    {
        $f = $req->query('f', 'abertas');
        $where = "n.empresa_id = ? AND n.operacao <> 'VENDA'";
        if ($f === 'abertas') {
            $where .= " AND n.operacao LIKE 'REMESSA%' AND n.status = 'AUTORIZADA' AND EXISTS (SELECT 1 FROM nfes_itens i WHERE i.nfe_id = n.id
                AND i.quantidade > (SELECT COALESCE(SUM(r.quantidade), 0) FROM nfes_retornos r WHERE r.nfe_item_id = i.id))";
        }
        $rows = DB::all("SELECT n.*, p.nome AS destinatario, o.numero AS ordem_numero, b.codigo AS bem_codigo, b.nome AS bem_nome,
                (SELECT COALESCE(SUM(i.quantidade), 0) FROM nfes_itens i WHERE i.nfe_id = n.id) AS enviado,
                (SELECT COALESCE(SUM(r.quantidade), 0) FROM nfes_retornos r WHERE r.nfe_id = n.id) AS retornado
            FROM nfes n LEFT JOIN parceiros p ON p.id = n.destinatario_id LEFT JOIN producao_ordens o ON o.id = n.ordem_id LEFT JOIN bens b ON b.id = n.bem_id
            WHERE $where ORDER BY (n.retorno_previsto IS NULL), n.retorno_previsto, n.id DESC LIMIT 200", [Empresa::id()]);
        return $this->view('fiscal/remessas/index', ['title' => 'Remessas e retornos', 'rows' => $rows, 'f' => $f, 'podeEmitir' => Auth::can('fiscal.emitir')]);
    }

    public function nova(Request $req): Response
    {
        $tipo = $req->query('tipo');
        $tipo = isset(Remessa::TIPOS[$tipo]) ? $tipo : ($req->int('bem_id') > 0 ? 'REMESSA_CONSERTO' : 'REMESSA_INDUSTRIALIZACAO');
        $item = null;
        $ordem = $req->int('ordem_id') > 0 ? Ordens::leitura($req->int('ordem_id')) : null;
        if ($ordem && $ordem['produto_id']) {
            $p = DB::one('SELECT codigo, nome, ncm, unidade, custo_referencia FROM produtos WHERE id = ?', [$ordem['produto_id']]);
            $item = $p ? ['produto_id' => $ordem['produto_id'], 'codigo' => $p['codigo'], 'descricao' => $p['nome'], 'ncm' => $p['ncm'], 'unidade' => $p['unidade'],
                'quantidade' => $ordem['quantidade'], 'valor_unitario' => $p['custo_referencia'] !== null ? money_input((string) $p['custo_referencia']) : ''] : null;
        } elseif ($ordem) {
            $item = ['descricao' => $ordem['descricao'], 'quantidade' => $ordem['quantidade'], 'unidade' => 'PC', 'ncm' => '', 'codigo' => 'OP-' . $ordem['numero']];
        }
        $bem = null;
        if ($req->int('bem_id') > 0) {
            $bem = DB::one('SELECT id, codigo, nome, valor_aquisicao FROM bens WHERE id = ?', [$req->int('bem_id')]);
            if ($bem) {
                $item = ['codigo' => $bem['codigo'], 'descricao' => $bem['nome'], 'quantidade' => '1', 'unidade' => 'UN', 'ncm' => '',
                    'valor_unitario' => $bem['valor_aquisicao'] !== null ? money_input((string) $bem['valor_aquisicao']) : ''];
            }
        }
        return $this->view('fiscal/remessas/nova', [
            'title' => 'Nova remessa ou retorno', 'tipo' => $tipo, 'ordem' => $ordem, 'bem' => $bem, 'item' => $item,
            'ordens' => DB::all("SELECT id, numero, descricao FROM producao_ordens WHERE empresa_id = ? AND status NOT IN ('CONCLUIDA','CANCELADA') ORDER BY numero DESC LIMIT 200", [Empresa::id()]),
            'bens' => DB::all("SELECT id, codigo, nome FROM bens WHERE empresa_id IN (?, ?) AND status <> 'BAIXADO' ORDER BY codigo LIMIT 300", [Empresa::id(), Empresa::raiz()]),
            'transportadoras' => array_column(DB::all('SELECT id, nome FROM parceiros WHERE transportadora = 1 AND ativo = 1 ORDER BY nome LIMIT 200'), 'nome', 'id'),
            'ambiente' => Configuracao::ambiente(),
        ]);
    }

    public function emitir(Request $req): Response
    {
        $r = Remessa::emitir($req->post);
        $this->flash($r['status'] === 'REJEITADA' ? 'error' : 'success', match ($r['status']) {
            'AUTORIZADA' => 'Nota de remessa/retorno autorizada. Imprima o DANFE para acompanhar o material.',
            'RASCUNHO' => 'XML gerado e validado; a nota fica pronta para transmitir quando o certificado for instalado.',
            'REJEITADA' => 'A SEFAZ rejeitou a nota (' . $r['cstat'] . '). Veja abaixo o que corrigir.',
            default => 'Nota assinada; a SEFAZ não respondeu. Transmita de novo em instantes.',
        });
        return $this->redirect('/fiscal/nfe/' . $r['nfe_id']);
    }

    public function retorno(Request $req): Response
    {
        $id = (int) $req->param('id');
        Remessa::registrarRetorno($id, $req->post);
        $saldo = array_sum(array_column(Remessa::saldo($id), 'saldo'));
        $this->flash('success', $saldo > 0 ? 'Retorno registrado. Ainda falta voltar ' . Dec::format($saldo, 3, 0) . ' (somando os itens).' : 'Retorno registrado: todo o material voltou.');
        return $this->redirect('/fiscal/nfe/' . $id . '#retornos');
    }
}
