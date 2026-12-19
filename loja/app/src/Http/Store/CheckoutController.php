<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\DB;
use Loja\Core\Logger;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Session;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\ValidationException;
use Loja\Core\Validator;
use Loja\Domain\Analytics;
use Loja\Domain\Cart;
use Loja\Domain\Notifier;
use Loja\Domain\Orders;
use Loja\Domain\Payments;
use Loja\Domain\Shipping;

final class CheckoutController extends StoreController
{
    public function show(Request $req): Response
    {
        $cart = Cart::current();
        $s = Cart::summary($cart['cep'] ?? null);
        if ($s['count'] === 0) {
            $this->flash('error', 'Seu carrinho está vazio.');
            return $this->redirect('/carrinho');
        }
        if ($s['has_issues']) {
            $this->flash('error', 'Alguns itens do carrinho precisam de ajuste antes de finalizar.');
            return $this->redirect('/carrinho');
        }
        Analytics::track('checkout_start', null, (int) $s['totals']['subtotal']);

        $last = (array) Session::get('checkout_last', []);
        $prefill = array_filter([
            'email' => $cart['email'] ?? null,
            'name' => $cart['name'] ?? null,
            'phone' => $cart['phone'] ?? null,
            'cep' => $cart['cep'] ?? null,
        ]) + $last;

        $items = [];
        foreach ($s['lines'] as $l) {
            if ($l['available']) {
                $items[] = $this->gaItem((int) $l['product_id'], (string) $l['name'], (int) $l['unit_price_cents'], (int) $l['quantity'], (int) $l['has_variants'] ? (string) $l['variant_title'] : null, $l['sku']);
            }
        }

        $idem = (string) Session::get('checkout_idem', '');
        if ($idem === '') {
            $idem = Str::token(16);
            Session::set('checkout_idem', $idem);
        }

        return $this->view('store/checkout', [
            's' => $s,
            'prefill' => $prefill,
            'methods' => Payments::available(),
            'requireCpf' => Settings::bool('require_cpf'),
            'idempotency' => $idem,
            'events' => [$this->event('begin_checkout', (int) $s['totals']['subtotal'] - (int) $s['totals']['discount'], $items, $s['coupon_code'] ? ['coupon' => $s['coupon_code']] : [])],
        ]);
    }

    public function place(Request $req): Response
    {
        // Duplo clique / reenvio: devolve o pedido já criado com este token.
        $idem = $req->str('idempotency');
        $done = (array) Session::get('checkout_done', []);
        if ($idem !== '' && isset($done[$idem])) {
            return $this->redirect('/pedido/' . $done[$idem]);
        }
        if ($idem === '' || !hash_equals((string) Session::get('checkout_idem', ''), $idem)) {
            $this->flash('error', 'Sua sessão foi atualizada. Confira os dados e finalize novamente.');
            return $this->redirect('/checkout');
        }
        if (!RateLimiter::hit('checkout:' . $req->ip(), 12, 900)) {
            $this->flash('error', 'Muitas tentativas em pouco tempo. Aguarde alguns minutos.');
            return $this->redirect('/checkout');
        }

        $s = Cart::summary();
        if ($s['count'] === 0) {
            $this->flash('error', 'Seu carrinho está vazio.');
            return $this->redirect('/carrinho');
        }

        $d = $this->input($req, (bool) $s['requires_shipping']);
        $errors = $this->validate($d, (bool) $s['requires_shipping']);

        // Guarda o contato mesmo com erro: permite o lembrete de carrinho abandonado.
        if (Validator::email($d['email'])) {
            Cart::setContact($d['email'], $d['name'], $d['phone'], $d['accepts_marketing']);
        }
        if ($errors) {
            return $this->withErrors($req, $errors, '/checkout');
        }

        try {
            $order = Orders::createFromCart($d + ['ip' => $req->ip(), 'user_agent' => mb_substr($req->userAgent(), 0, 255)]);
        } catch (ValidationException $e) {
            return $this->withErrors($req, $e->errors, in_array(array_key_first($e->errors), ['cart', 'coupon'], true) ? '/carrinho' : '/checkout');
        }

        $start = Payments::start($order);
        $order = Orders::find((int) $order['id']) ?? $order;
        Notifier::orderCreated($order);
        Analytics::track('order_created', null, (int) $order['total_cents']);

        $done[$idem] = $order['token'];
        Session::set('checkout_done', array_slice($done, -5, null, true));
        Session::set('checkout_idem', Str::token(16));
        Session::set('checkout_last', array_intersect_key($d, array_flip(['email', 'name', 'phone', 'cep', 'street', 'number', 'complement', 'district', 'city', 'uf'])));
        Session::set('orders_seen', array_slice(array_merge((array) Session::get('orders_seen', []), [$order['token']]), -10));

        if (!$start['ok']) {
            $this->flash('error', $start['error'] ?? 'Não foi possível iniciar o pagamento. Tente novamente pela página do pedido.');
            return $this->redirect('/pedido/' . $order['token']);
        }
        if (!empty($start['redirect']) && $this->isPaymentUrl((string) $start['redirect'])) {
            return Response::redirect((string) $start['redirect'], 303);
        }
        return $this->redirect('/pedido/' . $order['token']);
    }

