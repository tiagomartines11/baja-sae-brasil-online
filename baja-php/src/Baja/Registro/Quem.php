<?php
declare(strict_types=1);

namespace Baja\Registro;

/** Who made a change, for the record of every change (Registro). */
final readonly class Quem
{
    private function __construct(public string $tipo, public ?int $usuarioId = null)
    {
    }

    /** Somebody of the staff. Null: whoever called does not know who, and nobody is named. */
    public static function usuario(?int $usuarioId): self
    {
        return $usuarioId === null ? self::sistema() : new self('usuario', $usuarioId);
    }

    /** The person the change is about, on their own page. */
    public static function pessoa(): self
    {
        return new self('pessoa');
    }

    /** Nobody: a command that runs by itself every day. */
    public static function sistema(): self
    {
        return new self('sistema');
    }
}
