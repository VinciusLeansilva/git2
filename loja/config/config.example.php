<?php
// Copie para config/config.php (fora da pasta pública) e preencha. Nunca versione o config.php.
return [
    'app' => [
        'url' => 'https://loja.seudominio.com.br',
        'env' => 'production',          // production | development | testing
        'debug' => false,
        'key' => 'GERE_64_CARACTERES_HEX', // php -r "echo bin2hex(random_bytes(32));"
        'force_https' => true,
        'trusted_proxy_headers' => [],   // ex.: ['CF-Connecting-IP'] se usar Cloudflare
    ],
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'nome_do_banco',
        'user' => 'usuario',
        'pass' => 'senha',
    ],
    'mail' => [
        'transport' => '',              // vazio = usa a configuração do painel; 'log' = só grava em storage/logs
        'from' => '',
    ],
    // Hash SHA-256 do código de configuração inicial do painel (/admin/setup).
    'setup_code_hash' => '',
];
