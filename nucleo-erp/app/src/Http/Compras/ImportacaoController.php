<?php

declare(strict_types=1);

namespace Erp\Http\Compras;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Core\ValidationException;
use Erp\Domain\CentrosCusto;
use Erp\Domain\Estoque;
use Erp\Domain\ImportadorNfe;
use Erp\Domain\PlanoContas;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Platform\Repo;

/** Importação do XML da NF-e do fornecedor: envio, fila de conferência, confirmação e descarte. */
final class ImportacaoController extends Controller
{
    public function index(Request $req): Response
    {
        $status = $req->str('status', 'PENDENTE');
        $status = isset(ImportadorNfe::STATUS[$status]) || $status === 'TODAS' ? $status : 'PENDENTE';
        $where = 'n.empresa_id = ?';
        $params = [Empresa::id()];
        if ($status !== 'TODAS') {
            $where .= ' AND n.status = ?';
            $params[] = $status;
        }
        if (($q = trim($req->str('q'))) !== '') {
            $where .= ' AND (n.emitente_nome LIKE ? OR n.emitente_documento LIKE ? OR n.chave = ? OR n.numero = ?)';
            array_push($params, Lista::like($q), preg_replace('/\D/', '', $q) . '%', preg_replace('/\D/', '', $q), (int) $q);
        }
        $lista = Lista::paginar($req, 'FROM nfe_importacoes n LEFT JOIN compras c ON c.id = n.compra_id LEFT JOIN usuarios u ON u.id = n.criado_por WHERE ' . $where, $params,
            'n.*, c.numero AS compra_numero, u.nome AS enviado_por', ['emissao' => 'n.data_emissao', 'enviado' => 'n.criado_em', 'fornecedor' => 'n.emitente_nome', 'valor' => 'n.valor_total'], '-enviado');
        $contagem = [];
        foreach (DB::all('SELECT status, COUNT(*) AS n FROM nfe_importacoes WHERE empresa_id = ? GROUP BY status', [Empresa::id()]) as $r) {
            $contagem[(string) $r['status']] = (int) $r['n'];
        }
        return $this->view('compras/importar/index', [
            'title' => 'Importar XML de NF-e', 'lista' => $lista, 'status' => $status, 'contagem' => $contagem, 'q' => $q,
            'verCustos' => Auth::can('produtos.ver_custos'),
            'semCnpj' => !DB::val('SELECT cnpj FROM empresas_unidades WHERE id = ?', [Empresa::id()]) && !DB::val('SELECT cnpj FROM empresas_unidades WHERE id = ?', [Empresa::raiz()]),
        ]);
    }

    /** Recebe 1+ arquivos (campo xml[]): uma nota válida vai direto à conferência; várias voltam para a fila com o resumo. */
    public function enviar(Request $req): Response
    {
        $arquivos = $this->arquivos($req->files['xml'] ?? null);
        if ($arquivos === []) {
            throw ValidationException::one('xml', 'Escolha o arquivo XML da nota (pode selecionar vários de uma vez).');
        }
        $ok = [];
        $erros = [];
        foreach (array_slice($arquivos, 0, 50) as [$nome, $tmp, $erro, $tamanho]) {
            if ($erro !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                $erros[] = $nome . ': ' . ($erro === UPLOAD_ERR_INI_SIZE || $erro === UPLOAD_ERR_FORM_SIZE ? 'arquivo grande demais.' : 'falha no envio, tente de novo.');
                continue;
            }
            if ($tamanho > ImportadorNfe::LIMITE_BYTES) {
                $erros[] = $nome . ': arquivo grande demais para um XML de NF-e (limite de 3 MB).';
                continue;
            }
            try {
                $ok[] = ImportadorNfe::registrar((string) file_get_contents($tmp));
            } catch (ValidationException $e) {
                $erros[] = $nome . ': ' . implode(' ', $e->errors);
            }
        }
        if (count($ok) === 1 && $erros === []) {
            return $this->redirect('/compras/importar-xml/' . $ok[0]['id']);
        }
        if ($ok) {
            $this->flash('success', sprintf('%d %s na fila de conferência.', count($ok), count($ok) === 1 ? 'nota entrou' : 'notas entraram'));
        }
        if ($erros) {
            if (!$ok) {
                throw new ValidationException(['xml' => implode("\n", $erros)], count($erros) === 1 ? $erros[0] : 'Nenhuma nota foi aceita. Veja o motivo de cada arquivo.');
            }
            $this->flash('warning', 'Não aceitos: ' . implode(' · ', $erros));
        }
        return $this->redirect('/compras/importar-xml');
    }

