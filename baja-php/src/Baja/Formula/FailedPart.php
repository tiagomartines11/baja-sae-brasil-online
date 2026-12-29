<?php
declare(strict_types=1);

namespace Baja\Formula;

use Baja\Formula\Syntax\Node;
use DivisionByZeroError;
use Throwable;

/**
 * Which piece of a formula failed while it ran, for whoever is writing it:
 * in "$A + 10 / ($B - $C)", with $B and $C equal, it is "($B - $C)".
 *
 * A formula that fails only says why ("Division by zero"), not where. So,
 * after it failed, its pieces are worked out one by one, with the same values
 * and by the same Interpreter: the first that fails for the same reason is
 * looked into, down to one whose own pieces are all fine. The formula's
 * result is never touched, and nothing here runs for one that works.
 */
final class FailedPart
{
    /** @return ?array{int, int} where it is written, in bytes: [from, to]; null when it does not fail, or cannot be read */
    public static function of(mixed $vars, mixed $formula): ?array
    {
        $variables = (array) $vars;
        if (array_key_exists('this', $variables) || array_key_exists('formula', $variables)) {
            return null;  // not this formula's own failure, or not the one that ran (SafeEngine::evaluate())
        }
        try {
            $root = SafeEngine::read($formula)->root;
        } catch (Throwable) {
            return null;
        }
        $scope = new Scope($variables, $vars, $formula, null);
        $failure = self::failure($root, $scope);
        if ($failure === null) {
            return null;
        }
        $part = self::inside($root, $scope, $failure);
        return [$part->from, $part->to];
    }

    private static function inside(Node $node, Scope $scope, Throwable $failure): Node
    {
        foreach (self::pieces($node, $scope) as $piece) {
            $own = self::failure($piece, $scope);
            if ($own !== null) {
                return $own::class === $failure::class && $own->getMessage() === $failure->getMessage() ? self::inside($piece, $scope, $failure) : $node;
            }
        }
        return $failure instanceof DivisionByZeroError && $node->kind === Node::BINARY ? $node->children[1] : $node;
    }

    private static function failure(Node $node, Scope $scope): ?Throwable
    {
        try {
            @(Interpreter::compile($node))($scope);
            return null;
        } catch (Throwable $error) {
            return $error;
        }
    }

    /**
     * The pieces that were worked out, in that order: of "$A ? $B : $C", only
     * two. What ?? and isset() read in their own quiet way is left out.
     *
     * @return iterable<Node>
     */
    private static function pieces(Node $node, Scope $scope): iterable
    {
        $children = $node->children;
        $value = static fn(Node $piece): mixed => @(Interpreter::compile($piece))($scope);
        switch ($node->kind) {
            case Node::ARRAY:
                foreach ($children as [$key, $item]) {
                    if ($key !== null) {
                        yield $key;
                    }
                    yield $item;
                }
                break;
            case Node::INDEX:
            case Node::CALL:
            case Node::UNARY:
                yield from $children;
                break;
            case Node::BINARY:
                if ($node->value !== '??') {
                    yield $children[0];
                }
                if (!in_array($node->value, ['&&', '||'], true) || (bool) $value($children[0]) === ($node->value === '&&')) {
                    yield $children[1];
                }
                break;
            case Node::TERNARY:
                yield $children[0];
                $chosen = $value($children[0]) ? $children[1] : $children[2];
                if ($chosen !== null) {
                    yield $chosen;
                }
                break;
            case Node::DATETIME:
                foreach ($children as $arguments) {
                    yield from $arguments ?? [];
                }
                break;
        }
    }
}
