<?php
declare(strict_types=1);

/**
 * The part of email-worker-test.sh that needs the database and the mailbox
 * of the test stack.
 *
 *     php email-worker-check.php ready       does this stack have the text that is sent? (exit code)
 *     php email-worker-check.php empty       forgets the queue and every e-mail
 *     php email-worker-check.php queue 60    one e-mail for each of 60 new made-up people
 *     php email-worker-check.php count       how it went, as shell variables:
 *
 *     WAITING=0 SENT=59 UNSURE=1 OTHER=0 ARRIVED=60 TWICE=0
 *
 * The first four are what our queue says; the last two, what is in the
 * mailbox (Mailpit): how many e-mails, and how many people have two.
 */

use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli' || getenv('BAJA_APP_STACK') !== '1') {
    fwrite(STDERR, "Only for the test stack (stack.sh).\n");
    exit(2);
}
require '/var/www/html/vendor/autoload.php';
require '/var/www/html/src/config.php';
date_default_timezone_set('America/Sao_Paulo');

const MAILBOX = 'http://mailpit:8025/api/v1/messages';
const PROGRAM = 'BAJA';

$s = Servicos::daAplicacao();
switch ($argv[1] ?? '') {
    case 'ready':
        exit($s->banco->valor('SELECT 1 FROM voluntario_email_modelo WHERE codigo = ? AND programa_id = ? LIMIT 1', [Modelos::CONTA_LIGADA, PROGRAM]) === null ? 1 : 0);
    case 'empty':
        $s->banco->executar('DELETE FROM voluntario_email');
        file_get_contents(MAILBOX, false, stream_context_create(['http' => ['method' => 'DELETE']]));
        break;
    case 'queue':
        for ($i = 0; $i < (int) $argv[2]; $i++) {
            $code = bin2hex(random_bytes(6));
            $person = $s->pessoas->criar(['nome' => 'Pessoa Inventada'], 'manual');
            $s->pessoas->adicionarEmail($person, "servico-$code@exemplo.invalid");
            $s->fila->colocar("servico:$code", Modelos::CONTA_LIGADA, PROGRAM, $person);
        }
        break;
    case 'count':
        $queue = $s->fila->contagem();
        $people = array_count_values(array_map(static fn(array $m): string => $m['To'][0]['Address'], json_decode((string) file_get_contents(MAILBOX . '?limit=1000'), true, 32, JSON_THROW_ON_ERROR)['messages']));
        printf(
            "WAITING=%d SENT=%d UNSURE=%d OTHER=%d ARRIVED=%d TWICE=%d\n",
            $queue['pendente'] + $queue['enviando'], $queue['enviado'], $queue['incerto'], $queue['falhou'] + $queue['bloqueado'] + $queue['cancelado'],
            array_sum($people), count(array_filter($people, static fn(int $n): bool => $n > 1))
        );
        break;
    default:
        exit("ready, empty, queue or count\n");
}
