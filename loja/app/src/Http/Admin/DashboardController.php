<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\DB;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Domain\Analytics;
use Loja\Domain\Catalog;
use Loja\Domain\Dashboard;
use Loja\Seed\Seeder;

final class DashboardController extends AdminController
{
    public function index(Request $req): Response
    {
        $period = Dashboard::period($req->query('periodo', '30d'));
        $kpis = Dashboard::kpis($period['from'], $period['to']);
        $prev = Dashboard::kpis($period['prev_from'], $period['prev_to']);
        return $this->view('admin/dashboard', [
            'title' => 'Painel',
            'active' => 'painel',
            'period' => $period,
            'kpis' => $kpis,
            'prev' => $prev,
            'series' => Dashboard::revenueSeries($period['from'], $period['to']),
            'funnel' => Analytics::funnel($period['from'], $period['to']),
            'sources' => Analytics::sources($period['from'], $period['to']),
            'top' => Dashboard::topProducts($period['from'], $period['to']),
            'attention' => Dashboard::attention(),
            'lowStock' => Dashboard::lowStock(),
            'recent' => DB::all('SELECT id, number, name, total_cents, status, payment_method, created_at FROM orders ORDER BY id DESC LIMIT 8'),
            'checklist' => Dashboard::checklist(),
            'canLaunch' => Dashboard::canLaunch(),
            'isLive' => Settings::isLive(),
            'demoCount' => (int) DB::val("SELECT COUNT(*) FROM products WHERE is_demo = 1 AND status <> 'archived'"),
            'realCount' => (int) DB::val('SELECT COUNT(*) FROM products WHERE is_demo = 0'),
        ]);
    }

    public function launch(Request $req): Response
    {
        $mode = $req->str('mode') === 'prelaunch' ? 'prelaunch' : 'live';
        if ($mode === 'live') {
            if (!Dashboard::canLaunch()) {
                $this->flash('error', 'Complete os itens obrigatórios da lista "Antes de abrir a loja".');
                return $this->redirect('/admin#lancamento');
            }
            $values = ['store_mode' => 'live'];
            if (Settings::get('launched_at') === '') {
                $values['launched_at'] = DB::now();
            }
            Settings::setMany($values);
            $this->audit('store_launch', 'settings', 'store_mode', ['mode' => 'live']);
            Catalog::resetCache();
            return $this->ok('Sua loja está no ar! Compartilhe o link e acompanhe os pedidos por aqui.', '/admin');
        }
        Settings::set('store_mode', 'prelaunch');
        $this->audit('store_prelaunch', 'settings', 'store_mode', ['mode' => 'prelaunch']);
        return $this->ok('A loja voltou ao modo pré-lançamento: só administradores veem a vitrine.', '/admin');
    }

    public function removeDemo(Request $req): Response
    {
        $n = Seeder::removeDemo();
        Catalog::resetCache();
        $this->audit('demo_remove', 'product', null, ['count' => $n]);
        return $this->ok($n > 0 ? plural($n, 'produto de demonstração removido', 'produtos de demonstração removidos') . '.' : 'Não havia produtos de demonstração.', '/admin');
    }

    public function createDemo(Request $req): Response
    {
        $n = Seeder::demo();
        Catalog::resetCache();
        $this->audit('demo_create', 'product', null, ['count' => $n]);
        return $this->ok($n > 0 ? plural($n, 'produto de demonstração criado', 'produtos de demonstração criados') . ' (visíveis só para administradores).' : 'Os produtos de demonstração já existem.', '/admin');
    }
}
