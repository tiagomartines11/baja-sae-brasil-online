<?php
declare(strict_types=1);

namespace Baja\Util;

/**
 * What the mail relay did with a message (Mailer::entregar).
 *
 * WHOSE FAULT IS A REFUSAL? A relay refuses with a number, such as "550", and
 * nearly always with a second one, the enhanced code (RFC 3463), such as
 * "5.1.1". The first only says "no". The second says why, and that decides
 * what to do:
 *
 *     5.4.5             our account sent all it may in 24 hours (Google)    wait for the next day
 *     5.1.1 and others  this address does not exist                         give this message up
 *     5.7.x, 4.7.x      they do not accept us: password, policy, too fast   wait, however long it takes
 *     anything else     we do not know                                      wait and try again
 *
 * The step counts too. A refusal before the relay heard the recipient's
 * address cannot be about the recipient.
 *
 * Google's list: https://support.google.com/a/answer/3726730
 */
enum Entrega
{
    /** The relay took it. */
    case ACEITA;
    /** Not taken, and we do not know whose fault it is. Trying again later may work. */
    case RECUSADA;
    /** The relay does not serve us now, whatever the message: no connection, wrong password, sender refused. */
    case NAO_ATENDE;
    /** Our account reached the relay's limit for a day. Every message would be refused, for up to 24 hours. */
    case LIMITE_DIARIO;
    /** The relay refused this recipient's address for good. Trying again will not help. */
    case ENDERECO_RECUSADO;
    /** The connection broke after the message was handed over: it may have been sent. Trying again could send it twice. */
    case INCERTA;

    /**
     * @param array{comando: string, codigo: int, detalhado: string}|null $recusa of ConversaSmtp; null: it failed before there was a conversation
     */
    public static function daRecusa(?array $recusa): self
    {
        if ($recusa === null) {
            return self::RECUSADA;
        }
        ['comando' => $comando, 'codigo' => $codigo, 'detalhado' => $detalhado] = $recusa;
        $noDestinatario = $comando === 'RCPT TO';
        $naMensagem = str_starts_with($comando, 'DATA');
        return match (true) {
            $detalhado === '5.4.5' => self::LIMITE_DIARIO,
            !$noDestinatario && !$naMensagem => self::NAO_ATENDE,
            // Nobody answered after the message, and the relay may have it.
            $naMensagem && $codigo === 0 => self::INCERTA,
            // 5.1.7 and 5.1.8 are about the sender's address, although they begin as the recipient's do.
            preg_match('/^[45]\.(7\.\d+|1\.[78])$/D', $detalhado) === 1 => self::NAO_ATENDE,
            // Not 5.2.1: Google uses it for a closed mailbox, and also for one that gets too much mail just now.
            $noDestinatario && preg_match('/^5\.1\.([0-6]|10)$/D', $detalhado) === 1 => self::ENDERECO_RECUSADO,
            default => self::RECUSADA,
        };
    }
}
