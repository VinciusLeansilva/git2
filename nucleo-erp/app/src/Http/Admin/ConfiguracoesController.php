<?php

declare(strict_types=1);

namespace Erp\Http\Admin;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Core\Settings;
use Erp\Domain\Empresas;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/** Configurações do sistema, por seção, e a área de perigo (remover dados de demonstração). */
final class ConfiguracoesController extends Controller
{
    public function index(Request $req): Response
    {
        $matriz = DB::one("SELECT * FROM empresas_unidades WHERE id = ?", [Empresa::raiz()]);
        return $this->view('admin/configuracoes/index', [
            'title' => 'Configurações',
            's' => Settings::all(),
            'smtpSenhaDefinida' => Settings::get('smtp_pass') !== '',
            'matriz' => $matriz,
            'pendencias' => $matriz ? Empresas::pendenciasNfe($matriz) : [],
            'demo' => Empresas::contagemDemonstracao(),
            'periodoFechado' => (bool) DB::val('SELECT 1 FROM empresas_unidades WHERE fechado_ate IS NOT NULL LIMIT 1'),
            'removidos' => Session::getFlash('demo_removida'),
            'emailFila' => DB::one("SELECT COUNT(*) AS fila, SUM(status = 'failed') AS falhas FROM email_queue WHERE status IN ('queued','failed')"),
            'ehAdmin' => Auth::isAdmin(),
        ]);
    }

    public function salvar(Request $req): Response
    {
        $secao = $req->param('secao');
        Empresas::salvarConfiguracoes($secao, $req->post);
        $this->flash('success', 'Configurações salvas. Valem a partir de agora para todos os usuários.');
        return $this->redirect('/admin/configuracoes#' . $secao);
    }

    public function testarEmail(Request $req): Response
    {
        Empresas::testarEmail($req->str('email_teste'));
        $this->flash('success', 'E-mail de teste colocado na fila de envio. Confira a caixa de entrada (e o spam) em alguns minutos.');
        return $this->redirect('/admin/configuracoes#email');
    }

    public function removerDemonstracao(Request $req): Response
    {
        $r = Empresas::removerDemonstracao($req->str('motivo'), $req->str('confirmacao'));
        Session::flash('demo_removida', $r);
        $this->flash('success', 'Dados de demonstração removidos. A estrutura (plano de contas, centros de custo, formas de pagamento) foi mantida.');
        return $this->redirect('/admin/configuracoes#perigo');
    }
}
