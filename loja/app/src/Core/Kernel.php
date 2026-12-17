<?php

declare(strict_types=1);

namespace Loja\Core;

use Loja\Domain\Auth;
use Loja\Jobs\Scheduler;
use Throwable;

/**
 * Ciclo de vida da requisição web: sessão, CSRF, modo da loja, rota, cabeçalhos de segurança.
 */
final class Kernel
{
    private static bool $https = false;
    private static ?Router $router = null;

    public static function isHttps(): bool
    {
        return self::$https;
    }

    public static function router(): Router
    {
        if (self::$router === null) {
            $router = new Router();
            (require App::appPath('routes.php'))($router);
            self::$router = $router;
        }
        return self::$router;
    }

    public static function handleWeb(): void
    {
        $req = Request::fromGlobals();
        $res = self::handle($req);
        Session::close();
        $res->send();
        self::afterResponse();
    }

    public static function handle(Request $req): Response
    {
        self::$https = $req->isSecure();
        View::resetNonce();
        try {
            $res = self::dispatch($req);
        } catch (Throwable $e) {
            $res = self::errorResponse($e, $req);
        }
        self::securityHeaders($res, $req);
        return $res;
    }

    private static function dispatch(Request $req): Response
    {
        if (App::config('app.force_https', false) && !$req->isSecure() && PHP_SAPI !== 'cli') {
            return Response::redirect(App::url((string) ($req->server['REQUEST_URI'] ?? '/')), 301);
        }

        $match = self::router()->match($req->method, $req->path);
        if ($match['status'] === 404 && $req->path !== '/' && str_ends_with((string) parse_url((string) ($req->server['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/')) {
            $qs = (string) parse_url((string) ($req->server['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
            $r = Response::redirectInternal($req->path . ($qs !== '' ? '?' . $qs : ''));
            $r->status = 301;
            return $r;
        }
        $opts = $match['opts'] ?? [];

        if (empty($opts['stateless'])) {
            Session::start($req->isSecure());
            if ($req->method === 'GET' && empty($opts['admin'])) {
                self::captureUtm($req);
            }
        }

        if ($match['status'] === 405) {
            throw new HttpException(405, 'Método não permitido.');
        }
        if ($match['status'] === 404) {
            if (!self::storeOpenFor($req) && !str_starts_with($req->path, '/admin')) {
                return self::prelaunchResponse($req);
            }
            throw new HttpException(404);
        }

        if ($req->isPost() && empty($opts['csrf_exempt']) && !Csrf::validate($req)) {
            throw new HttpException(419, 'Sua sessão expirou. Recarregue a página e tente novamente.');
        }

        if (!empty($opts['admin'])) {
            if (!Auth::check()) {
                if ($req->wantsJson()) {
                    throw new HttpException(401, 'Faça login novamente.');
                }
                Session::set('admin_intended', $req->method === 'GET' ? $req->path : '/admin');
                return Response::redirect('/admin/login');
            }
            if (!empty($opts['role']) && !Auth::can((string) $opts['role'])) {
                throw new HttpException(403, 'Você não tem permissão para esta área.');
            }
        } elseif (empty($opts['always']) && !self::storeOpenFor($req)) {
            return self::prelaunchResponse($req);
        }

        $req->params = $match['params'] ?? [];
        $handler = $match['handler'];
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $controller = new $class();
            $res = $controller->$method($req);
        } else {
            $res = $handler($req);
        }
        if (!$res instanceof Response) {
            $res = Response::html((string) $res);
        }
        if (!empty($opts['admin']) || !empty($opts['private'])) {
            $res->noCache();
        }
        return $res;
    }

    /** Guarda a origem da visita (UTM, gclid, fbclid) por 30 dias para atribuir vendas às campanhas. */
    private static function captureUtm(Request $req): void
    {
        $keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid'];
        $found = [];
        foreach ($keys as $k) {
            $v = $req->query($k);
            if ($v !== '') {
                $found[$k] = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $v), 0, 100);
            }
        }
        if (!$found) {
            return;
        }
        $value = mb_substr(http_build_query($found), 0, 500);
        $_COOKIE['loja_utm'] = $value;
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie('loja_utm', $value, ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => self::isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
        }
    }

    /** Loja aberta ao público, ou administrador logado navegando em modo de pré-visualização. */
    public static function storeOpenFor(Request $req): bool
    {
        if (Settings::isLive()) {
            return true;
        }
        return Auth::check();
    }

    private static function prelaunchResponse(Request $req): Response
    {
        if ($req->isPost() || $req->wantsJson()) {
            return Response::json(['ok' => false, 'error' => 'A loja ainda não está aberta.'], 503);
        }
        $res = Response::html(View::render('store/prelaunch', []), 200);
        $res->header('X-Robots-Tag', 'noindex');
        $res->noCache();
        return $res;
    }

    private static function errorResponse(Throwable $e, Request $req): Response
    {
        $status = $e instanceof HttpException ? $e->status : 500;
        if ($status >= 500) {
            App::logException($e, ['path' => $req->path, 'method' => $req->method]);
        }
        $message = $e instanceof HttpException ? $e->getMessage() : 'Ocorreu um erro inesperado. Tente novamente em instantes.';
        if ($status === 404) {
            $message = 'Página não encontrada.';
        }
        if ($req->wantsJson() || str_starts_with($req->path, '/api/') || str_starts_with($req->path, '/webhooks/')) {
            return Response::json(['ok' => false, 'error' => $message], $status);
        }
        $debug = App::debug() && !$e instanceof HttpException ? $e->getMessage() . "\n" . $e->getTraceAsString() : '';
        try {
            if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
                Session::start($req->isSecure());
            }
            $template = str_starts_with($req->path, '/admin') ? 'admin/error' : 'store/error';
            $html = View::render($template, ['status' => $status, 'message' => $message, 'debug' => $debug]);
        } catch (Throwable $inner) {
            App::logException($inner, ['while' => 'rendering error page']);
            $html = '<!doctype html><meta charset="utf-8"><title>Erro</title><p style="font-family:sans-serif;padding:2rem">' . e($message) . '</p>';
        }
        return Response::html($html, $status)->noCache();
    }

    private static function securityHeaders(Response $res, Request $req): void
    {
        $nonce = View::nonce();
        $isAdmin = str_starts_with($req->path, '/admin');
        $csp = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'strict-dynamic' https: 'unsafe-inline'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: https:",
            "font-src 'self' data:",
            "connect-src 'self' https://viacep.com.br https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com https://*.facebook.com https://*.facebook.net",
            "frame-src https://www.youtube-nocookie.com https://www.youtube.com https://player.vimeo.com https://www.facebook.com https://*.doubleclick.net",
            "form-action 'self' https://*.mercadopago.com.br https://*.mercadopago.com https://wa.me https://api.whatsapp.com",
            "frame-ancestors " . ($isAdmin ? "'none'" : "'self'"),
            "base-uri 'self'",
            "object-src 'none'",
        ];
        $res->headers += [
            'Content-Security-Policy' => implode('; ', $csp),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), interest-cohort=()',
            'X-Frame-Options' => $isAdmin ? 'DENY' : 'SAMEORIGIN',
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
        ];
        if ($req->isSecure()) {
            $res->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        if ($isAdmin) {
            $res->headers['X-Robots-Tag'] = 'noindex, nofollow';
        }
    }

    private static function afterResponse(): void
    {
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            return;
        }
        ignore_user_abort(true);
        try {
            if (Mailer::$pendingThisRequest) {
                Mailer::processQueue(10);
            }
            Scheduler::maybeRunLazy();
        } catch (Throwable $e) {
            App::logException($e, ['while' => 'afterResponse']);
        }
    }
}
