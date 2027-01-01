<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

/** Why a version was saved: resultado_oficial.tipo. */
enum VersionKind: string
{
    case Finished = 'finalizacao';
    case Corrected = 'correcao';
    /** An event that ended before results were saved. */
    case Loaded = 'carga';
    /** A result that another system worked out. */
    case Imported = 'importado';
}
