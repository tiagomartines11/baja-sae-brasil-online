<?php
declare(strict_types=1);

namespace Baja\Evento;

use Baja\Model\Evento;
use Baja\Model\EventoQuery;

/**
 * "Evento de teste", on every page of a test event (BAJAAPP-160), so that
 * nobody takes its results for real ones. Nothing in any other event.
 */
final class TestMark
{
    public const TEXT = 'Evento de teste';

    /** A band for the top of a page, as HTML. Null: the event the address is about. */
    public static function band(?Evento $event = null): string
    {
        return self::isTest($event)
            ? '<div class="evento-de-teste" style="background:#b45309;color:#fff;font:bold 16px/1.4 sans-serif;text-align:center;padding:4px 8px;">' . self::TEXT . ': nada aqui vale.</div>'
            : '';
    }

    /** " (teste)" after an event's name in a list of the judge area. Plain text. */
    public static function suffix(Evento $event): string
    {
        return $event->isTeste() ? ' (teste)' : '';
    }

    private static function isTest(?Evento $event): bool
    {
        try {
            return (bool) ($event ?? EventoQuery::getCurrentEvent())?->isTeste();
        } catch (\Exception) {
            return false; // no database: the page says so itself
        }
    }
}
