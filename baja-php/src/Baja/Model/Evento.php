<?php

namespace Baja\Model;

use Baja\Evento\EventLocked;
use Baja\Evento\PointsPending;
use Baja\Model\Base\Evento as BaseEvento;
use Baja\Model\Map\EventoTableMap;
use LogicException;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for representing a row from the 'evento' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 */
class Evento extends BaseEvento
{

    public function getMenu()
    {
        return json_decode(parent::getMenu() ?? '');
    }

    /**
     * @param object|array $v
     * @return $this|Evento
     */
    public function setMenu($v)
    {
        return parent::setMenu(json_encode($v));
    }

    /**
     * What may still be changed in an event that has ended (BAJAAPP-160):
     * reopening it, how it is listed, and what only the certificates read.
     * Everything else is locked, a column added later included.
     */
    private const OPEN_AFTER_THE_END = [
        EventoTableMap::COL_FINALIZADO,
        EventoTableMap::COL_ATIVO,
        EventoTableMap::COL_EM_ANDAMENTO,
        EventoTableMap::COL_TEM_CERTIFICADO,
        EventoTableMap::COL_PRESIDENTE,
        EventoTableMap::COL_MANDATO_PRESIDENTE,
        EventoTableMap::COL_CARGA_HORARIA,
    ];

    private bool $deletionAllowed = false;

    /**
     * @throws EventLocked when the event has ended and more than that changed
     * @throws PointsPending when it would end with points still to be worked out
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->getTeste() && $this->getEmAndamento()) {
            throw new LogicException('A test event cannot be the default event of a site.');
        }
        if (!$this->isNew() && $this->isModified()) {
            if ($this->isColumnModified(EventoTableMap::COL_TESTE)) {
                throw new LogicException('Whether an event is a test is decided when it is created.');
            }
            // Waits for whoever is writing to the event (EventLock::hold()).
            $statement = $con->prepare('SELECT finalizado FROM evento WHERE evento_id = ? FOR UPDATE');
            $statement->execute([$this->getEventoId()]);
            $hadEnded = (bool) $statement->fetchColumn();
            if ($hadEnded && array_diff($this->getModifiedColumns(), self::OPEN_AFTER_THE_END) !== []) {
                throw new EventLocked((string) $this->getEventoId());
            }
            if (!$hadEnded && $this->getFinalizado()) {
                PointsPending::refuse((string) $this->getEventoId());
            }
        }
        return parent::preSave($con);
    }

    /** For Baja\Evento\EventDeletion, which decides whether an event may be deleted. */
    public function allowDeletion(): static
    {
        $this->deletionAllowed = true;
        return $this;
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        if (!$this->deletionAllowed) {
            throw new LogicException('Events are deleted by Baja\Evento\EventDeletion only.');
        }
        return parent::preDelete($con);
    }
}
