<?php
declare(strict_types=1);

namespace Baja\Evento;

use RuntimeException;

/**
 * Something tried to change an event that has ended (EventLock). Nothing was
 * stored. The message is for the person who tried.
 */
final class EventLocked extends RuntimeException
{
    public const MESSAGE = 'Este evento terminou: nada mais pode ser alterado nele. Para corrigir alguma coisa, peça a quem administra o evento para reabri-lo.';
    /** The same, for a program (the phones, the spreadsheet, the app). */
    public const CODE = 'evento_finalizado';

    public function __construct(public readonly string $eventId)
    {
        parent::__construct(self::MESSAGE);
    }

    /** The one inside $error, if any: Propel wraps what stops a save. */
    public static function in(\Throwable $error): ?self
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return $e;
            }
        }
        return null;
    }
}
