<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\DB;
use Loja\Core\Logger;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\ValidationException;
use Loja\Core\Validator;
use Loja\Domain\Cart;
use Loja\Domain\Downloads;
use Loja\Domain\Notifier;
use Loja\Domain\Orders;
use Loja\Domain\Payments;
use Throwable;

final class OrderController extends StoreController
{
    public function show(Request $req): Response
    {
        $o = $this->order($req);
        $items = Orders::items((int) $o['id']);
        $paid = $o['payment_status'] === 'approved';

        $events = [];
        if ($paid && $o['paid_at'] !== null && strtotime((string) $o['paid_at']) > time() - 86400 * 2) {
            $events[] = $this->event('purchase', (int) $o['total_cents'], array_map(
                fn (array $i): array => $this->gaItem((int) $i['product_id'], (string) $i['name'], (int) $i['unit_price_cents'], (int) $i['quantity'], $i['variant_title'], $i['sku']),
                $items
            ), array_filter([
                'transaction_id' => (string) $o['number'],
                'shipping' => round((int) $o['shipping_cents'] / 100, 2),
                'coupon' => $o['coupon_code'],
            ], static fn ($v): bool => $v !== null && $v !== ''));
        }

        return $this->view('store/order', [
            'o' => $o,
            'items' => $items,
            'downloads' => $paid ? Downloads::forOrder((int) $o['id']) : [],
            'events' => $events,
        ]);
    }

    /** Consulta leve para a página do pedido atualizar sozinha (Pix automático, cartão em análise). */
    public function status(Request $req): Response
    {
        $o = $this->order($req);
        if ($this->isPendingMp($o) && RateLimiter::hit('mpsync:' . $o['id'], 1, 15)) {
            try {
                Payments::syncOrder((int) $o['id']);
                $o = Orders::find((int) $o['id']) ?? $o;
            } catch (Throwable $e) {
                Logger::warning('Falha ao consultar pagamento', ['order' => $o['id'], 'error' => $e->getMessage()]);
            }
        }
        return $this->json([
            'status' => $o['status'],
            'payment_status' => $o['payment_status'],
            'paid' => $o['payment_status'] === 'approved',
            'label' => Orders::statusLabel((string) $o['status']),
        ]);
    }

    /** Volta do Checkout Pro do Mercado Pago. O estado real vem da API, nunca da URL. */
    public function mpReturn(Request $req): Response
    {
        $o = $this->order($req);
        try {
            Payments::syncOrder((int) $o['id']);
            $o = Orders::find((int) $o['id']) ?? $o;
        } catch (Throwable $e) {
            Logger::warning('Falha ao sincronizar retorno MP', ['order' => $o['id'], 'error' => $e->getMessage()]);
        }
        $hint = $req->query('status') ?: $req->query('collection_status');
        if ($o['payment_status'] === 'approved') {
            $this->flash('success', 'Pagamento aprovado! Obrigado pela compra. 🎉');
        } elseif (in_array($o['payment_status'], ['pending', 'in_process'], true) && in_array($hint, ['pending', 'in_process'], true)) {
            $this->flash('success', $o['payment_method'] === 'boleto_mp'
                ? 'Boleto gerado! Assim que for compensado, avisamos por e-mail.'
                : 'Pagamento em análise. Avisaremos por e-mail assim que for aprovado.');
        } elseif (in_array($hint, ['rejected', 'failure', 'null'], true) || $o['payment_status'] === 'rejected') {
            $this->flash('error', 'O pagamento não foi concluído. Você pode tentar novamente abaixo.');
        }
        return $this->redirect('/pedido/' . $o['token']);
    }

    /** Pix manual: o cliente avisa que pagou; a loja confere e confirma no painel. */
    public function saysPaid(Request $req): Response
    {
        $o = $this->order($req);
        if ($o['payment_method'] !== 'pix' || $o['payment_status'] !== 'pending' || $o['status'] !== 'pending') {
            return $this->redirect('/pedido/' . $o['token']);
        }
        if (!RateLimiter::hit('saidpaid:' . $o['id'], 3, 3600)) {
            $this->flash('success', 'Já recebemos seu aviso. Estamos conferindo o pagamento.');
            return $this->redirect('/pedido/' . $o['token']);
        }
        if ($o['customer_says_paid_at'] === null) {
            DB::exec('UPDATE orders SET customer_says_paid_at = NOW() WHERE id = ?', [$o['id']]);
            Orders::event((int) $o['id'], 'customer_says_paid', 'Cliente informou que fez o Pix.', [], 'cliente');
            Notifier::customerSaysPaid($o);
        }
        $this->flash('success', 'Obrigado! Vamos conferir o Pix e confirmar seu pedido em breve. Você receberá um e-mail.');
        return $this->redirect('/pedido/' . $o['token']);
    }

