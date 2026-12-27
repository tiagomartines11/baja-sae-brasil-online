<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/** The three configs of an event, and where each one is stored. */
enum ConfigKind: string
{
    /** prova.params: the fields the judges fill in, and the formulas. */
    case Prova = 'prova';
    /** resultado.colunas: the columns of a results page. */
    case Resultado = 'resultado';
    /** evento.menu: the menu of the results site. One per event. */
    case Menu = 'menu';

    public function table(): string
    {
        return $this === self::Menu ? 'evento' : $this->value;
    }

    public function idColumn(): string
    {
        return $this === self::Menu ? 'evento_id' : $this->value . '_id';
    }

    public function textColumn(): string
    {
        return match ($this) {
            self::Prova => 'params',
            self::Resultado => 'colunas',
            self::Menu => 'menu',
        };
    }

    /** The menu keeps no backups; the history has every version of it. */
    public function backupColumn(): ?string
    {
        return $this === self::Menu ? null : $this->textColumn() . '_backup';
    }
}
