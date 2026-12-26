<?php
declare(strict_types=1);

/** Makes this folder's classes loadable, next to the application's own. Changes nothing. */

require_once '/var/www/html/vendor/autoload.php';
spl_autoload_register(static function (string $classe): void {
    $arquivo = __DIR__ . '/' . strtr($classe, ['Robos\\Testes\\' => 'testes/', 'Robos\\' => '']) . '.php';
    if (str_starts_with($classe, 'Robos\\') && is_file($arquivo)) {
        require $arquivo;
    }
});
date_default_timezone_set('America/Sao_Paulo');
