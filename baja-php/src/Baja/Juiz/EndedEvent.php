<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Evento\EventLock;
use Baja\Evento\EventLocked;
use Baja\Model\EventoQuery;
use Baja\Site\Html;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The judge area's pages in an event that has ended (Baja\Evento\EventLock):
 * they can still be read, and they save nothing.
 *
 * The classes that store refuse by themselves, one row at a time. These
 * refuse BEFORE a page does anything, so that nothing made of many steps
 * stops half way, and the person reads why instead of an error.
 */
final class EndedEvent
{
    /**
     * Buttons that save or delete, on pages where every form does. Not "form
     * input": a form that begins inside a table is empty for the browser, and
     * its buttons are not in it.
     */
    private const BUTTONS = 'input[type=submit], button[type=submit], #deleteBtn, .cria-no-evento';

    /** Of the event the page is about. */
    public static function isCurrent(): bool
    {
        $event = EventoQuery::getCurrentEvent();
        return $event !== null && EventLock::isLocked((string) $event->getEventoId());
    }

    /** In a page that saves: answers and ends the request when $isSaving and the event has ended. */
    public static function refuse(bool $isSaving): void
    {
        if ($isSaving && self::isCurrent()) {
            self::answer();
        }
    }

    /**
     * The same, for a change of several rows: opens a transaction in which the
     * event cannot end. Whoever calls it commits.
     */
    public static function begin(): ConnectionInterface
    {
        $connection = Propel::getWriteConnection('resultados');
        $connection->beginTransaction();
        try {
            EventLock::hold((string) EventoQuery::getCurrentEvent()->getEventoId());
        } catch (EventLocked) {
            $connection->rollBack();
            self::answer();
        }
        return $connection;
    }

    /** For Template::printHeader(); '' while the event goes on. */
    public static function notice(): string
    {
        return !self::isCurrent() ? ''
            : '<p id="evento-terminou" role="status" style="max-width: 1000px; box-sizing: border-box; margin: 8px auto; padding: 10px; border: 2px solid #b8860b; background: #fff8dc; color: #000; font: bold 14px/20px Arial, sans-serif;">'
                . Html::e(EventLocked::MESSAGE) . '</p>';
    }

    /** After the header of a page whose forms all save: takes the buttons away, and leaves all there is to read. */
    public static function hideButtons(): string
    {
        // With CSS, since the pages' own scripts enable and show some of them again.
        return self::isCurrent() ? '<style>' . self::BUTTONS . ' { display: none !important; }</style>' : '';
    }

    private static function answer(): never
    {
        http_response_code(409);
        Template::printHeader('Evento terminado', false);
        echo '<p style="max-width: 1000px; margin: 8px auto; font: 16px/24px Arial, sans-serif;">Nada foi salvo. '
            . '<a href="index.php" onclick="if (history.length > 1) { history.back(); return false; }">Voltar</a></p>';
        Template::printFooter();
        exit;
    }
}
