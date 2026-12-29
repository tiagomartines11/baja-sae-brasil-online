<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Pessoa\Recusado;

/** "Are you sure? Then say why." (BAJAAPP-119) What HR confirms is written down next to their reason. */
final class Confirmacao
{
    /**
     * @param string[] $oQue what somebody has to say that they know, in words and without personal data; empty: nothing
     * @param string $pergunta the message of the refusal, with %s where $oQue goes
     * @return string|null what to write down: the reason, and after it what was confirmed. Null: nothing to confirm, and no reason given
     * @throws Recusado CONFIRMAR, or VALOR_INVALIDO without a reason
     */
    public static function motivo(array $oQue, string $motivo, bool $mesmoAssim, string $pergunta): ?string
    {
        $motivo = trim($motivo);
        $quais = implode(' ', $oQue);
        if ($oQue !== [] && !$mesmoAssim) {
            throw new Recusado(Recusado::CONFIRMAR, sprintf($pergunta, $quais));
        }
        if (mb_strlen($motivo) > 500 || ($oQue !== [] && $motivo === '')) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Diga o motivo, com até 500 caracteres.');
        }
        // What HR wrote is never cut to make room for the rest.
        return $motivo === '' ? null : $motivo . ($oQue === [] ? '' : mb_substr(" [Confirmado: $quais]", 0, max(0, 500 - mb_strlen($motivo))));
    }
}
