<?php

declare(strict_types=1);

namespace Erp\Http\Cadastros;

use Erp\Core\Controller;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Produtos;

/** Produtos e serviços: catálogo, cadastro, ficha e a busca usada pelas outras telas. */
final class ProdutosController extends Controller
{
    /** Autocompletar: /api/produtos?q=&deposito_id=&tabela_id=&tipo=PRODUTO|SERVICO&limit=&ids=&fornecedor_id=&data= */
    public function buscar(Request $req): Response
    {
        return $this->json(['items' => Produtos::buscar($req->query('q'), $this->opcoesBusca($req))]);
    }

    /** Leitor de código de barras: /api/produtos/codigo/{código interno ou EAN} */
    public function porCodigo(Request $req): Response
    {
        $codigo = trim($req->param('codigo'));
        $item = Produtos::porCodigo($codigo, $this->opcoesBusca($req));
        if ($item === null) {
            return $this->json(['ok' => false, 'error' => sprintf('Nenhum produto ativo com o código ou EAN "%s".', mb_substr($codigo, 0, 60))], 404);
        }
        return $this->json(['ok' => true, 'item' => $item]);
    }

    /** @return array<string,string> */
    private function opcoesBusca(Request $req): array
    {
        $o = [];
        foreach (['deposito_id', 'tabela_id', 'tipo', 'limit', 'ids', 'fornecedor_id', 'data'] as $k) {
            $o[$k] = $req->query($k);
        }
        return $o;
    }
}
