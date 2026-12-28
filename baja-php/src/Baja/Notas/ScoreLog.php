<?php
declare(strict_types=1);

namespace Baja\Notas;

use Propel\Runtime\Propel;

/**
 * The lines about scores in the application's log, shown on
 * juiz/prova_log.php. "pagina" is EVENT_PROVA; "dados" is JSON.
 */
final class ScoreLog
{
    /** The key that marks a line about a save that was REFUSED. */
    public const REFUSED = 'RECUSADA';

    /** @param array<string, mixed>|object $data */
    public static function write(string $user, string $eventId, string $provaId, ?int $car, array|object $data): void
    {
        Propel::getWriteConnection('resultados')
            ->prepare('INSERT INTO log (user, pagina, equipe, dados) VALUES (?, ?, ?, ?)')
            ->execute([$user, $eventId . '_' . $provaId, $car, json_encode($data)]);
    }
}
