<?php

declare(strict_types=1);

namespace Erp\Http;

use Erp\Core\Controller;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Platform\Auth;
use Erp\Platform\Busca;

final class PainelController extends Controller
{
    public function index(Request $req): Response
    {
        if (!Auth::can('painel.ver')) {
            foreach (['pdv.operar' => '/pdv', 'vendas.ver' => '/vendas', 'financeiro.ver' => '/financeiro/receber', 'estoque.ver' => '/estoque', 'compras.ver' => '/compras'] as $perm => $to) {
                if (Auth::can($perm)) {
                    return $this->redirect($to);
                }
            }
            return $this->redirect('/conta');
        }
        $dados = class_exists(\Erp\Domain\Painel::class) ? \Erp\Domain\Painel::dados() : [];
        return $this->view('painel/index', ['title' => 'Painel', 'd' => $dados]);
    }

    public function search(Request $req): Response
    {
        $q = trim($req->query('q'));
        return $this->json(['ok' => true, 'groups' => mb_strlen($q) >= 2 ? Busca::buscar($q) : []]);
    }
}
