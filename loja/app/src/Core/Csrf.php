<?php

declare(strict_types=1);

namespace Loja\Core;

final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('_csrf');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            Session::set('_csrf', $token);
        }
        return $token;
    }

    public static function validate(Request $req): bool
    {
        $expected = Session::get('_csrf');
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        $given = $req->post['_csrf'] ?? $req->header('X-CSRF-Token');
        return is_string($given) && hash_equals($expected, $given);
    }
}
