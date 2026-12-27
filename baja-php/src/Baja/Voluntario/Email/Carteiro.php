<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Entrega;

/** Hands one e-mail to the relay. The real one is CarteiroSmtp; tests use one that only takes notes. */
interface Carteiro
{
    /** @param array{nome: string, responder_a: string} $remetente */
    public function entregar(string $para, string $assunto, string $corpo, array $remetente): Entrega;
}
