<?php

namespace Baja\Model;

use Baja\Evento\HeldByItsEvent;
use Baja\Model\Base\ContagemDecisao as BaseContagemDecisao;

/**
 * Skeleton subclass for representing a row from the 'contagem_decisao' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class ContagemDecisao extends BaseContagemDecisao
{
    use HeldByItsEvent;
}
