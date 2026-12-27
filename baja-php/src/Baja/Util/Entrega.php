<?php
declare(strict_types=1);

namespace Baja\Util;

/** What the mail relay did with a message (Mailer::entregar). */
enum Entrega
{
    /** The relay took it. */
    case ACEITA;
    /** Not taken, and trying again later may work: no connection, wrong password, server busy. */
    case RECUSADA;
    /** The relay refused this recipient for good (SMTP 5xx). Trying again will not help. */
    case ENDERECO_RECUSADO;
    /** The connection broke after the message was handed over: it may have been sent. Trying again could send it twice. */
    case INCERTA;
}
