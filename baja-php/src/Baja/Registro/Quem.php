<?php
declare(strict_types=1);

namespace Baja\Registro;

/** Who made a change, for the record of every change (Registro). */
final readonly class Quem
{
    private const DESCONHECIDO = 'desconhecido';

    private function __construct(public string $tipo, public ?int $usuarioId = null)
    {
    }

    /**
     * Somebody of the staff. Null: whoever called did not say who. That is
     * normal for a command without --autor, and a mistake anywhere else: the
     * row then says "desconhecido", so that somebody notices.
     */
    public static function usuario(?int $usuarioId): self
    {
        return $usuarioId === null ? new self(self::DESCONHECIDO) : new self('usuario', $usuarioId);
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

    /** The same, when it is done by a command: there, nobody named means the system. */
    public function noComando(): self
    {
        return $this->tipo === self::DESCONHECIDO ? self::sistema() : $this;
    }
}
