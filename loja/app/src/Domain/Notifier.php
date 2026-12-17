<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\App;
use Loja\Core\Logger;
use Loja\Core\Mailer;
use Loja\Core\Settings;
use Loja\Core\Validator;
use Throwable;

/** E-mails transacionais ao cliente e avisos à loja. */
final class Notifier
{
    /** @param array<string,mixed>|null $order */
    private static function data(?array $order): array
    {
        return [
            'order' => $order,
            'items' => $order ? Orders::items((int) $order['id']) : [],
            'orderUrl' => $order ? App::url('/pedido/' . $order['token']) : App::url(),
        ];
    }

    private static function adminEmail(): string
    {
        $e = Settings::get('admin_notify_email') ?: Settings::get('store_email');
        return Validator::email($e) ? $e : '';
    }

    private static function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Logger::error('Falha ao preparar e-mail', ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string,mixed> $order */
    public static function orderCreated(array $order, bool $notifyAdmin = true): void
    {
        self::safe(static function () use ($order, $notifyAdmin): void {
            if ($order['payment_status'] === 'approved') {
                return;
            }
            Mailer::template('order_created', self::data($order), (string) $order['email'], (string) $order['name'],
                'Recebemos seu pedido #' . $order['number'] . ' — ' . Settings::storeName());
            if ($notifyAdmin && ($admin = self::adminEmail())) {
                Mailer::template('admin_order', self::data($order) + ['headline' => 'Novo pedido aguardando pagamento'], $admin, null,
                    'Novo pedido #' . $order['number'] . ' (' . money((int) $order['total_cents']) . ')', 'admin_new_order');
            }
        });
    }

    /** @param array<string,mixed>|null $order */
    public static function orderPaid(?array $order, bool $notifyAdmin = true): void
    {
        if (!$order) {
            return;
        }
        self::safe(static function () use ($order, $notifyAdmin): void {
            Mailer::template('order_paid', self::data($order) + ['downloads' => Downloads::forOrder((int) $order['id'])], (string) $order['email'], (string) $order['name'],
                'Pagamento aprovado! Pedido #' . $order['number']);
            if ($notifyAdmin && ($admin = self::adminEmail())) {
                Mailer::template('admin_order', self::data($order) + ['headline' => 'Pedido pago — prepare o envio'], $admin, null,
                    '💰 Pedido #' . $order['number'] . ' pago (' . money((int) $order['total_cents']) . ')', 'admin_paid');
            }
        });
    }

    /** @param array<string,mixed>|null $order */
    public static function orderShipped(?array $order): void
    {
        if ($order) {
            self::safe(static fn () => Mailer::template('order_shipped', self::data($order), (string) $order['email'], (string) $order['name'],
                'Seu pedido #' . $order['number'] . ' foi enviado'));
        }
    }

    /** @param array<string,mixed>|null $order */
    public static function orderDelivered(?array $order): void
    {
        if ($order) {
            self::safe(static fn () => Mailer::template('order_delivered', self::data($order), (string) $order['email'], (string) $order['name'],
                'Pedido #' . $order['number'] . ' entregue'));
        }
    }

    /** @param array<string,mixed>|null $order */
    public static function orderCanceled(?array $order): void
    {
        if ($order) {
            self::safe(static fn () => Mailer::template('order_canceled', self::data($order), (string) $order['email'], (string) $order['name'],
                'Pedido #' . $order['number'] . ' cancelado'));
        }
    }

    /** @param array<string,mixed>|null $order */
    public static function orderRefunded(?array $order): void
    {
        if ($order) {
            self::safe(static fn () => Mailer::template('order_refunded', self::data($order), (string) $order['email'], (string) $order['name'],
                'Reembolso do pedido #' . $order['number']));
        }
    }

    /** @param array<string,mixed> $order */
    public static function customerSaysPaid(array $order): void
    {
        self::safe(static function () use ($order): void {
            if ($admin = self::adminEmail()) {
                Mailer::template('admin_order', self::data($order) + ['headline' => 'Cliente informou que pagou via Pix — confira sua conta'], $admin, null,
                    'Confirme o Pix do pedido #' . $order['number'], 'admin_says_paid');
            }
        });
    }
}
