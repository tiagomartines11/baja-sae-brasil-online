<?php
declare(strict_types=1);

// One person of HR who presses a button, seen from the server: a PHP process with a connection of its own (AcoesSimultaneasTest).
// Arguments: the instant to press it, and the user. The standard input says what: [service, function, arguments], where "@" is the user.
// Prints "ok", or why it was refused.
use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Tests\Support\FixedClock;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Voluntario\Servicos;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

WritableTestDatabase::whyUnavailable();
$s = new Servicos(new Banco(WritableTestDatabase::propel()), new FixedClock('2099-01-10 10:00:00'));
[$servico, $funcao, $argumentos] = json_decode((string) file_get_contents('php://stdin'), true, 32, JSON_THROW_ON_ERROR);
$usuario = UserQuery::create()->findPk((int) $argv[2]);
$argumentos = array_map(static fn(mixed $a) => $a === '@' ? $usuario : $a, $argumentos);
while (microtime(true) < (float) $argv[1]) {
    usleep(200);
}
try {
    $s->$servico->$funcao(...$argumentos);
    echo 'ok';
} catch (Recusado $e) {
    echo $e->motivo;
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage();
}
