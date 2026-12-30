<?php
declare(strict_types=1);

namespace Baja\Evento;

use Baja\Model\EventoQuery;
use Baja\Programa\SitePrograma;

/**
 * The event a request is about.
 *
 * It comes from the address: nginx turns /26BR/prova.php into prova.php with
 * REDIRECT_EVENT=26BR. An address with no event is about the default one of
 * its site (SitePrograma), which definir() fills in. From there on every
 * page reads the same thing, $_SERVER['REDIRECT_EVENT'] or
 * EventoQuery::getCurrentEvent(), and does not care which it was.
 *
 * A few places do care, and ask noEndereco(): the login must come back to
 * the event the person was opening, not to the default one.
 */
final class EventoDoPedido
{
    /** Set by definir() when the address named no event. Not a header: a visitor cannot send it. */
    private const PREENCHIDO = 'EVENTO_PREENCHIDO';

    /** Called once per request, by src/bootstrap.php. */
    public static function definir(): void
    {
        if (!empty($_SERVER['REDIRECT_EVENT'])) {
            self::recusarInexistente();
            return;
        }
        $_SERVER[self::PREENCHIDO] = true;
        try {
            $_SERVER['REDIRECT_EVENT'] = (string) SitePrograma::doPedido()->eventoPadrao()?->getEventoId();
        } catch (\Exception) {
            // The database is down. Pages that need it say so themselves,
            // and the ones that do not must still open.
            $_SERVER['REDIRECT_EVENT'] = '';
        }
    }

    /** The event the address names, or null when it names none. */
    public static function noEndereco(): ?string
    {
        $eventoId = (string) ($_SERVER['REDIRECT_EVENT'] ?? '');
        return $eventoId === '' || !empty($_SERVER[self::PREENCHIDO]) ? null : $eventoId;
    }

    /** The path of a page, in the event the address names, if any: /27FO/index.php or /index.php. */
    public static function caminho(string $pagina): string
    {
        $eventoId = self::noEndereco();
        return ($eventoId === null ? '/' : '/' . $eventoId . '/') . $pagina;
    }

    /**
     * nginx accepts anything shaped like an event code, so an address may
     * name an event that does not exist (/99ZZ/). Pages take the event for
     * granted and would break half way; the answer is a plain 404.
     */
    private static function recusarInexistente(): void
    {
        try {
            if (EventoQuery::getCurrentEvent() !== null) {
                return;
            }
        } catch (\Exception) {
            return; // as in definir()
        }
        http_response_code(404);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: private, no-store');
        echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width">'
            . '<title>Evento não encontrado</title></head><body><h1>Evento não encontrado</h1>'
            . '<p>Confira o endereço. <a href="/">Ir para a página inicial</a></p></body></html>';
        exit;
    }
}
