<?php

declare(strict_types=1);

namespace Loja\Core;

final class Router
{
    /** @var list<array{method:string,regex:string,handler:array{0:class-string,1:string}|callable,opts:array<string,mixed>}> */
    private array $routes = [];

    /** @param array{0:class-string,1:string}|callable $handler */
    public function get(string $pattern, array|callable $handler, array $opts = []): void
    {
        $this->add('GET', $pattern, $handler, $opts);
    }

    /** @param array{0:class-string,1:string}|callable $handler */
    public function post(string $pattern, array|callable $handler, array $opts = []): void
    {
        $this->add('POST', $pattern, $handler, $opts);
    }

    /** @param array{0:class-string,1:string}|callable $handler */
    public function add(string $method, string $pattern, array|callable $handler, array $opts = []): void
    {
        // Aceita um nível de chaves dentro da regex do parâmetro, ex.: {token:[a-f0-9]{40}}.
        $regex = preg_replace_callback('/\{(\w+)(?::((?:[^{}]|\{[^{}]*\})+))?\}/', static function (array $m): string {
            $re = $m[2] ?? '[^/]+';
            return '(?P<' . $m[1] . '>' . $re . ')';
        }, rtrim($pattern, '/') ?: '/');
        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $regex . '$#u',
            'handler' => $handler,
            'opts' => $opts,
        ];
    }

    /**
     * @return array{status:int,handler?:mixed,params?:array<string,string>,opts?:array<string,mixed>}
     */
    public function match(string $method, string $path): array
    {
        $path = $path === '' ? '/' : $path;
        $methodMismatch = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $m)) {
                continue;
            }
            if ($route['method'] !== $method && !($method === 'HEAD' && $route['method'] === 'GET')) {
                $methodMismatch = true;
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return ['status' => 200, 'handler' => $route['handler'], 'params' => $params, 'opts' => $route['opts']];
        }
        return ['status' => $methodMismatch ? 405 : 404];
    }
}
