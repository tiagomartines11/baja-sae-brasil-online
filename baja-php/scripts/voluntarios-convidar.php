<?php
/**
 * Invites past volunteers to an open campaign.
 * Run it without options for help; see docs/voluntarios.md (BAJAAPP-119).
 * The work is done by Baja\Voluntario\Cli\ConvidarComando.
 */

use Baja\Voluntario\Cli\ConvidarComando;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit;
}
$raiz = dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
require $raiz . '/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

$comando = new ConvidarComando(
    Servicos::daAplicacao(),
    saida: static function (string $texto): void {
        fwrite(STDOUT, $texto);
    },
);
exit($comando->rodar(array_slice($argv, 1)));
