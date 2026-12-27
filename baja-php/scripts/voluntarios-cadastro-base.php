<?php
/**
 * Loads a program's volunteer lists, forms, e-mails, campaigns and rounds from a JSON file.
 * Run it without options for help; see docs/voluntarios.md (BAJAAPP-119).
 * The work is done by Baja\Voluntario\Cli\CadastroBaseComando.
 */

use Baja\Voluntario\Cli\CadastroBaseComando;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit;
}
$raiz = dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
require $raiz . '/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

$comando = new CadastroBaseComando(
    Servicos::daAplicacao(),
    saida: static function (string $texto): void {
        fwrite(STDOUT, $texto);
    },
);
exit($comando->rodar(array_slice($argv, 1)));
