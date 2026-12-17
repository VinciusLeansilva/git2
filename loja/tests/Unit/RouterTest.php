<?php

declare(strict_types=1);

namespace Loja\Tests\Unit;

use Loja\Core\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $r = new Router();
        $r->get('/', ['H', 'index']);
        $r->get('/produto/{slug}', ['P', 'show']);
        $r->get('/pedido/{token:[a-f0-9]{40}}', ['O', 'show']);
        $r->post('/pedido/{token:[a-f0-9]{40}}/pagar', ['O', 'pay']);
        $r->get('/admin/pedidos/{id:\d+}', ['A', 'show']);
        return $r;
    }

    public function testMatchesParamsWithQuantifierBraces(): void
    {
        $token = str_repeat('a1', 20);
        $m = $this->router()->match('GET', '/pedido/' . $token);
        $this->assertSame(200, $m['status']);
        $this->assertSame(['O', 'show'], $m['handler']);
        $this->assertSame($token, $m['params']['token']);

        $this->assertSame(200, $this->router()->match('POST', '/pedido/' . $token . '/pagar')['status']);
        $this->assertSame(404, $this->router()->match('GET', '/pedido/' . str_repeat('a', 39))['status']);
        $this->assertSame(404, $this->router()->match('GET', '/pedido/' . str_repeat('A', 40))['status']);
    }

    public function testSimpleAndNumericParams(): void
    {
        $r = $this->router();
        $this->assertSame('caderno-x', $r->match('GET', '/produto/caderno-x')['params']['slug']);
        $this->assertSame('12', $r->match('GET', '/admin/pedidos/12')['params']['id']);
        $this->assertSame(404, $r->match('GET', '/admin/pedidos/abc')['status']);
        $this->assertSame(404, $r->match('GET', '/produto/a/b')['status']);
    }

    public function testMethodMismatchIs405AndHeadFallsBackToGet(): void
    {
        $r = $this->router();
        $this->assertSame(405, $r->match('POST', '/')['status']);
        $this->assertSame(200, $r->match('HEAD', '/')['status']);
    }
}
