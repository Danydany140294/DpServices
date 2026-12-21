<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

// Garde-fou : les tests ne tournent JAMAIS hors APP_ENV=test.
if (($_SERVER['APP_ENV'] ?? null) !== 'test') {
    fwrite(STDERR, "Refus : les tests doivent tourner en APP_ENV=test.\n");
    exit(1);
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}
