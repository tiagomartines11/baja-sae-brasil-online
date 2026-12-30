<?php

namespace Baja\Model;

use Baja\Evento\HeldByItsEvent;
use Baja\Model\Base\ContagemDispositivo as BaseContagemDispositivo;

/**
 * Skeleton subclass for representing a row from the 'contagem_dispositivo' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class ContagemDispositivo extends BaseContagemDispositivo
{
    use HeldByItsEvent;
}
