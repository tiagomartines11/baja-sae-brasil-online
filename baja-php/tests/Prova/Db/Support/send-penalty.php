<?php
/**
 * Adds one penalty in ROL, as the app's API does, and prints the answer.
 * SentTwiceTest starts several at the same instant, each a process with a
 * database connection of its own, as php-fpm would.
 *
 *     php send-penalty.php EVENT USERNAME SEND_ID CAR
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/src/config.php';

[, $event, $user, $id, $car] = $argv;
$prova = Baja\Model\ProvaQuery::create()->filterByEventoId($event)->findOneByProvaId('ROL');
$outcome = (new Baja\Notas\ScoreSaver($prova, $user, $id))->addEntry($car, ['PTS' => '10', 'MOT' => 'Excesso']);
echo $outcome->status . ' ' . $outcome->version;
