<?php
/**
 * Deletes volunteer data that passed its retention period. Meant for cron.
 * Without --gravar it only simulates; see docs/voluntarios.md (BAJAAPP-119).
 * The work is done by Baja\Voluntario\Cli\RetencaoComando.
 */

use Baja\Voluntario\Cli\RetencaoComando;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit;
}
$raiz = dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
require $raiz . '/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

$comando = new RetencaoComando(
    Servicos::daAplicacao(),
    saida: static function (string $texto): void {
        fwrite(STDOUT, $texto);
    },
);
exit($comando->rodar(array_slice($argv, 1)));
