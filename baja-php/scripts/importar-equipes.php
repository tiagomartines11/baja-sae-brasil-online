<?php
declare(strict_types=1);

/**
 * Creates the schools, campuses and permanent teams of a list, and links each
 * car to its team (BAJAAPP-13, docs/equipes.md, which explains the columns).
 *
 * The list comes on standard input, so it is never copied into the container.
 * From baja-infra/, first to see what it would do, then to do it:
 *
 *   docker compose exec -T baja-app php scripts/importar-equipes.php < lista.csv
 *   docker compose exec -T baja-app php scripts/importar-equipes.php --apply < lista.csv
 *
 * It writes everything or nothing. Running it twice changes nothing more, and
 * what was changed on the screens since stays as it is.
 *
 * Exit code: 0 done, 1 the list has problems, 2 wrong use.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/config.php';

use Baja\Equipes\Import\Importer;

$options = array_slice($argv, 1);
if (array_diff($options, ['--apply']) !== []) {
    fwrite(STDERR, "The only option is --apply. Without it nothing is written.\n");
    exit(2);
}
if (stream_isatty(STDIN)) {
    fwrite(STDERR, "Give the list on standard input: php scripts/importar-equipes.php < lista.csv\n");
    exit(2);
}
[$isUsable, $text] = Importer::run((string) stream_get_contents(STDIN), $options !== []);
fwrite($isUsable ? STDOUT : STDERR, $text);
exit($isUsable ? 0 : 1);
