<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * Who a campaign is for (BAJAAPP-135). The same event may have two, one for
 * undergraduates and one for everybody else, each with its own dates and texts.
 */
enum Publico: string
{
    case TODOS = 'todos';
    /** A degree in progress, and none finished. */
    case GRADUANDOS = 'graduandos';
    /** Everybody else: also who never went to a university. */
    case DEMAIS = 'demais';

    public function rotulo(): string
    {
        return match ($this) {
            self::TODOS => 'Todas as pessoas',
            self::GRADUANDOS => 'Quem está na graduação',
            self::DEMAIS => 'Quem não está na graduação, ou já se formou',
        };
    }
}
