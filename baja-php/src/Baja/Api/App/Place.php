<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\Resultados\Query;
use Baja\Rbac\Scope\ScopeNode;

/**
 * Which place an address is about, so that the permission can be checked
 * there before the body is even read:
 *
 *     Place::evento()   ?evt=26BR
 *     Place::prova()    ?evt=26BR&p=END
 *     Place::fila()     ?evt=26BR&id=2
 *     Place::programa() ?prog=BAJA_SE
 *     Place::platform() no parameters: the whole system
 *     Place::programaOuAtividade()
 *                       ?prog=BAJA, or ?prog=BAJA&activity=12 for somebody
 *                       whose permission is only on that activity
 *
 * It only reads the address. Whether the place exists is looked up by the
 * Dispatcher, together with the permission.
 */
final class Place
{
    /** programa.programa_id, as admin_programas.php accepts it. */
    private const PROGRAMA = '/^[A-Z0-9_]{1,16}$/';

    /**
     * @param array<string, array{0: string, 1: bool}> $parameters for Query::parse()
     * @param \Closure(array<string, string>): ScopeNode $node
     */
    private function __construct(public readonly array $parameters, private \Closure $node)
    {
    }

    public static function platform(): self
    {
        return new self([], static fn(array $query): ScopeNode => ScopeNode::platform());
    }

    public static function programa(): self
    {
        return new self(
            ['prog' => [self::PROGRAMA, true]],
            static fn(array $query): ScopeNode => ScopeNode::programa($query['prog'])
        );
    }

    public static function programaOuAtividade(): self
    {
        return new self(
            ['prog' => [self::PROGRAMA, true], 'activity' => ['/^[1-9]\d{0,8}$/', false]],
            static fn(array $query): ScopeNode => isset($query['activity']) ? ScopeNode::atividade((int) $query['activity']) : ScopeNode::programa($query['prog'])
        );
    }

    public static function evento(): self
    {
        return new self(
            ['evt' => [Query::EVENTO, true]],
            static fn(array $query): ScopeNode => ScopeNode::evento($query['evt'])
        );
    }

    public static function prova(): self
    {
        return new self(
            ['evt' => [Query::EVENTO, true], 'p' => [Query::PROVA, true]],
            static fn(array $query): ScopeNode => ScopeNode::prova($query['evt'], $query['p'])
        );
    }

    public static function fila(): self
    {
        return new self(
            ['evt' => [Query::EVENTO, true], 'id' => [Query::FILA, true]],
            static fn(array $query): ScopeNode => ScopeNode::fila($query['evt'], (int) $query['id'])
        );
    }

    /** @param array<string, string> $query the address's parameters, already checked */
    public function node(array $query): ScopeNode
    {
        return ($this->node)($query);
    }
}
