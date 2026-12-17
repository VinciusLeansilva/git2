<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\DB;
use Loja\Core\Money;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Domain\Coupons;

final class CouponsController extends AdminController
{
    public function index(Request $req): Response
    {
        $coupons = DB::all(
            'SELECT c.*, (SELECT COALESCE(SUM(o.discount_cents), 0) FROM coupon_redemptions r JOIN orders o ON o.id = r.order_id
                          WHERE r.coupon_id = c.id AND o.payment_status = \'approved\') AS discount_given,
                         (SELECT COALESCE(SUM(o.total_cents), 0) FROM coupon_redemptions r JOIN orders o ON o.id = r.order_id
                          WHERE r.coupon_id = c.id AND o.payment_status = \'approved\' AND o.status <> \'refunded\') AS revenue
             FROM coupons c ORDER BY c.active DESC, c.id DESC'
        );
        $editId = (int) $req->query('editar');
        return $this->view('admin/coupons', [
            'title' => 'Cupons de desconto',
            'active' => 'cupons',
            'coupons' => $coupons,
            'edit' => $editId ? DB::one('SELECT * FROM coupons WHERE id = ?', [$editId]) : null,
        ]);
    }

    public function save(Request $req): Response
    {
        $id = $req->int('id');
        if ($id && DB::val('SELECT id FROM coupons WHERE id = ?', [$id]) === null) {
            $this->notFound();
        }
        $back = '/admin/cupons' . ($id ? '?editar=' . $id : '');
        $errors = [];
        $code = mb_strtoupper(preg_replace('/\s+/', '', $req->str('code')) ?? '');
        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
            $errors['code'] = 'Use de 3 a 40 letras, números, hífen ou sublinhado (sem espaços nem acentos).';
        } elseif (DB::val('SELECT id FROM coupons WHERE code = ? AND id <> ?', [$code, $id]) !== null) {
            $errors['code'] = 'Já existe um cupom com esse código.';
        }
        $type = $req->str('type');
        if (!isset(Coupons::TYPES[$type])) {
            $errors['type'] = 'Escolha o tipo de desconto.';
        }
        $value = 0;
        if ($type === 'percent') {
            $value = (int) round((float) str_replace(',', '.', $req->str('value')));
            if ($value < 1 || $value > 100) {
                $errors['value'] = 'O percentual deve ficar entre 1 e 100.';
            }
        } elseif ($type === 'fixed') {
            $value = (int) Money::parse($req->str('value'));
            if ($value <= 0) {
                $errors['value'] = 'Informe o valor do desconto em reais.';
            }
        }
        $min = Money::parse($req->str('min_subtotal')) ?? 0;
        $dates = [];
        foreach (['starts_at', 'ends_at'] as $f) {
            $raw = $req->str($f);
            $ts = $raw !== '' ? strtotime($raw) : false;
            if ($raw !== '' && $ts === false) {
                $errors[$f] = 'Data inválida.';
            }
            $dates[$f] = $ts ? date('Y-m-d H:i:s', $ts) : null;
        }
        if ($dates['starts_at'] && $dates['ends_at'] && $dates['ends_at'] <= $dates['starts_at']) {
            $errors['ends_at'] = 'O fim precisa ser depois do início.';
        }
        if ($errors) {
            return $this->withErrors($req, $errors, $back);
        }
        $data = [
            'code' => $code,
            'description' => mb_substr($req->str('description'), 0, 200) ?: null,
            'type' => $type,
            'value' => $value,
            'min_subtotal_cents' => max(0, $min),
            'max_uses' => $req->str('max_uses') !== '' ? max(1, $req->int('max_uses')) : null,
            'per_customer_limit' => $req->str('per_customer_limit') !== '' ? max(1, $req->int('per_customer_limit')) : null,
            'first_purchase_only' => $req->bool('first_purchase_only') ? 1 : 0,
            'starts_at' => $dates['starts_at'],
            'ends_at' => $dates['ends_at'],
            'active' => $req->bool('active') ? 1 : 0,
        ];
        if ($id) {
            DB::update('coupons', $data, 'id = ?', [$id]);
        } else {
            $id = DB::insert('coupons', $data);
        }
        $this->audit('coupon_save', 'coupon', $id, ['code' => $code]);
        return $this->ok('Cupom ' . $code . ' salvo.', '/admin/cupons');
    }

    public function destroy(Request $req): Response
    {
        $id = (int) $req->param('id');
        $c = DB::one('SELECT * FROM coupons WHERE id = ?', [$id]);
        if (!$c) {
            $this->notFound();
        }
        $used = (int) DB::val('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ?', [$id]);
        if ($used > 0) {
            DB::exec('UPDATE coupons SET active = 0 WHERE id = ?', [$id]);
            $this->audit('coupon_disable', 'coupon', $id, ['code' => $c['code']]);
            return $this->ok('O cupom já foi usado em pedidos, então foi desativado (o histórico fica preservado).', '/admin/cupons');
        }
        DB::exec('DELETE FROM coupons WHERE id = ?', [$id]);
        $this->audit('coupon_delete', 'coupon', $id, ['code' => $c['code']]);
        return $this->ok('Cupom excluído.', '/admin/cupons');
    }
}
