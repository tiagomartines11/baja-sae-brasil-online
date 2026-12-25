<?php
declare(strict_types=1);

namespace Baja\Rbac\Scope;

use Baja\Rbac\RbacServices;

/**
 * What moving a place under another parent does to who may act in it
 * (BAJAAPP-115): an event to another program (juiz/evento.php), or a
 * program under another program (juiz/admin_programas.php).
 *
 * A grant reaches the node it is on and everything below. So when a place
 * moves, the grants on the nodes above it change:
 *
 *   losing   every node above the place before the move that is not above
 *            it after: grants there stop reaching it. That is the old
 *            parent, AND the old parent's own ancestors, unless they are
 *            also above the new parent;
 *   gaining  every node above it after the move that was not before:
 *            grants there start reaching it.
 *
 * The nodes above both (always the platform, often a common program) are
 * in neither list: nothing changes for them.
 *
 * For each node, how many active grants are ON it, so that the page can
 * say how many people that is.
 */
final class ReparentEffect
{
    /**
     * @param array<int, array{node: ScopeNode, grants: int}> $losing  nearest to the place first
     * @param array<int, array{node: ScopeNode, grants: int}> $gaining nearest to the place first
     */
    private function __construct(
        public readonly array $losing,
        public readonly array $gaining,
    ) {
    }

    /**
     * @param ScopeNode[] $aboveBefore the old parent and every node above it, nearest first (ScopeTree::pathToRoot of the old parent)
     * @param ScopeNode[] $aboveAfter  the same for the new parent
     * @param callable(ScopeNode): int $activeGrantsOn how many active grants are on exactly that node
     */
    public static function between(array $aboveBefore, array $aboveAfter, callable $activeGrantsOn): self
    {
        $keysBefore = array_map(fn(ScopeNode $n) => $n->key(), $aboveBefore);
        $keysAfter = array_map(fn(ScopeNode $n) => $n->key(), $aboveAfter);

        $losing = [];
        foreach ($aboveBefore as $node) {
            if (!in_array($node->key(), $keysAfter, true)) {
                $losing[] = ['node' => $node, 'grants' => $activeGrantsOn($node)];
            }
        }
        $gaining = [];
        foreach ($aboveAfter as $node) {
            if (!in_array($node->key(), $keysBefore, true)) {
                $gaining[] = ['node' => $node, 'grants' => $activeGrantsOn($node)];
            }
        }
        return new self($losing, $gaining);
    }

    /**
     * The effect of moving a place from under program $fromPrograma to
     * under program $toPrograma, as the database is now. Null for either
     * means the top (only the platform above).
     */
    public static function ofProgramChange(RbacServices $rbac, ?string $fromPrograma, ?string $toPrograma): self
    {
        $above = fn(?string $programa): array => $programa === null
            ? [ScopeNode::platform()]
            : ($rbac->tree->pathToRoot(ScopeNode::programa($programa)) ?? [ScopeNode::programa($programa)]);
        $now = $rbac->clock->now();
        return self::between($above($fromPrograma), $above($toPrograma), fn(ScopeNode $node) => count($rbac->grants->activeOnNode($node, $now)));
    }

    public function changesNothing(): bool
    {
        return $this->losing === [] && $this->gaining === [];
    }
}