    public function conferir(Request $req): Response
    {
        $id = (int) $req->param('id');
        $imp = Repo::findOrFail('nfe_importacoes', $id);
        try {
            $conf = ImportadorNfe::conferencia($id);
        } catch (ValidationException $e) {
            // Arquivo sumiu ou ficou ilegível: mostra a ficha só com o que está na fila.
            $conf = null;
            $this->flash('error', (string) (reset($e->errors) ?: $e->getMessage()));
        }
        $empresa = Empresa::id();
        // Produtos escolhidos antes de um erro de validação (para remontar os campos de busca).
        $ids = array_filter(array_map(static fn ($l): int => is_array($l) ? (int) ($l['produto_id'] ?? 0) : 0, (array) Session::old('itens', [])));
        $oldProdutos = $ids ? array_column(DB::all('SELECT id, codigo, nome, unidade, tipo, controla_estoque FROM produtos WHERE id IN (' . DB::in($ids) . ')', array_values($ids)), null, 'id') : [];
        return $this->view('compras/importar/conferir', [
            'oldProdutos' => $oldProdutos,
            'title' => 'NF-e ' . $imp['numero'] . ' — ' . $imp['emitente_nome'], 'imp' => $imp, 'conf' => $conf,
            'compra' => $imp['compra_id'] ? DB::one('SELECT id, numero, status FROM compras WHERE id = ?', [(int) $imp['compra_id']]) : null,
            'verCustos' => Auth::can('produtos.ver_custos'),
            'depositos' => array_column(DB::all('SELECT id, nome FROM depositos WHERE empresa_id = ? AND ativo = 1 ORDER BY padrao DESC, nome', [$empresa]), 'nome', 'id'),
            'depositoPadrao' => Estoque::depositoPadrao(),
            'contas' => self::contas($empresa), 'centros' => CentrosCusto::opcoes($empresa),
            'formas' => array_column(DB::all('SELECT id, nome FROM formas_pagamento WHERE ativo = 1 AND liquidacao_imediata = 0 ORDER BY ordem, nome'), 'nome', 'id'),
            'unidades' => array_column(DB::all("SELECT sigla, CONCAT(sigla, ' — ', descricao) AS rotulo FROM unidades_medida WHERE ativo = 1 ORDER BY sigla"), 'rotulo', 'sigla'),
            'historico' => Historico::de('nfe_importacoes', $id),
            'podeConfirmar' => $imp['status'] === 'PENDENTE' && $conf !== null,
        ]);
    }

    public function confirmar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $compraId = ImportadorNfe::confirmar($id, $req->post);
        $numero = DB::val('SELECT numero FROM compras WHERE id = ?', [$compraId]);
        $this->flash('success', sprintf('Nota importada: compra #%s recebida, estoque atualizado e duplicatas lançadas em contas a pagar.', $numero));
        return $this->redirect('/compras/' . $compraId);
    }

    public function descartar(Request $req): Response
    {
        ImportadorNfe::descartar((int) $req->param('id'), $req->str('motivo'));
        $this->flash('success', 'Nota descartada. Se precisar, envie o XML de novo.');
        return $this->redirect('/compras/importar-xml');
    }

    public function xml(Request $req): Response
    {
        $imp = Repo::findOrFail('nfe_importacoes', (int) $req->param('id'));
        try {
            $xml = ImportadorNfe::arquivo($imp);
        } catch (ValidationException $e) {
            $this->flash('error', (string) reset($e->errors));
            return $this->redirect('/compras/importar-xml/' . (int) $imp['id']);
        }
        return (new Response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']))
            ->header('Content-Disposition', 'attachment; filename="' . $imp['chave'] . '-procNFe.xml"')
            ->header('X-Content-Type-Options', 'nosniff')->noCache();
    }

    /** @return array<string,array<int,string>> contas de despesa agrupadas (para notas de serviço/consumo) */
    private static function contas(int $empresa): array
    {
        $out = [];
        foreach (PlanoContas::analiticas($empresa, PlanoContas::TIPOS_DESPESA) as $c) {
            $out[(string) ($c['grupo'] ?? 'Despesas')][(int) $c['id']] = $c['codigo'] . ' — ' . $c['nome'];
        }
        return $out;
    }

    /**
     * Normaliza $_FILES de campo simples ou múltiplo.
     * @return list<array{0:string,1:string,2:int,3:int}> nome, caminho temporário, erro, tamanho
     */
    private function arquivos(mixed $f): array
    {
        if (!is_array($f) || !isset($f['name'])) {
            return [];
        }
        $out = [];
        foreach ((array) $f['name'] as $i => $nome) {
            $erro = (int) (is_array($f['error']) ? $f['error'][$i] : $f['error']);
            if ($erro === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = [basename((string) $nome), (string) (is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name']), $erro,
                (int) (is_array($f['size']) ? $f['size'][$i] : $f['size'])];
        }
        return $out;
    }
}
