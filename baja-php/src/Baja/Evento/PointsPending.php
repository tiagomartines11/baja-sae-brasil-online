<?php
declare(strict_types=1);

namespace Baja\Evento;

use Propel\Runtime\Propel;
use RuntimeException;

/**
 * The event was not ended, because points are still being worked out: ending
 * it would keep them outdated for good (Baja\Notas\Recalculations).
 */
final class PointsPending extends RuntimeException
{
    /** @param list<string> $provas their names */
    private function __construct(public readonly array $provas)
    {
        parent::__construct('O evento não foi finalizado: os pontos de ' . implode(', ', $provas) . ' ainda estão sendo calculados. Espere alguns segundos e tente de novo. '
            . 'Se continuar assim, a fórmula da prova pode estar com erro.');
    }

    /**
     * Call it holding the event's row for writing: no save can then be half way.
     *
     * @throws self when there is anything to work out
     */
    public static function refuse(string $eventId): void
    {
        $statement = Propel::getWriteConnection('resultados')->prepare(
            'SELECT p.nome FROM recalculo r JOIN prova p ON p.evento_id = r.evento_id AND p.prova_id = r.prova_id
              WHERE r.evento_id = ? AND r.pedido > r.feito ORDER BY p.nome FOR SHARE'
        );
        $statement->execute([$eventId]);
        $provas = $statement->fetchAll(\PDO::FETCH_COLUMN);
        if ($provas !== []) {
            throw new self(array_map('strval', $provas));
        }
    }
}
