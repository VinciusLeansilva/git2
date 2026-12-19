<?php
// Copie para config/config.php (FORA da pasta pública) e preencha. Nunca versione o config.php.
return [
    'app' => [
        'url' => 'https://erp.seudominio.com.br',
        'env' => 'production',            // production | development | testing
        'debug' => false,
        'key' => 'GERE_64_CARACTERES_HEX',   // php -r "echo bin2hex(random_bytes(32));"
        'force_https' => true,
        'trusted_proxy_headers' => [],     // ex.: ['CF-Connecting-IP'] atrás de proxy confiável
    ],
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'nome_do_banco',
        'user' => 'usuario',
        'pass' => 'senha',
    ],
    'mail' => [
        'transport' => '',                // vazio = configuração do sistema; 'log' = grava em storage/logs
        'from' => '',
    ],
    // Opcional: sugestões que já aparecem preenchidas na tela de instalação.
    'instalacao' => [
        'empresa_nome' => '',
        'empresa_cnpj' => '',
        'responsavel' => '',
    ],
    // SHA-256 do código de instalação (tela /instalar), exigido para criar o primeiro administrador.
    'setup_code_hash' => '',
];
