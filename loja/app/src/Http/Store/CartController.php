<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\Crypto;
use Loja\Core\DB;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\ValidationException;
use Loja\Domain\Analytics;
use Loja\Domain\Cart;
use Loja\Domain\Catalog;
use Loja\Domain\Coupons;

final class CartController extends StoreController
{
    public function show(Request $req): Response
    {
        Analytics::track('page_view');
        $s = Cart::summary();
        $ids = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['product_id'], $s['lines'])));
        return $this->view('store/cart', [
            's' => $s,
            'crossSell' => $ids ? Catalog::crossSell($ids, 4) : Catalog::bestSellers(4),
        ]);
    }

    public function summary(Request $req): Response
    {
        return $this->json(Cart::json());
    }

    public function add(Request $req): Response
    {
        $variantId = $req->int('variant_id');
        $qty = max(1, $req->int('quantity', 1));
        $buyNow = $req->bool('buy_now');
        try {
            Cart::add($variantId, $qty);
        } catch (ValidationException $e) {
            return $this->fail($req, $e->getMessage(), $req->referer() !== '' ? null : '/carrinho');
        }

        $v = DB::one('SELECT v.id, v.sku, v.title, v.price_cents, p.id AS product_id, p.name, p.has_variants FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$variantId]);
        $event = null;
        if ($v) {
            Analytics::track('add_to_cart', (int) $v['product_id'], (int) $v['price_cents'] * $qty);
            $event = $this->event('add_to_cart', (int) $v['price_cents'] * $qty, [
                $this->gaItem((int) $v['product_id'], (string) $v['name'], (int) $v['price_cents'], $qty, (int) $v['has_variants'] ? (string) $v['title'] : null, $v['sku']),
            ]);
        }

        if ($req->wantsJson()) {
            return $this->json([
                'ok' => true,
                'message' => 'Produto adicionado ao carrinho.',
                'redirect' => $buyNow ? '/checkout' : null,
                'cart' => Cart::json(),
                'event' => $event,
            ]);
        }
        if ($buyNow) {
            return $this->redirect('/checkout');
        }
        $this->flash('success', 'Produto adicionado ao carrinho.');
        return $this->redirect('/carrinho');
    }

    public function update(Request $req): Response
    {
        $error = null;
        try {
            Cart::update($req->int('variant_id'), $req->int('quantity'));
        } catch (ValidationException $e) {
            $error = $e->getMessage();
        }
        if ($req->wantsJson()) {
            return $this->json(['ok' => $error === null, 'error' => $error, 'cart' => Cart::json()]);
        }
        if ($error !== null) {
            $this->flash('error', $error);
        }
        return $this->redirect('/carrinho');
    }

    public function remove(Request $req): Response
    {
        Cart::remove($req->int('variant_id'));
        if ($req->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => Cart::json()]);
        }
        return $this->redirect('/carrinho');
    }

    public function coupon(Request $req): Response
    {
        $code = mb_strtoupper(trim($req->str('code')));
        $to = $this->returnPath($req);
        if ($code === '') {
            return $this->fail($req, 'Digite o código do cupom.', $to);
        }
        if (!RateLimiter::hit('coupon:' . $req->ip(), 15, 600)) {
            return $this->fail($req, 'Muitas tentativas. Aguarde alguns minutos e tente de novo.', $to);
        }
        $s = Cart::summary();
        if ($s['count'] === 0) {
            return $this->fail($req, 'Adicione produtos ao carrinho antes de aplicar o cupom.', $to);
        }
        $cart = Cart::current();
        $check = Coupons::validate($code, (int) $s['totals']['subtotal'], $cart && $cart['email'] ? (string) $cart['email'] : null);
        if (!$check['ok']) {
            return $this->fail($req, (string) $check['error'], $to);
        }
        Cart::setCoupon((string) $check['coupon']['code']);
        $msg = 'Cupom ' . $check['coupon']['code'] . ' aplicado: ' . Coupons::describe($check['coupon']) . '.';
        if ($req->wantsJson()) {
            return $this->json(['ok' => true, 'message' => $msg, 'cart' => Cart::json()]);
        }
        $this->flash('success', $msg);
        return $this->redirect($to);
    }

    public function removeCoupon(Request $req): Response
    {
        Cart::setCoupon(null);
        if ($req->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => Cart::json()]);
        }
        $this->flash('success', 'Cupom removido.');
        return $this->redirect($this->returnPath($req));
    }

    /** Link do e-mail de carrinho abandonado. */
    public function recover(Request $req): Response
    {
        if (!Cart::restore($req->param('token'))) {
            $this->flash('error', 'Este carrinho não está mais disponível — talvez a compra já tenha sido concluída.');
            return $this->redirect('/');
        }
        $this->flash('success', 'Recuperamos o seu carrinho. É só finalizar! 😊');
        return $this->redirect('/carrinho');
    }

    public function optOut(Request $req): Response
    {
        $token = $req->param('token');
        if (!Crypto::verify($token, $req->query('s'), 'cart-optout')) {
            return $this->message('Link inválido', 'Não foi possível confirmar este link. Se continuar recebendo lembretes, responda o e-mail que resolvemos.', 400);
        }
        DB::exec('UPDATE carts SET recovery_count = 2, recovery_sent_at = COALESCE(recovery_sent_at, NOW()) WHERE token = ?', [$token]);
        return $this->message('Pronto!', 'Você não receberá mais lembretes sobre este carrinho.');
    }

    private function fail(Request $req, string $message, ?string $to): Response
    {
        if ($req->wantsJson()) {
            return $this->json(['ok' => false, 'error' => $message, 'cart' => Cart::json()], 422);
        }
        $this->flash('error', $message);
        return $to !== null ? $this->redirect($to) : $this->back($req, '/carrinho');
    }

    private function returnPath(Request $req): string
    {
        return $req->str('return') === '/checkout' ? '/checkout' : '/carrinho';
    }
}
