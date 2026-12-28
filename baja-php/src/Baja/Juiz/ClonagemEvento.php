<?php
namespace Baja\Juiz;

use Baja\Evento\EventCode;
use Exception;

/**
 * Rules used by juiz/clonar_evento.php when an event is copied into a new one.
 */
class ClonagemEvento
{
    /**
     * The year of a new event, read from the first two digits of its ID
     * ("26BR" is 2026). The ID must be a whole event code: with any other
     * shape no address would open the event (nginx reads the code from it).
     *
     * @param string $eventoId ID of the new event, e.g. "26BR"
     * @return int the year, e.g. 2026
     * @throws Exception when the ID is not an event code (EventCode). The
     *                   message is shown to the admin as it is.
     */
    static function anoDoEvento($eventoId) {
        if (!EventCode::isValid((string) $eventoId)) {
            throw new Exception("O novo ID de evento precisa ter os dois dígitos do ano e mais duas letras maiúsculas ou dígitos (ex: 25BR).");
        }
        return (int)('20' . substr($eventoId, 0, 2));
    }
}
