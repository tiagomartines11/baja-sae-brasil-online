<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * Who a campaign is for (BAJAAPP-135). The same event may have two, one for
 * people without a finished degree (SAE calls that group "Comissários") and one
 * for people with one, each with its own dates and texts.
 */
enum Publico: string
{
    case TODOS = 'todos';
    /** No finished degree: students, and also who neither graduated nor studies. */
    case NAO_FORMADOS = 'nao_formados';
    /** A finished degree, also when they study for another one. */
    case FORMADOS = 'formados';

    public function rotulo(): string
    {
        return match ($this) {
            self::TODOS => 'Todas as pessoas',
            self::NAO_FORMADOS => 'Quem ainda não é formado',
            self::FORMADOS => 'Quem já é formado',
        };
    }
}
