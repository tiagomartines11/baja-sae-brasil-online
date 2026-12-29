<?php
declare(strict_types=1);

namespace Robos;

use Baja\Voluntario\Email\Carteiro;
use Baja\Voluntario\Servicos;
use RuntimeException;

/**
 * Sends the queued e-mails while the robots run, as the service email-worker
 * does on the server, only without its pauses: here nothing leaves for a
 * real mail server. The two cannot send at once, so that one has to be
 * stopped.
 *
 * The queue is one, for everybody. If a message for somebody who is not a
 * robot is waiting in it, this stops: it is not ours to send, nor to mark as
 * blocked.
 */
final class Entregador
{
    public function __construct(private Servicos $s, private Carteiro $carteiro)
    {
    }

    /** Does what is waiting now. @return int how many went */
    public function umaVolta(): int
    {
        $deFora = (int) $this->s->banco->valor(
            "SELECT COUNT(*) FROM voluntario_email WHERE estado IN ('pendente', 'enviando') AND pessoa_id NOT IN (SELECT pessoa_id FROM pessoa_email WHERE email LIKE ?)",
            ['%' . Robo::DOMINIO]
        );
        if ($deFora > 0) {
            throw new RuntimeException("Há $deFora e-mail(s) na fila para quem não é robô. Os robôs não mandam e-mail de ninguém: espere a fila esvaziar.");
        }
        $this->s->fila->semEspera();
        $foram = $this->s->despacho->enviar($this->carteiro, 200, 60, static fn() => null)
            ?? throw new RuntimeException('O serviço de e-mails está ligado, e é ele que está mandando. Pare o serviço enquanto os robôs rodam: docker compose stop email-worker');
        return $foram['enviado'];
    }

    /** Until `$parar` says so, and then once more, for what was queued at the last moment. */
    public function ate(callable $parar): int
    {
        for ($foram = 0; !$parar(); usleep(500_000)) {
            $foram += $this->umaVolta();
        }
        return $foram + $this->umaVolta();
    }
}
