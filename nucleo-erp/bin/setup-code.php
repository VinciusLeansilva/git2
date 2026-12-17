<?php

declare(strict_types=1);

/**
 * Gera um código de instalação e imprime o hash para o config.php (setup_code_hash).
 * Uso: php bin/setup-code.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$code = strtoupper(implode('-', str_split(bin2hex(random_bytes(8)), 4)));
fwrite(STDOUT, "código de instalação: {$code}\n");
fwrite(STDOUT, "setup_code_hash: " . hash('sha256', $code) . "\n");
