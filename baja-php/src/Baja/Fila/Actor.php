<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Model\User;

/** Who makes a change, for the history. */
final class Actor
{
    public function __construct(public readonly ?int $userId, public readonly string $name)
    {
    }

    public static function of(User $user): self
    {
        return new self((int) $user->getUserId(), (string) $user->getUsername());
    }
}