    /** Cotação de frete por CEP: carrinho (checkout/carrinho) ou um produto (página do produto). */
    public function shippingQuote(Request $req): Response
    {
        $cep = Str::digits($req->query('cep'));
        if (!Validator::cep($cep)) {
            return $this->json(['ok' => false, 'error' => 'CEP inválido.'], 422);
        }
        if (!RateLimiter::hit('frete:' . $req->ip(), 60, 300)) {
            return $this->json(['ok' => false, 'error' => 'Muitas consultas. Tente em instantes.'], 429);
        }

        $variantId = (int) $req->query('variant_id', '0');
        if ($variantId > 0) {
            $qty = max(1, min(99, (int) $req->query('qty', '1')));
            $v = DB::one('SELECT v.price_cents, v.weight_g, p.type FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ? AND v.active = 1', [$variantId]);
            if (!$v) {
                return $this->json(['ok' => false, 'error' => 'Produto indisponível.'], 404);
            }
            if ($v['type'] === 'digital') {
                return $this->json(['ok' => true, 'digital' => true, 'options' => [], 'message' => 'Produto digital: acesso imediato por download após a confirmação do pagamento.']);
            }
            $subtotal = (int) $v['price_cents'] * $qty;
            $weight = (int) $v['weight_g'] * $qty;
        } else {
            $s = Cart::summary();
            if (!$s['requires_shipping']) {
                return $this->json(['ok' => true, 'digital' => true, 'options' => [], 'message' => 'Seu pedido tem apenas produtos digitais: não há frete.']);
            }
            Cart::setCep($cep);
            $subtotal = (int) $s['after_discount'];
            $weight = (int) $s['weight_g'];
        }

        $options = array_map(static fn (array $o): array => $o + [
            'price_fmt' => $o['price_cents'] > 0 ? money($o['price_cents']) : 'Grátis',
            'delivery' => $o['pickup'] ? 'Pronto para retirada ' . Shipping::deliveryText($o['days_min'], $o['days_max']) : 'Entrega ' . Shipping::deliveryText($o['days_min'], $o['days_max']),
        ], Shipping::quote($cep, $subtotal, $weight));

        return $this->json([
            'ok' => true,
            'digital' => false,
            'uf' => Validator::ufFromCep($cep),
            'options' => $options,
            'message' => $options ? null : 'Ainda não entregamos neste CEP. Fale com a gente pelo WhatsApp que encontramos uma solução.',
        ]);
    }

