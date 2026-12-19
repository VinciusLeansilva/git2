<?php

declare(strict_types=1);

namespace Loja\Core;

/**
 * Templates PHP simples com layout e seções. Todo dado deve sair com e().
 */
final class View
{
    /** @var array<string,mixed> */
    private static array $shared = [];
    private static ?string $nonce = null;

    /** @var array<string,string> */
    private array $sections = [];
    private ?string $layout = null;
    /** @var array<string,mixed> */
    private array $layoutData = [];
    /** @var list<string> */
    private array $sectionStack = [];

    public static function share(string $key, mixed $value): void
    {
        self::$shared[$key] = $value;
    }

    public static function shared(string $key, mixed $default = null): mixed
    {
        return self::$shared[$key] ?? $default;
    }

    public static function nonce(): string
    {
        if (self::$nonce === null) {
            self::$nonce = base64_encode(random_bytes(18));
        }
        return self::$nonce;
    }

    public static function resetNonce(): void
    {
        self::$nonce = null;
    }

    /** @param array<string,mixed> $data */
    public static function render(string $template, array $data = []): string
    {
        $view = new self();
        $content = $view->renderFile($template, $data);
        while ($view->layout !== null) {
            $layout = $view->layout;
            $view->layout = null;
            $view->sections['content'] ??= $content;
            $content = $view->renderFile($layout, array_merge($data, $view->layoutData));
        }
        return $content;
    }

    /** @param array<string,mixed> $data */
    public function renderFile(string $template, array $data): string
    {
        $file = App::viewPath(str_replace('.', '/', $template) . '.php');
        if (!is_file($file)) {
            throw new \RuntimeException('View não encontrada: ' . $template);
        }
        $data = array_merge(self::$shared, $data);
        ob_start();
        try {
            (function (string $__file, array $__data): void {
                extract($__data, EXTR_SKIP);
                require $__file;
            })->call($this, $file, $data);
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /** @param array<string,mixed> $data */
    public function layout(string $layout, array $data = []): void
    {
        $this->layout = $layout;
        $this->layoutData = $data;
    }

    public function start(string $name): void
    {
        $this->sectionStack[] = $name;
        ob_start();
    }

    public function end(): void
    {
        $name = array_pop($this->sectionStack);
        if ($name === null) {
            throw new \LogicException('end() sem start().');
        }
        $this->sections[$name] = ($this->sections[$name] ?? '') . (string) ob_get_clean();
    }

    public function section(string $name, string $default = ''): string
    {
        return $this->sections[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        return isset($this->sections[$name]) && trim($this->sections[$name]) !== '';
    }

    /** @param array<string,mixed> $data */
    public function partial(string $template, array $data = []): string
    {
        $child = new self();
        return $child->renderFile($template, $data);
    }

    /** @param array<string,mixed> $data */
    public function insert(string $template, array $data = []): void
    {
        echo $this->partial($template, $data);
    }
}
