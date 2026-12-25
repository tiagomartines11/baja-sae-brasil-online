<?php
/**
 * Erases one person, and says what to add to the erasure log.
 * Run it without options for help; see docs/voluntarios.md (BAJAAPP-119).
 * The work is done by Baja\Voluntario\Cli\ExcluirPessoaComando.
 */

use Baja\Voluntario\Cli\ExcluirPessoaComando;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit;
}
$raiz = dirname(__DIR__);
require $raiz . '/vendor/autoload.php';
require $raiz . '/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

$comando = new ExcluirPessoaComando(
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
