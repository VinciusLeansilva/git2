<?php

declare(strict_types=1);

define('APP_DIR', __DIR__);
define('ROOT_DIR', dirname(__DIR__));

require APP_DIR . '/vendor/autoload.php';

Loja\Core\App::boot();
