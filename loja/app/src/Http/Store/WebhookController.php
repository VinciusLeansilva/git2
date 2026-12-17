<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\DB;
use Loja\Core\Logger;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Domain\Payments;
use Loja\Payments\MercadoPago;
use Throwable;

/**
 * Notificações do Mercado Pago. A notificação só diz "olhe o pagamento X":
 * o estado é sempre buscado na API do Mercado Pago, então uma notificação falsa não muda nada.
 */
final class WebhookController extends StoreController
{
    public function mercadopago(Request $req): Response
    {
        $body = $req->json();
        $type = (string) ($body['type'] ?? $body['topic'] ?? $req->query('type') ?: $req->query('topic'));
        $dataId = (string) ($body['data']['id'] ?? $req->query('data_id') ?: $req->query('id'));
        if ($type !== 'payment' || !preg_match('/^\d{1,30}$/', $dataId)) {
            return Response::text('ignored');
        }
        if (!Settings::mpConfigured()) {
            return Response::text('disabled');
        }

        $secret = Settings::get('mp_webhook_secret');
        $sigOk = $secret !== '' && MercadoPago::validSignature($req->header('x-signature'), $req->header('x-request-id'), $dataId, $secret);
        if ($secret !== '' && !$sigOk) {
            Logger::warning('Webhook MP com assinatura inválida', ['data_id' => $dataId]);
            return Response::text('invalid signature', 401);
        }

        $key = 'payment:' . $dataId . ':' . substr(hash('sha256', (string) ($body['action'] ?? '') . '|' . ($req->header('x-request-id') ?: $req->rawBody())), 0, 16);
        $existing = DB::one('SELECT id, status FROM webhook_events WHERE provider = ? AND event_key = ?', ['mercadopago', $key]);
        if ($existing && $existing['status'] === 'processed') {
            return Response::text('duplicate');
        }
        $eventId = $existing ? (int) $existing['id'] : DB::insert('webhook_events', [
            'provider' => 'mercadopago',
            'event_key' => $key,
            'payload' => mb_substr($req->rawBody(), 0, 20000),
            'signature_ok' => $sigOk ? 1 : 0,
        ]);

        try {
            $payment = MercadoPago::payment($dataId);
            Payments::applyMpPayment($payment);
            DB::exec("UPDATE webhook_events SET status = 'processed', processed_at = NOW(), error = NULL WHERE id = ?", [$eventId]);
        } catch (Throwable $e) {
            DB::exec("UPDATE webhook_events SET status = 'failed', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 500), $eventId]);
            Logger::error('Falha ao processar webhook MP', ['data_id' => $dataId, 'error' => $e->getMessage()]);
            return Response::text('retry later', 500);
        }
        return Response::text('ok');
    }

    public function ping(Request $req): Response
    {
        return Response::text('ok');
    }
}