    /** Salva e-mail/nome assim que digitados no checkout (lembrete de carrinho abandonado). */
    public function saveContact(Request $req): Response
    {
        $email = mb_strtolower(trim($req->str('email')));
        if (!Validator::email($email)) {
            return $this->json(['ok' => false], 422);
        }
        if (!RateLimiter::hit('contato:' . $req->ip(), 30, 600)) {
            return $this->json(['ok' => false], 429);
        }
        Cart::setContact($email, mb_substr(trim($req->str('name')), 0, 120), mb_substr(Str::digits($req->str('phone')), 0, 20), $req->bool('accepts_marketing'));
        return $this->json(['ok' => true]);
    }

    /** @return array<string,mixed> */
    private function input(Request $req, bool $requiresShipping): array
    {
        $d = [
            'email' => mb_strtolower(trim($req->str('email'))),
            'name' => preg_replace('/\s+/', ' ', trim($req->str('name'))),
            'phone' => Str::digits($req->str('phone')),
            'cpf' => Str::digits($req->str('cpf')),
            'payment_method' => $req->str('payment_method'),
            'shipping_option' => $req->str('shipping_option'),
            'cep' => Str::digits($req->str('cep')),
            'street' => trim($req->str('street')),
            'number' => trim($req->str('number')),
            'complement' => trim($req->str('complement')),
            'district' => trim($req->str('district')),
            'city' => trim($req->str('city')),
            'uf' => strtoupper(trim($req->str('uf'))),
            'note' => mb_substr(trim($req->str('note')), 0, 500),
            'accepts_marketing' => $req->bool('accepts_marketing'),
        ];
        if (!$requiresShipping) {
            foreach (['shipping_option', 'cep', 'street', 'number', 'complement', 'district', 'city', 'uf'] as $k) {
                $d[$k] = '';
            }
        }
        return $d;
    }

    /** @return array<string,string> */
    private function validate(array $d, bool $requiresShipping): array
    {
        $e = [];
        if (!Validator::email($d['email'])) {
            $e['email'] = 'Informe um e-mail válido.';
        }
        if (mb_strlen($d['name']) < 5 || !str_contains($d['name'], ' ')) {
            $e['name'] = 'Informe nome e sobrenome.';
        } elseif (mb_strlen($d['name']) > 120) {
            $e['name'] = 'Nome muito longo.';
        }
        if (!Validator::phone($d['phone'])) {
            $e['phone'] = 'Informe um celular com DDD.';
        }
        if (Settings::bool('require_cpf') || $d['cpf'] !== '') {
            if (!Validator::cpf($d['cpf'])) {
                $e['cpf'] = 'CPF inválido.';
            }
        }
        if (!array_key_exists($d['payment_method'], Payments::available())) {
            $e['payment_method'] = 'Escolha uma forma de pagamento.';
        }
        if ($requiresShipping) {
            $pickup = $d['shipping_option'] === 'pickup';
            if (!Validator::cep($d['cep'])) {
                $e['cep'] = 'Informe um CEP válido.';
            }
            if (!$pickup) {
                foreach (['street' => 'Informe a rua.', 'number' => 'Informe o número (ou S/N).', 'district' => 'Informe o bairro.', 'city' => 'Informe a cidade.'] as $k => $msg) {
                    if ($d[$k] === '' || mb_strlen($d[$k]) > ($k === 'number' ? 20 : 160)) {
                        $e[$k] = $msg;
                    }
                }
                if (!Validator::uf($d['uf'])) {
                    $e['uf'] = 'Selecione o estado.';
                } elseif (!isset($e['cep']) && ($ufCep = Validator::ufFromCep($d['cep'])) !== null && $ufCep !== $d['uf']) {
                    $e['uf'] = 'O CEP informado é de ' . $ufCep . '. Confira o estado ou o CEP.';
                }
            }
            if ($d['shipping_option'] === '') {
                $e['shipping_option'] = 'Escolha a forma de entrega.';
            }
        }
        return $e;
    }

    private function isPaymentUrl(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ok = str_starts_with($url, 'https://') && (bool) preg_match('/(^|\.)mercadopago\.com(\.br)?$|(^|\.)mercadolivre\.com(\.br)?$/', $host);
        if (!$ok) {
            Logger::warning('URL de pagamento inesperada', ['host' => $host]);
        }
        return $ok;
    }
}
