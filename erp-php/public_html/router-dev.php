<?php
/**
 * Roteador APENAS para desenvolvimento/testes com o servidor embutido do PHP:
 *   php -S 127.0.0.1:8090 -t public_html public_html/router-dev.php
 * Emula as regras do .htaccess (Apache/LiteSpeed): /api/* -> api.php; data/ e lib/ negados.
 * NAO e usado (nem incluido no zip) em producao.
 */
declare(strict_types=1);

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if (preg_match('#^/(data|lib)(/|$)#', $path) || preg_match('#(^|/)\.#', $path)
    || preg_match('#\.(sqlite|sqlite-journal|sqlite-wal|db|log)$#i', $path) || $path === '/router-dev.php') {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo "Forbidden\n";
    return true;
}
if (preg_match('#^/api(/|$)#', $path)) {
    require __DIR__ . '/api.php';
    return true;
}
if ($path === '/') {
    $index = __DIR__ . '/index.html';
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "script-src 'self' 'unsafe-inline'; frame-ancestors 'none'");
    if (!is_file($index)) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo "index.html nao encontrado\n";
        return true;
    }
    header('Content-Type: text/html; charset=utf-8');
    readfile($index);
    return true;
}
return false; // arquivos estaticos (setup.php e executado normalmente)
