<?php
/**
 * Records that may be the same person: lists them, and carries out what somebody decided.
 * Run it without options for help; see docs/voluntarios.md (BAJAAPP-119).
 * The work is done by Baja\Voluntario\Cli\DuplicatasComando.
 */

use Baja\Voluntario\Cli\DuplicatasComando;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit;
}
$raiz = dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
require $raiz . '/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

$comando = new DuplicatasComando(
    Servicos::daAplicacao(),
    saida: static function (string $texto): void {
        fwrite(STDOUT, $texto);
    },
    pastaDoProjeto: $raiz,
);
exit($comando->rodar(array_slice($argv, 1)));