    /** Tenta pagar de novo (mesma forma de pagamento) ou, se o pedido expirou, devolve os itens ao carrinho. */
    public function retryPayment(Request $req): Response
    {
        $o = $this->order($req);
        $back = '/pedido/' . $o['token'];
        if (!RateLimiter::hit('retry:' . $o['id'], 10, 3600)) {
            $this->flash('error', 'Muitas tentativas. Aguarde alguns minutos.');
            return $this->redirect($back);
        }
        if ($o['status'] === 'canceled') {
            return $this->rebuy($o);
        }
        if ($o['payment_status'] === 'approved' || $o['status'] !== 'pending') {
            return $this->redirect($back);
        }
        try {
            switch ($o['payment_method']) {
                case 'pix_mp':
                    $hours = max(1, Settings::int('order_expiration_hours', 24));
                    DB::exec('UPDATE orders SET pix_expires_at = GREATEST(pix_expires_at, NOW() + INTERVAL ? HOUR) WHERE id = ?', [$hours, $o['id']]);
                    Payments::createMpPix(Orders::find((int) $o['id']) ?? $o);
                    $this->flash('success', 'Novo código Pix gerado.');
                    return $this->redirect($back);
                case 'card_mp':
                case 'boleto_mp':
                    $url = Payments::createMpCheckout($o);
                    return Response::redirect($url, 303);
                case 'pix':
                    if (!$o['pix_payload']) {
                        Payments::preparePixManual($o);
                    }
                    return $this->redirect($back);
                case 'whatsapp':
                    return Response::redirect(Payments::whatsappUrl($o), 303);
            }
        } catch (Throwable $e) {
            Logger::error('Falha ao refazer pagamento', ['order' => $o['id'], 'error' => $e->getMessage()]);
            Orders::event((int) $o['id'], 'payment_error', 'Falha ao gerar pagamento: ' . mb_substr($e->getMessage(), 0, 200), [], 'sistema');
        }
        $this->flash('error', 'Não foi possível gerar o pagamento agora. Tente de novo em instantes ou fale com a gente.');
        return $this->redirect($back);
    }

    public function lookupForm(Request $req): Response
    {
        return $this->view('store/lookup');
    }

    public function lookup(Request $req): Response
    {
        $email = mb_strtolower(trim($req->str('email')));
        $number = (int) Str::digits($req->str('number'));
        if (!RateLimiter::hit('lookup:' . $req->ip(), 10, 900)) {
            return $this->withErrors($req, ['number' => 'Muitas tentativas. Aguarde 15 minutos.'], '/meus-pedidos');
        }
        if (!Validator::email($email) || $number <= 0) {
            return $this->withErrors($req, ['number' => 'Informe o e-mail e o número do pedido.'], '/meus-pedidos');
        }
        $token = DB::val('SELECT token FROM orders WHERE number = ? AND email = ?', [$number, $email]);
        if (!$token) {
            return $this->withErrors($req, ['number' => 'Não encontramos um pedido com esses dados. Confira o número no e-mail de confirmação.'], '/meus-pedidos');
        }
        return $this->redirect('/pedido/' . $token);
    }

    public function download(Request $req): Response
    {
        $res = Downloads::consume($req->param('token'));
        if (is_string($res)) {
            return $this->message('Download indisponível', $res, 410, ['Acompanhar meus pedidos', '/meus-pedidos']);
        }
        $path = $res['path'];
        if (!is_file($path) || !is_readable($path)) {
            Logger::error('Arquivo digital ausente', ['file' => basename($path)]);
            return $this->message('Arquivo indisponível', 'Não encontramos o arquivo. Fale com a gente que enviamos rapidinho.', 404);
        }
        $name = $res['name'];
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', Str::ascii($name)) ?: 'arquivo';
        $r = new Response('', 200);
        $r->headers = [
            'Content-Type' => $res['mime'] ?: 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'Content-Length' => (string) filesize($path),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        $r->stream = static function () use ($path): void {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            readfile($path);
        };
        return $r;
    }

    /** @return array<string,mixed> */
    private function order(Request $req): array
    {
        $o = Orders::findByToken($req->param('token'));
        if (!$o) {
            $this->notFound();
        }
        return $o;
    }

    private function isPendingMp(array $o): bool
    {
        return in_array($o['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true)
            && in_array($o['payment_status'], ['pending', 'in_process'], true)
            && $o['status'] === 'pending';
    }

    /** Pedido expirado: coloca os itens disponíveis de volta no carrinho. */
    private function rebuy(array $o): Response
    {
        $added = 0;
        foreach (Orders::items((int) $o['id']) as $i) {
            if (!$i['variant_id']) {
                continue;
            }
            try {
                Cart::add((int) $i['variant_id'], (int) $i['quantity']);
                $added++;
            } catch (ValidationException) {
                // item esgotado ou indisponível: segue com os demais
            }
        }
        if ($added === 0) {
            $this->flash('error', 'Os produtos deste pedido não estão disponíveis no momento.');
            return $this->redirect('/');
        }
        $this->flash('success', 'Colocamos os itens de volta no seu carrinho. É só finalizar!');
        return $this->redirect('/carrinho');
    }
}
