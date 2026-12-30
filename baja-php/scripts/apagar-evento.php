<?php
declare(strict_types=1);

/**
 * Deletes an event with everything in it, a real one too (BAJAAPP-160,
 * docs/evento.md). There is no way back but a backup. A test event is deleted
 * on its own page.
 *
 * From baja-infra/, first to see what would go, then to do it:
 *
 *   docker compose exec baja-app php scripts/apagar-evento.php 24ZZ
 *   docker compose exec baja-app php scripts/apagar-evento.php --apply --user=NAME 24ZZ
 *
 * NAME is the user name of who decided it, for the audit of the roles, which
 * end with the event. It then asks for the code once more.
 *
 * Exit code: 0 done, 1 refused or not confirmed, 2 wrong use.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/config.php';

use Baja\Evento\EventDeletion;
use Baja\Model\EventoQuery;
use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;

$apply = false;
$user = null;
$codes = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--apply') {
        $apply = true;
    } elseif (str_starts_with($argument, '--user=')) {
        $user = substr($argument, 7);
    } else {
        $codes[] = $argument;
    }
}
if (count($codes) !== 1 || str_starts_with($codes[0], '-') || ($apply && (string) $user === '')) {
    fwrite(STDERR, "Usage: php scripts/apagar-evento.php [--apply --user=NAME] CODE\n");
    exit(2);
}
$event = EventoQuery::create()->findPk($codes[0]);
if ($event === null || $event->getEventoId() !== $codes[0]) {
    fwrite(STDERR, "There is no event {$codes[0]}.\n");
    exit(1);
}
$author = $apply ? UserQuery::create()->findOneByUsername($user) : null;
if ($apply && $author === null) {
    fwrite(STDERR, "There is no user $user.\n");
    exit(1);
}

echo "{$codes[0]}  {$event->getTitulo()}" . ($event->getFinalizado() ? ', finished' : ', not finished') . ($event->isTeste() ? ', a test event' : '') . "\nWhat goes with it:\n";
foreach (EventDeletion::contents($codes[0]) as $table => $rows) {
    echo str_pad((string) $rows, 10, ' ', STR_PAD_LEFT) . "  $table\n";
}
if (!$apply) {
    echo "Trial: nothing is deleted. Use --apply to delete.\n";
    exit(0);
}
fwrite(STDERR, 'There is no way back. Type the code of the event to delete it: ');
if (trim((string) fgets(STDIN)) !== $codes[0]) {
    fwrite(STDERR, "\nNot the same code: nothing was deleted.\n");
    exit(1);
}
try {
    EventDeletion::ofAny($event, (int) $author->getUserId());
} catch (Recusado $refused) {
    fwrite(STDERR, "\nNothing was deleted. {$refused->getMessage()}\n");
    exit(1);
}
echo "\nDeleted.\n";
