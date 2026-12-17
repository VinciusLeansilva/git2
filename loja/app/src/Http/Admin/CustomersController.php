<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\Csv;
use Loja\Core\DB;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Str;

final class CustomersController extends AdminController
{
    public const FILTERS = [
        '' => 'Todos',
        'compradores' => 'Com compra paga',
        'recorrentes' => 'Compraram 2+ vezes',
        'marketing' => 'Aceitam e-mails',
        'anonimizados' => 'Anonimizados',
    ];

    private const SORTS = [
        'recentes' => 'COALESCE(c.last_order_at, c.created_at) DESC, c.id DESC',
        'gasto' => 'c.total_spent_cents DESC, c.id DESC',
        'pedidos' => 'c.orders_count DESC, c.id DESC',
        'nome' => 'c.name ASC, c.id ASC',
    ];

    /** @return array{0:string,1:list<mixed>} */
    private function filters(Request $req): array
    {
        $filter = $req->query('filtro');
        $where = [$filter === 'anonimizados' ? 'c.anonymized_at IS NOT NULL' : 'c.anonymized_at IS NULL'];
        $params = [];
        $q = mb_substr($req->query('q'), 0, 100);
        if ($q !== '') {
            $cond = ['c.name LIKE ?', 'c.email LIKE ?'];
            $params[] = $this->like($q);
            $params[] = $this->like($q);
            $digits = Str::digits($q);
            if (strlen($digits) >= 8) {
                $cond[] = 'c.phone LIKE ?';
                $params[] = '%' . $digits . '%';
                $cond[] = 'c.cpf = ?';
                $params[] = $digits;
            }
            $where[] = '(' . implode(' OR ', $cond) . ')';
        }
        match ($filter) {
            'compradores' => $where[] = 'c.orders_count > 0',
            'recorrentes' => $where[] = 'c.orders_count > 1',
            'marketing' => $where[] = 'c.accepts_marketing = 1',
            default => null,
        };
        return [implode(' AND ', $where), $params];
    }

    public function index(Request $req): Response
    {
        [$where, $params] = $this->filters($req);
        $sort = array_key_exists($req->query('ordem'), self::SORTS) ? $req->query('ordem') : 'recentes';
        $pg = $this->paging($req, 30);
        $total = (int) DB::val("SELECT COUNT(*) FROM customers c WHERE {$where}", $params);
        $customers = DB::all(
            "SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS all_orders
             FROM customers c WHERE {$where} ORDER BY " . self::SORTS[$sort] . ' LIMIT ? OFFSET ?',
            [...$params, $pg['per'], $pg['offset']]
        );
        $stats = DB::one(
            'SELECT COUNT(*) AS total, SUM(orders_count > 0) AS buyers, SUM(orders_count > 1) AS repeat_buyers,
                    COALESCE(SUM(total_spent_cents), 0) AS spent, COALESCE(SUM(orders_count), 0) AS orders
             FROM customers WHERE anonymized_at IS NULL'
        );
        return $this->view('admin/customers/index', [
            'title' => 'Clientes',
            'active' => 'clientes',
            'customers' => $customers,
            'stats' => $stats,
            'sort' => $sort,
            'filter' => $req->query('filtro'),
            'q' => $req->query('q'),
            'p' => $this->pagination($req, $total, $pg['page'], $pg['per']),
        ]);
    }

    public function export(Request $req): Response
    {
        [$where, $params] = $this->filters($req);
        $this->audit('customers_export', 'customer', null, ['filtro' => $req->query('filtro'), 'q' => $req->query('q')]);
        $rows = (static function () use ($where, $params): \Generator {
            $stmt = DB::run("SELECT c.* FROM customers c WHERE {$where} ORDER BY c.id", $params);
            while ($c = $stmt->fetch()) {
                yield [
                    $c['name'], $c['email'], $c['phone'] ? Str::formatPhone((string) $c['phone']) : '',
                    $c['cpf'] ? Str::formatCpf((string) $c['cpf']) : '',
                    (int) $c['orders_count'], number_format((int) $c['total_spent_cents'] / 100, 2, ',', ''),
                    dt($c['first_order_at']), dt($c['last_order_at']),
                    (int) $c['accepts_marketing'] ? 'sim' : 'não', dt($c['created_at']),
                ];
            }
        })();
        return Csv::response(
            'clientes-' . date('Y-m-d') . '.csv',
            ['nome', 'email', 'telefone', 'cpf', 'pedidos_pagos', 'total_gasto', 'primeira_compra', 'ultima_compra', 'aceita_emails', 'cadastro'],
            $rows
        );
    }

