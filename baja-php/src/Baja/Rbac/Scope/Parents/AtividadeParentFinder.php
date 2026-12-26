<?php
declare(strict_types=1);

namespace Baja\Rbac\Scope\Parents;

use Baja\Rbac\Scope\ParentFinder;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * A volunteer activity of a round (BAJAAPP-119) hangs from the activity
 * above it. One with nothing above it hangs from the round's event, or from
 * the campaign's program while the round has no event yet. Node id "12": the
 * activity's number, written plainly.
 *
 * So whoever leads Projeto reaches Projeto > Suspensão, and never the
 * other activities of the round.
 */
final class AtividadeParentFinder implements ParentFinder
{
    /** @var array<string, array{parent_id: int|null, evento_id: string|null, programa_id: string}|null> by node id */
    private array $rows = [];

    public function __construct(private ConnectionInterface $con)
    {
    }

    public function type(): ScopeType
    {
        return ScopeType::ATIVIDADE;
    }

    public function parentOf(ScopeNode $node): ?ScopeNode
    {
        if (preg_match('/^[1-9][0-9]{0,9}$/', $node->id) !== 1) {
            return null;
        }
        if (!array_key_exists($node->id, $this->rows)) {
            $statement = $this->con->prepare(
                'SELECT a.parent_id, r.evento_id, c.programa_id FROM voluntario_atividade a JOIN voluntario_rodada r ON r.rodada_id = a.rodada_id
                 JOIN voluntario_campanha c ON c.campanha_id = r.campanha_id WHERE a.atividade_id = ?'
            );
            $statement->execute([$node->id]);
            $this->rows[$node->id] = $statement->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        }
        $row = $this->rows[$node->id];
        return match (true) {
            $row === null => null,
            $row['parent_id'] !== null => ScopeNode::atividade((int) $row['parent_id']),
            $row['evento_id'] !== null => ScopeNode::evento((string) $row['evento_id']),
            default => ScopeNode::programa((string) $row['programa_id']),
        };
    }
}
