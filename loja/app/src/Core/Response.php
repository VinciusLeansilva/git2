<?php

declare(strict_types=1);

namespace Loja\Core;

final class Response
{
    /** @var array<string,string> */
    public array $headers = [];
    /** @var list<array{0:string,1:string,2:array<string,mixed>}> */
    public array $cookies = [];
    /** @var (callable():void)|null */
    public $stream = null;

    public function __construct(public string $body = '', public int $status = 200, array $headers = [])
    {
        $this->headers = ['Content-Type' => 'text/html; charset=UTF-8'] + $headers;
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $r = new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $status
        );
        $r->headers['Content-Type'] = 'application/json; charset=UTF-8';
        $r->headers['Cache-Control'] = 'no-store';
        return $r;
    }

    public static function text(string $text, int $status = 200, string $type = 'text/plain'): self
    {
        $r = new self($text, $status);
        $r->headers['Content-Type'] = $type . '; charset=UTF-8';
        return $r;
    }

    public static function redirect(string $to, int $status = 302): self
    {
        $r = new self('', $status);
        $r->headers['Location'] = $to;
        return $r;
    }

    /** Redireciona apenas para caminhos internos (evita open redirect). */
    public static function redirectInternal(string $to, string $fallback = '/'): self
    {
        $safe = (str_starts_with($to, '/') && !str_starts_with($to, '//') && !str_contains($to, '\\')) ? $to : $fallback;
        return self::redirect($safe);
    }

    public static function notFound(string $html = ''): self
    {
        return new self($html !== '' ? $html : 'Página não encontrada', 404);
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** @param array<string,mixed> $options */
    public function cookie(string $name, string $value, array $options = []): self
    {
        $this->cookies[] = [$name, $value, $options];
        return $this;
    }

    public function noCache(): self
    {
        $this->headers['Cache-Control'] = 'no-store, private';
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
            foreach ($this->cookies as [$name, $value, $options]) {
                setcookie($name, $value, $options + [
                    'path' => '/',
                    'secure' => Kernel::isHttps(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }
        if ($this->stream !== null) {
            ($this->stream)();
            return;
        }
        echo $this->body;
    }
}
