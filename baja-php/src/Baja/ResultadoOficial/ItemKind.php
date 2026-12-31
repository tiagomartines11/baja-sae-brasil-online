<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

/** What a saved text is: resultado_oficial_item.tipo. */
enum ItemKind: string
{
    /** A results table; the id is the resultado's. */
    case Table = 'tabela';
    /** A tournament bracket; the id is the resultado's. */
    case Bracket = 'chave';
    /** The winners of an awards list; the id is the premiação's. */
    case Awards = 'premiacao';
    /** A lap-counted race as it ended; the id is the prova's. */
    case Race = 'corrida';
}
