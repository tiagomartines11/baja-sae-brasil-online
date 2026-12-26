<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Entrega;
use Baja\Util\Mailer;

final class CarteiroSmtp implements Carteiro
{
    public function entregar(#[\SensitiveParameter] string $para, #[\SensitiveParameter] string $assunto, #[\SensitiveParameter] string $corpo, array $remetente): Entrega
    {
        return Mailer::entregar([$para], $assunto, $corpo, [$remetente['responder_a']], $remetente['nome'], $remetente['nome']);
    }
}
