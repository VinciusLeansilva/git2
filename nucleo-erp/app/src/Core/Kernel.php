<?php

declare(strict_types=1);

namespace Erp\Core;

use Erp\Jobs\Scheduler;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Throwable;

/**
 * Ciclo de vida da requisição: sessão, CSRF, autenticação, permissão, empresa ativa e cabeçalhos de segurança.
 *
 * Opções de rota: public (sem login), perm (permissão exigida; string ou lista "qualquer uma"),
 * stateless (sem sessão) e csrf_exempt.
 */
final class Kernel
{
    private static bool $https = false;
    private static ?Router $router = null;

    /** Caminhos acessíveis enquanto o usuário precisa trocar a senha. */
    private const PASSWORD_CHANGE_ALLOWED = ['/conta/senha', '/sair'];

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
        }
        if ($match['status'] === 405) {
            throw new HttpException(405, 'Método não permitido.');
        }
        if ($match['status'] === 404) {
            throw new HttpException(404);
        }
        if ($req->isPost() && empty($opts['csrf_exempt']) && !Csrf::validate($req)) {
            throw new HttpException(419, 'Sua sessão expirou. Recarregue a página e tente novamente.');
        }

        if (empty($opts['public'])) {
            if (!Auth::check()) {
                if ($req->wantsJson()) {
                    throw new HttpException(401, 'Sua sessão terminou. Entre novamente.');
                }
                if ($req->method === 'GET') {
                    Session::set('login_intended', $req->path . ($req->query ? '?' . http_build_query($req->query) : ''));
                }
                return Response::redirect('/login');
            }
            $user = Auth::user();
            if ((int) ($user['deve_trocar_senha'] ?? 0) === 1 && !in_array($req->path, self::PASSWORD_CHANGE_ALLOWED, true)) {
                if ($req->wantsJson()) {
                    throw new HttpException(403, 'Troque sua senha antes de continuar.');
                }
                return Response::redirect('/conta/senha');
            }
            Empresa::boot();
            if (!empty($opts['perm']) && !Auth::canAny((array) $opts['perm'])) {
                throw new HttpException(403, 'Seu perfil não tem permissão para esta ação.');
            }
        }

        $req->params = $match['params'] ?? [];
        $handler = $match['handler'];
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $res = (new $class())->$method($req);
        } else {
            $res = $handler($req);
        }
        if (!$res instanceof Response) {
            $res = Response::html((string) $res);
        }
        if (empty($opts['public']) || !empty($opts['private'])) {
            $res->noCache();
        }
        return $res;
    }

    private static function errorResponse(Throwable $e, Request $req): Response
    {
        // Formulário recusado por regra de negócio: volta à tela com os campos destacados e o que foi digitado.
        if ($req->isPost() && !$req->wantsJson() && !str_starts_with($req->path, '/api/') && session_status() === PHP_SESSION_ACTIVE
            && ($e instanceof ValidationException || ($e instanceof HttpException && in_array($e->status, [403, 404, 409], true)))) {
            $errors = $e instanceof ValidationException && $e->errors ? $e->errors : [];
            if ($errors) {
                Session::flashErrors($errors);
            }
            $post = $req->post;
            unset($post['_csrf'], $post['senha'], $post['senha_atual'], $post['senha_nova'], $post['senha_confirmacao']);
            Session::flashInput($post);
            Session::flash('message', ['type' => 'error', 'text' => $e->getMessage() !== '' ? $e->getMessage() : 'Verifique os campos destacados.']);
            if ($e instanceof \Erp\Domain\OrcamentoExcedido) {
                Session::flash('orcamento_excedido', ['alertas' => $e->alertas, 'payload' => $post]);
            }
            $ref = $req->referer();
            $base = App::url();
            $path = ($ref !== '' && $base !== '' && str_starts_with($ref, $base . '/')) ? substr($ref, strlen($base)) : '/';
            return Response::redirectInternal($path, '/');
        }
        $status = $e instanceof HttpException ? $e->status : 500;
        if ($e instanceof ValidationException) {
            $status = 422;
        }
        if ($status >= 500) {
            App::logException($e, ['path' => $req->path, 'method' => $req->method]);
        }
        $message = match (true) {
            $e instanceof HttpException, $e instanceof ValidationException => $e->getMessage(),
            default => 'Ocorreu um erro inesperado. A equipe técnica foi avisada pelo registro de erros.',
        };
        if ($status === 404) {
            $message = 'Página não encontrada.';
        }
        if ($req->wantsJson() || str_starts_with($req->path, '/api/')) {
            $body = ['ok' => false, 'error' => $message];
            if ($e instanceof ValidationException && $e->errors) {
                $body['errors'] = $e->errors;
            }
            return Response::json($body, $status);
        }
        $debug = App::debug() && !$e instanceof HttpException ? $e->getMessage() . "\n" . $e->getTraceAsString() : '';
        try {
            if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
                Session::start($req->isSecure());
            }
            $html = View::render('errors/error', ['status' => $status, 'message' => $message, 'debug' => $debug, 'title' => 'Erro ' . $status]);
        } catch (Throwable $inner) {
            App::logException($inner, ['while' => 'rendering error page']);
            $html = '<!doctype html><meta charset="utf-8"><title>Erro</title><p style="font-family:sans-serif;padding:2rem">' . e($message) . '</p>';
        }
        return Response::html($html, $status)->noCache();
    }

    private static function securityHeaders(Response $res, Request $req): void
    {
        $nonce = View::nonce();
        $csp = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'strict-dynamic'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self' https://viacep.com.br https://brasilapi.com.br",
            "frame-src 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "object-src 'none'",
        ];
        $res->headers += [
            'Content-Security-Policy' => implode('; ', $csp),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=(), interest-cohort=()',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
        if ($req->isSecure()) {
            $res->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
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
