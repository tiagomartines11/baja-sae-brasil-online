<?php
/**
 * Takes a forum account off a record that is not of whoever uses the account.
 * Run it without options for help; see docs/voluntarios.md (BAJAAPP-162).
 * The work is done by Baja\Voluntario\Cli\SoltarContaComando.
 */

use Baja\Voluntario\Cli\SoltarContaComando;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit;
}
$raiz = dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
require $raiz . '/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

$comando = new SoltarContaComando(
    Servicos::daAplicacao(),
    saida: static function (string $texto): void {
        fwrite(STDOUT, $texto);
    },
    perguntar: static function (string $pergunta): string {
        fwrite(STDERR, $pergunta);
        return (string) fgets(STDIN);
    },
);
exit($comando->rodar(array_slice($argv, 1)));
