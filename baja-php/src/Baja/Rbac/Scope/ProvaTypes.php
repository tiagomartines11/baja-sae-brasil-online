<?php
declare(strict_types=1);

namespace Baja\Rbac\Scope;

use Closure;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * The type of a prova ("normal", "laps", "tournament", ...: prova.params
 * "type", "normal" when not set), for RoleGranting: a lap-counting role is
 * only given on a prova whose type is "laps" (Role::fitsProvaOfType).
 *
 * Read from the database by forDatabase(), or from a closure in tests.
 */
final class ProvaTypes
{
    /** What Baja\Model\Prova::getType() says when params has no "type". */
    public const DEFAULT_TYPE = 'normal';

    /**
     * @param Closure(string $eventoId, string $provaId): ?string $lookup the type; null when there is no such prova
     */
    public function __construct(private Closure $lookup)
    {
    }

    public static function forDatabase(ConnectionInterface $con): self
    {
        return new self(function (string $eventoId, string $provaId) use ($con): ?string {
            $statement = $con->prepare('SELECT params FROM prova WHERE evento_id = ? AND prova_id = ?');
            $statement->execute([$eventoId, $provaId]);
            $rows = $statement->fetchAll(PDO::FETCH_COLUMN);
            if ($rows === []) {
                return null;
            }
            return self::typeFromParams($rows[0] === null ? null : (string) $rows[0]);
        });
    }

    /**
     * The type in a prova.params JSON, the way Baja\Model\Prova::getType()
     * reads it: "type" when it is there and not empty, "normal" otherwise.
     */
    public static function typeFromParams(?string $paramsJson): string
    {
        $params = $paramsJson === null ? null : json_decode($paramsJson);
        $type = is_object($params) ? ($params->type ?? null) : null;
        return is_string($type) && $type !== '' ? $type : self::DEFAULT_TYPE;
    }

    /** The type of the prova $node is; null for any other node, or a prova that does not exist. */
    public function of(ScopeNode $node): ?string
    {
        if ($node->type !== ScopeType::PROVA) {
            return null;
        }
        try {
            [$eventoId, $provaId] = $node->eventAndLocalId();
        } catch (\InvalidArgumentException) {
            return null;
        }
        return ($this->lookup)($eventoId, $provaId);
    }
}
