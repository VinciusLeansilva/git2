<?php

declare(strict_types=1);

namespace Loja\Core;

/** Cliente HTTP mínimo (cURL) com ponto de injeção para testes. */
final class Http
{
    /** @var (callable(string,string,array,?string):array{status:int,body:string})|null */
    private static $fake = null;

    public static function fake(?callable $handler): void
    {
        self::$fake = $handler;
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string,json:mixed}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        if (self::$fake !== null) {
            $res = (self::$fake)($method, $url, $headers, $body);
            return ['status' => (int) $res['status'], 'body' => (string) $res['body'], 'json' => json_decode((string) $res['body'], true)];
        }
        $ch = curl_init($url);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'LojaAulaViva/1.0',
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            throw new \RuntimeException('Falha de conexão: ' . $err);
        }
        return ['status' => $status, 'body' => (string) $resp, 'json' => json_decode((string) $resp, true)];
    }
}
