<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\Csv;
use Loja\Core\DB;
use Loja\Core\Money;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\ValidationException;
use Loja\Domain\Downloads;
use Loja\Domain\Notifier;
use Loja\Domain\Orders;
use Loja\Domain\Payments;
use Throwable;

final class OrdersController extends AdminController
{
    public const TABS = [
        '' => 'Todos',
        'pending' => 'Aguardando pagamento',
        'a-enviar' => 'A enviar',
        'shipped' => 'Enviados',
        'delivered' => 'Entregues',
        'canceled' => 'Cancelados',
    ];

    /** @return array{0:string,1:list<mixed>} */
    private function filters(Request $req): array
    {
        $where = ['1=1'];
        $params = [];
        $q = mb_substr($req->query('q'), 0, 100);
        if ($q !== '') {
            $digits = Str::digits($q);
            $cond = ['o.name LIKE ?', 'o.email LIKE ?'];
            $params[] = $this->like($q);
            $params[] = $this->like($q);
            if ($digits !== '') {
                $cond[] = 'o.number = ?';
                $params[] = (int) ltrim($digits, '0') ?: 0;
                if (strlen($digits) >= 8) {
                    $cond[] = 'o.phone LIKE ?';
                    $params[] = '%' . $digits . '%';
                    $cond[] = 'o.cpf = ?';
                    $params[] = $digits;
                }
            }
            $cond[] = 'o.tracking_code = ?';
            $params[] = strtoupper($q);
            $where[] = '(' . implode(' OR ', $cond) . ')';
        }
        $status = $req->query('status');
        switch ($status) {
            case 'a-enviar':
                $where[] = "o.status IN ('paid','processing') AND o.requires_shipping = 1";
                break;
            case 'pix-informado':
                $where[] = "o.status = 'pending' AND o.customer_says_paid_at IS NOT NULL";
                break;
            case 'alerta':
                $where[] = "EXISTS (SELECT 1 FROM order_events e WHERE e.order_id = o.id AND e.type IN ('payment_mismatch','stock_warning'))";
                break;
            default:
                if (isset(Orders::STATUS[$status])) {
                    $where[] = 'o.status = ?';
                    $params[] = $status;
                }
        }
        $method = $req->query('metodo');
        if (isset(Orders::METHODS[$method])) {
            $where[] = 'o.payment_method = ?';
            $params[] = $method;
        }
        foreach (['de' => '>=', 'ate' => '<'] as $key => $op) {
            $d = $req->query($key);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d)) {
                $where[] = 'o.created_at ' . $op . ' ?' . ($key === 'ate' ? ' + INTERVAL 1 DAY' : '');
                $params[] = $d;
            }
        }
        return [implode(' AND ', $where), $params];
    }

    public function index(Request $req): Response
    {
        [$where, $params] = $this->filters($req);
        $pg = $this->paging($req, 30);
        $total = (int) DB::val('SELECT COUNT(*) FROM orders o WHERE ' . $where, $params);
        $orders = DB::all(
            'SELECT o.id, o.number, o.name, o.email, o.status, o.payment_method, o.payment_status, o.total_cents, o.created_at,
                    o.customer_says_paid_at, o.requires_shipping, o.shipping_method, o.tracking_code,
                    (SELECT SUM(quantity) FROM order_items i WHERE i.order_id = o.id) AS items
             FROM orders o WHERE ' . $where . ' ORDER BY o.id DESC LIMIT ' . $pg['per'] . ' OFFSET ' . $pg['offset'],
            $params
        );
        $counts = ['' => (int) DB::val('SELECT COUNT(*) FROM orders')];
        foreach (DB::all('SELECT status, COUNT(*) AS n FROM orders GROUP BY status') as $r) {
            $counts[(string) $r['status']] = (int) $r['n'];
        }
        $counts['a-enviar'] = (int) DB::val("SELECT COUNT(*) FROM orders WHERE status IN ('paid','processing') AND requires_shipping = 1");
        return $this->view('admin/orders/index', [
            'title' => 'Pedidos',
            'active' => 'pedidos',
            'orders' => $orders,
            'counts' => $counts,
            'filters' => $req->query,
            'pagination' => $this->pagination($req, $total, $pg['page'], $pg['per']),
            'sum' => (int) DB::val("SELECT COALESCE(SUM(total_cents), 0) FROM orders o WHERE " . $where . " AND o.payment_status = 'approved' AND o.status <> 'refunded'", $params),
        ]);
    }

    public function export(Request $req): Response
    {
        [$where, $params] = $this->filters($req);
        $this->audit('orders_export', 'order', null, ['filters' => array_intersect_key($req->query, array_flip(['q', 'status', 'metodo', 'de', 'ate']))]);
        $rows = (static function () use ($where, $params): \Generator {
            $stmt = DB::run('SELECT o.* FROM orders o WHERE ' . $where . ' ORDER BY o.id DESC LIMIT 20000', $params);
            while ($o = $stmt->fetch()) {
                yield [
                    $o['number'], dt($o['created_at']), Orders::statusLabel((string) $o['status']), Orders::METHODS[$o['payment_method']] ?? $o['payment_method'],
                    Orders::PAYMENT_STATUS[$o['payment_status']] ?? $o['payment_status'], dt($o['paid_at']), $o['name'], $o['email'], $o['phone'],
                    $o['cpf'] ? Str::formatCpf((string) $o['cpf']) : '', $o['coupon_code'],
                    Money::format((int) $o['subtotal_cents'], false), Money::format((int) $o['discount_cents'] + (int) $o['pix_discount_cents'], false),
                    Money::format((int) $o['shipping_cents'], false), Money::format((int) $o['total_cents'], false), $o['shipping_method'],
                    $o['ship_cep'] ? Str::formatCep((string) $o['ship_cep']) : '', trim($o['ship_street'] . ', ' . $o['ship_number'] . ' ' . $o['ship_complement'], ' ,'),
                    $o['ship_district'], $o['ship_city'], $o['ship_uf'], $o['tracking_code'], $o['utm'],
                ];
            }
        })();
        return Csv::response('pedidos-' . date('Y-m-d') . '.csv', [
            'Pedido', 'Data', 'Situação', 'Pagamento', 'Status do pagamento', 'Pago em', 'Cliente', 'E-mail', 'Telefone', 'CPF', 'Cupom',
            'Subtotal', 'Descontos', 'Frete', 'Total', 'Envio', 'CEP', 'Endereço', 'Bairro', 'Cidade', 'UF', 'Rastreio', 'Origem',
        ], $rows);
    }

    private function order(Request $req): array
    {
        $o = Orders::find((int) $req->param('id'));
        if (!$o) {
            $this->notFound();
        }
        return $o;
    }

    public function show(Request $req): Response
    {
        $o = $this->order($req);
        $customer = $o['customer_id'] ? DB::one('SELECT id, orders_count, total_spent_cents FROM customers WHERE id = ?', [$o['customer_id']]) : null;
        return $this->view('admin/orders/show', [
            'title' => 'Pedido #' . $o['number'],
            'active' => 'pedidos',
            'o' => $o,
            'items' => Orders::items((int) $o['id']),
            'events' => array_reverse(Orders::events((int) $o['id'])),
            'payments' => DB::all('SELECT provider, provider_ref, method, status, amount_cents, created_at, updated_at FROM payments WHERE order_id = ? ORDER BY id DESC', [$o['id']]),
            'downloads' => Downloads::forOrder((int) $o['id']),
            'customer' => $customer,
            'alerts' => DB::all("SELECT message, created_at FROM order_events WHERE order_id = ? AND type IN ('payment_mismatch','stock_warning') ORDER BY id DESC", [$o['id']]),
        ]);
    }

    public function printSlip(Request $req): Response
    {
        $o = $this->order($req);
        return $this->view('admin/orders/print', ['o' => $o, 'items' => Orders::items((int) $o['id'])]);
    }

    public function markPaid(Request $req): Response
    {
        $o = $this->order($req);
        $to = '/admin/pedidos/' . $o['id'];
        if (!$req->bool('confirm')) {
            $this->flash('error', 'Confirme que o pagamento foi recebido na sua conta.');
            return $this->redirect($to);
        }
        $note = mb_substr($req->str('note'), 0, 200);
        $done = Orders::markPaid((int) $o['id'], 'Confirmado manualmente por ' . $this->actor() . ($note !== '' ? ': ' . $note : '.'), $this->actor());
        $this->audit('order_mark_paid', 'order', (int) $o['id'], ['note' => $note]);
        return $done ? $this->ok('Pagamento confirmado. O cliente recebeu um e-mail.', $to) : $this->ok('Este pedido já estava pago.', $to);
    }

    public function fulfillment(Request $req): Response
    {
        $o = $this->order($req);
        $to = '/admin/pedidos/' . $o['id'];
        try {
            Orders::setFulfillment((int) $o['id'], $req->str('status'), [
                'code' => $req->str('tracking_code'),
                'carrier' => $req->str('carrier'),
                'url' => $req->str('tracking_url'),
            ]);
        } catch (ValidationException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect($to);
        }
        $this->audit('order_fulfillment', 'order', (int) $o['id'], ['status' => $req->str('status')]);
        $msg = match ($req->str('status')) {
            'processing' => 'Pedido marcado como em separação.',
            'shipped' => 'Pedido marcado como enviado. O cliente foi avisado por e-mail.',
            default => 'Pedido marcado como entregue.',
        };
        return $this->ok($msg, $to);
    }

    public function cancel(Request $req): Response
    {
        $o = $this->order($req);
        $to = '/admin/pedidos/' . $o['id'];
        if ($o['payment_status'] === 'approved') {
            $this->flash('error', 'Este pedido já foi pago. Use "Reembolsar" para devolver o dinheiro e cancelar.');
            return $this->redirect($to);
        }
        $reason = mb_substr($req->str('reason'), 0, 200) ?: 'cancelado pela loja';
        $done = Orders::cancel((int) $o['id'], $reason, $this->actor(), $req->bool('notify'));
        $this->audit('order_cancel', 'order', (int) $o['id'], ['reason' => $reason]);
        if ($done && in_array($o['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true)) {
            $this->flash('success', 'Pedido cancelado e estoque devolvido. Se o cliente ainda pagar pelo link antigo, o pagamento aparece aqui como alerta.');
            return $this->redirect($to);
        }
        return $done ? $this->ok('Pedido cancelado e estoque devolvido.', $to) : $this->ok('Não foi possível cancelar: o pedido já foi enviado, entregue ou cancelado.', $to);
    }

    public function refund(Request $req): Response
    {
        $o = $this->order($req);
        $to = '/admin/pedidos/' . $o['id'];
        if (!$req->bool('confirm')) {
            $this->flash('error', 'Confirme o reembolso marcando a caixa de confirmação.');
            return $this->redirect($to);
        }
        if ($o['status'] === 'refunded') {
            return $this->ok('Este pedido já foi reembolsado.', $to);
        }
        try {
            Payments::refund((int) $o['id'], $req->bool('restock'));
        } catch (Throwable $e) {
            $this->flash('error', 'O Mercado Pago recusou o estorno: ' . mb_substr($e->getMessage(), 0, 200) . '. Tente pelo painel do Mercado Pago.');
            return $this->redirect($to);
        }
        $this->audit('order_refund', 'order', (int) $o['id'], ['restock' => $req->bool('restock')]);
        $isMp = in_array($o['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true) && $o['mp_payment_id'];
        return $this->ok($isMp ? 'Estorno solicitado ao Mercado Pago e pedido marcado como reembolsado.' : 'Pedido marcado como reembolsado. Devolva o valor ao cliente pelo mesmo meio de pagamento.', $to);
    }

    public function note(Request $req): Response
    {
        $o = $this->order($req);
        $note = mb_substr($req->str('note'), 0, 500);
        if ($note !== '') {
            Orders::event((int) $o['id'], 'note', $note, [], $this->actor());
        }
        return $this->redirect('/admin/pedidos/' . $o['id'] . '#historico');
    }

    public function sync(Request $req): Response
    {
        $o = $this->order($req);
        $to = '/admin/pedidos/' . $o['id'];
        if (!in_array($o['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true) || !Settings::mpConfigured()) {
            return $this->ok('Este pedido não usa o Mercado Pago.', $to);
        }
        try {
            Payments::syncOrder((int) $o['id']);
        } catch (Throwable $e) {
            $this->flash('error', 'Não foi possível consultar o Mercado Pago agora: ' . mb_substr($e->getMessage(), 0, 160));
            return $this->redirect($to);
        }
        $fresh = Orders::find((int) $o['id']);
        return $this->ok('Consulta feita. Situação do pagamento: ' . (Orders::PAYMENT_STATUS[$fresh['payment_status'] ?? ''] ?? '—') . '.', $to);
    }

    public function resendEmail(Request $req): Response
    {
        $o = $this->order($req);
        $to = '/admin/pedidos/' . $o['id'];
        if (!RateLimiter::hit('resend:' . $o['id'], 6, 3600)) {
            $this->flash('error', 'Muitos reenvios para este pedido. Tente mais tarde.');
            return $this->redirect($to);
        }
        $kind = $req->str('kind');
        $sent = true;
        if ($kind === 'paid' && $o['payment_status'] === 'approved') {
            Notifier::orderPaid($o, false);
        } elseif ($kind === 'shipped' && $o['shipped_at']) {
            Notifier::orderShipped($o);
        } elseif ($kind === 'created' && $o['status'] === 'pending') {
            Notifier::orderCreated($o, false);
        } else {
            $sent = false;
        }
        if (!$sent) {
            $this->flash('error', 'Esse e-mail não se aplica à situação atual do pedido.');
            return $this->redirect($to);
        }
        Orders::event((int) $o['id'], 'email', 'E-mail reenviado ao cliente (' . $kind . ').', [], $this->actor());
        return $this->ok('E-mail colocado na fila de envio para ' . $o['email'] . '.', $to);
    }
}
