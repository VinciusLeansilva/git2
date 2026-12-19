<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\ValidationException;
use Loja\Domain\Orders;
use Loja\Domain\Reviews;

final class ReviewController extends StoreController
{
    public function form(Request $req): Response
    {
        $order = $this->order($req);
        if ($order['payment_status'] !== 'approved') {
            return $this->message('Avaliação indisponível', 'Você poderá avaliar os produtos assim que o pagamento do pedido for confirmado.', 200, ['Ver pedido', '/pedido/' . $order['token']]);
        }
        return $this->view('store/review', ['order' => $order, 'items' => Reviews::pendingForOrder($order)]);
    }

    public function submit(Request $req): Response
    {
        $order = $this->order($req);
        $to = '/avaliar/' . $order['token'];
        if (!RateLimiter::hit('review:' . $order['id'], 20, 3600)) {
            $this->flash('error', 'Muitas tentativas. Tente de novo mais tarde.');
            return $this->redirect($to);
        }
        try {
            Reviews::submit(
                $order,
                $req->int('product_id'),
                $req->int('rating'),
                mb_substr(trim($req->str('title')), 0, 120),
                mb_substr(trim($req->str('body')), 0, 3000),
                mb_substr(trim($req->str('display_name')), 0, 60)
            );
        } catch (ValidationException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect($to);
        }
        $this->flash('success', 'Obrigado pela avaliação! Ela aparecerá na loja após a moderação.');
        return $this->redirect($to);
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
}
