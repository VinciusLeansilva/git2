<?php

declare(strict_types=1);

namespace Loja\Core;

abstract class Controller
{
    /** @param array<string,mixed> $data */
    protected function view(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html(View::render($template, $data), $status);
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    protected function redirect(string $to): Response
    {
        return Response::redirectInternal($to);
    }

    protected function back(Request $req, string $fallback = '/'): Response
    {
        $ref = $req->referer();
        $base = App::url();
        if ($ref !== '' && $base !== '' && str_starts_with($ref, $base . '/')) {
            $path = substr($ref, strlen($base));
            return Response::redirectInternal($path, $fallback);
        }
        return Response::redirectInternal($fallback);
    }

    protected function flash(string $type, string $message): void
    {
        Session::flash('message', ['type' => $type, 'text' => $message]);
    }

    /** @param array<string,string> $errors */
    protected function withErrors(Request $req, array $errors, string $to): Response
    {
        Session::flashErrors($errors);
        Session::flashInput($req->post);
        $this->flash('error', (string) (reset($errors) ?: 'Verifique os campos destacados.'));
        return $this->redirect($to);
    }

    protected function notFound(): never
    {
        throw new HttpException(404);
    }
}
