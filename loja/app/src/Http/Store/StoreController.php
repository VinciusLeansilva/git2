<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\Controller;
use Loja\Core\Response;
use Loja\Core\View;

/** Base dos controladores da vitrine: eventos de marketing (GA4/Meta) e telas simples. */
abstract class StoreController extends Controller
{
    /**
     * Item no formato de e-commerce do GA4 (o JS converte para o Meta Pixel).
     * @return array<string,mixed>
     */
    protected function gaItem(int $productId, string $name, int $priceCents, int $qty = 1, ?string $variant = null, ?string $sku = null): array
    {
        return array_filter([
            'item_id' => $sku ?: 'P' . $productId,
            'item_name' => $name,
            'item_variant' => $variant,
            'price' => round($priceCents / 100, 2),
            'quantity' => $qty,
        ], static fn ($v): bool => $v !== null && $v !== '');
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array{name:string,params:array<string,mixed>}
     */
    protected function event(string $name, int $valueCents, array $items, array $extra = []): array
    {
        return ['name' => $name, 'params' => ['currency' => 'BRL', 'value' => round($valueCents / 100, 2), 'items' => $items] + $extra];
    }

    protected function message(string $title, string $text, int $status = 200, ?array $action = null): Response
    {
        return Response::html(View::render('store/message', ['title' => $title, 'text' => $text, 'action' => $action]), $status);
    }
}
