<?php
declare(strict_types=1);

namespace Baja\Evento;

use Propel\Runtime\Connection\ConnectionInterface;

/**
 * For a Propel class whose rows belong to an event: saving or deleting one is
 * refused after the event ends (EventLock). Propel calls both hooks inside the
 * transaction that writes.
 */
trait HeldByItsEvent
{
    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isNew() || $this->isModified()) {
            $this->holdItsEvent();
        }
        return parent::preSave($con);
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        $this->holdItsEvent();
        return parent::preDelete($con);
    }

    private function holdItsEvent(): void
    {
        if (method_exists($this, 'getEventoId')) {
            EventLock::hold((string) $this->getEventoId());
        } else {
            EventLock::holdSource((int) $this->getFonteId());
        }
    }
}
