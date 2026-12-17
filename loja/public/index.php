<?php

declare(strict_types=1);

foreach ([dirname(__DIR__) . '/app/bootstrap.php', __DIR__ . '/app/bootstrap.php'] as $bootstrap) {
    if (is_file($bootstrap)) {
        try {
            require $bootstrap;
        } catch (Throwable $e) {
            error_log('[loja] bootstrap: ' . $e->getMessage());
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
            header('Retry-After: 120');
            echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Voltamos já</title>'
                . '<div style="font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1.5rem;color:#0f172a">'
                . '<h1 style="font-size:1.5rem">Estamos em manutenção</h1><p style="color:#475569">A loja volta em alguns minutos. Obrigado pela paciência!</p></div>';
            exit;
        }
        Loja\Core\Kernel::handleWeb();
        return;
    }
}
http_response_code(503);
echo 'Aplicação indisponível.';
