<?php
declare(strict_types=1);

/**
 * Puts the links that organisers wrote in the events' menus (the Almanaque)
 * into the events' pages (BAJAAPP-148, docs/evento.md). To be run once.
 *
 * From baja-infra/, first to see what it would do, then to do it:
 *
 *   docker compose exec baja-app php scripts/importar-links-dos-menus.php
 *   docker compose exec baja-app php scripts/importar-links-dos-menus.php --apply
 *
 * The menus do not change. An event whose page has, or ever had, a link is left
 * alone, so running it twice does nothing more. Links to our own pages (the
 * queues, the clock) are not links of the event, and one that is not https://
 * has to be put in by hand: both are listed as "skipped".
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/config.php';

use Baja\EventLinks\LinkStore;
use Baja\EventLinks\MenuLinks;
use Baja\Model\EventoQuery;

$options = array_slice($argv, 1);
if (array_diff($options, ['--apply']) !== []) {
    fwrite(STDERR, "The only option is --apply. Without it nothing is written.\n");
    exit(2);
}
$apply = $options !== [];
echo $apply ? "Importing.\n" : "Trial: nothing is written. Use --apply to import.\n";

$imported = 0;
foreach (EventoQuery::create()->orderByEventoId()->find() as $event) {
    $eventId = (string) $event->getEventoId();
    ['links' => $links, 'skipped' => $skipped] = MenuLinks::in($event->getMenu());
    foreach ($skipped as $link) {
        echo "$eventId  skipped   \"{$link['name']}\"  {$link['address']}  ({$link['why']})\n";
    }
    if ($links === []) {
        continue;
    }
    if ($apply ? !LinkStore::import($eventId, $links, 'importação dos menus') : LinkStore::wasEverUsed($eventId)) {
        echo "$eventId  left alone: its page already has, or had, links\n";
        continue;
    }
    foreach ($links as $link) {
        echo "$eventId  " . ($apply ? 'imported' : 'to import') . "  {$link->section->value}: \"{$link->name}\"  {$link->address}\n";
        $imported++;
    }
}
echo $apply ? "$imported links imported.\n" : "$imported links to import.\n";
