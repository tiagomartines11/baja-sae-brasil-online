<?php

namespace Baja\Model;

use Baja\Evento\HeldByItsEvent;
use Baja\Model\Base\Tournament as BaseTournament;

/**
 * Skeleton subclass for representing a row from the 'tournament' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Tournament extends BaseTournament
{
    use HeldByItsEvent;
}
