<?php
declare(strict_types=1);

namespace Baja\Push;

/** The kinds of message: which goes first, and for how long each is worth sending. */
enum Kind: string
{
    /** A car's turn in a queue. Has a process of its own in the worker. */
    case QUEUE = 'fila';
    /** "Pontuação Publicada". */
    case SCORE = 'nota';
    /** What the organisers write. */
    case GENERAL = 'geral';
    /** "Enviar um teste para mim". */
    case TEST = 'teste';

    /** 1 goes first. */
    public function priority(): int
    {
        return match ($this) {
            self::QUEUE => 1,
            self::SCORE, self::TEST => 2,
            self::GENERAL => 3,
        };
    }

    /** After this it is dropped, unless whoever sends says another time. */
    public function lifetimeMs(): int
    {
        return 60_000 * match ($this) {
            self::QUEUE => 5,
            self::SCORE => 2 * 60,
            self::GENERAL => 6 * 60,
            self::TEST => 2,
        };
    }

    /** What the phone is told: whether to wake up for it. */
    public function urgency(): string
    {
        return $this === self::QUEUE || $this === self::TEST ? 'high' : 'normal';
    }
}