    public function show(Request $req): Response
    {
        $id = (int) $req->param('id');
        $c = DB::one('SELECT * FROM customers WHERE id = ?', [$id]);
        if (!$c) {
            $this->notFound();
        }
        $orders = DB::all('SELECT * FROM orders WHERE customer_id = ? OR (customer_id IS NULL AND email = ?) ORDER BY id DESC LIMIT 100', [$id, $c['email']]);
        $newsletter = DB::one('SELECT * FROM newsletter_subscribers WHERE email = ?', [$c['email']]);
        $carts = DB::all(
            "SELECT ca.*, (SELECT COALESCE(SUM(ci.quantity), 0) FROM cart_items ci WHERE ci.cart_id = ca.id) AS items
             FROM carts ca WHERE ca.email = ? AND ca.status = 'active' ORDER BY ca.last_activity_at DESC LIMIT 5",
            [$c['email']]
        );
        $reviews = DB::all(
            'SELECT r.*, p.name AS product_name FROM reviews r JOIN products p ON p.id = r.product_id WHERE r.email = ? ORDER BY r.id DESC LIMIT 20',
            [$c['email']]
        );
        $products = DB::all(
            "SELECT oi.name AS product_name, SUM(oi.quantity) AS qty, MAX(o.paid_at) AS last_at
             FROM order_items oi JOIN orders o ON o.id = oi.order_id
             WHERE o.customer_id = ? AND o.payment_status = 'approved' AND o.status <> 'refunded'
             GROUP BY oi.name ORDER BY last_at DESC LIMIT 20",
            [$id]
        );
        $address = null;
        foreach ($orders as $o) {
            if ($o['ship_street']) {
                $address = $o;
                break;
            }
        }
        return $this->view('admin/customers/show', [
            'title' => $c['anonymized_at'] ? 'Cliente anonimizado' : (string) ($c['name'] ?: $c['email']),
            'active' => 'clientes',
            'c' => $c,
            'orders' => $orders,
            'newsletter' => $newsletter,
            'carts' => $carts,
            'reviews' => $reviews,
            'products' => $products,
            'address' => $address,
        ]);
    }

    /**
     * Atende pedido de exclusão (LGPD art. 18). Pedidos ficam guardados para obrigações fiscais
     * (art. 16, I), a menos que o dono marque para anonimizar também os dados de contato deles.
     */
    public function anonymize(Request $req): Response
    {
        $id = (int) $req->param('id');
        $c = DB::one('SELECT * FROM customers WHERE id = ?', [$id]);
        if (!$c) {
            $this->notFound();
        }
        if ($c['anonymized_at']) {
            return $this->ok('Este cliente já estava anonimizado.', '/admin/clientes/' . $id);
        }
        if (!$req->bool('confirm')) {
            return $this->withErrors($req, ['confirm' => 'Marque a confirmação para anonimizar.'], '/admin/clientes/' . $id);
        }
        $email = (string) $c['email'];
        $anonEmail = 'anonimizado-' . $id . '-' . Str::token(4) . '@anonimizado.invalid';
        $alsoOrders = $req->bool('orders');
        DB::tx(static function () use ($id, $email, $anonEmail, $alsoOrders): void {
            DB::exec(
                "UPDATE customers SET email = ?, name = 'Cliente anonimizado', phone = NULL, cpf = NULL,
                   accepts_marketing = 0, marketing_consent_at = NULL, anonymized_at = NOW() WHERE id = ?",
                [$anonEmail, $id]
            );
            DB::exec('DELETE FROM newsletter_subscribers WHERE email = ?', [$email]);
            DB::exec('DELETE FROM carts WHERE email = ?', [$email]);
            DB::exec("UPDATE reviews SET email = NULL, customer_name = 'Cliente' WHERE email = ?", [$email]);
            DB::exec('DELETE FROM email_queue WHERE to_email = ?', [$email]);
            DB::exec('UPDATE coupon_redemptions SET email = ? WHERE email = ?', [$anonEmail, $email]);
            if ($alsoOrders) {
                DB::exec(
                    "UPDATE orders SET email = ?, name = 'Cliente anonimizado', phone = NULL, cpf = NULL,
                       ship_street = NULL, ship_number = NULL, ship_complement = NULL, ship_district = NULL,
                       customer_note = NULL, ip = NULL, user_agent = NULL, accepts_marketing = 0
                     WHERE customer_id = ? OR email = ?",
                    [$anonEmail, $id, $email]
                );
            } else {
                DB::exec('UPDATE orders SET ip = NULL, user_agent = NULL, accepts_marketing = 0 WHERE customer_id = ? OR email = ?', [$id, $email]);
            }
        });
        $this->audit('customer_anonymize', 'customer', $id, ['orders' => $alsoOrders]);
        return $this->ok(
            $alsoOrders
                ? 'Cliente anonimizado, incluindo os dados de contato dos pedidos.'
                : 'Cliente anonimizado. Os pedidos foram mantidos para fins fiscais (LGPD art. 16, I).',
            '/admin/clientes/' . $id
        );
    }
}
