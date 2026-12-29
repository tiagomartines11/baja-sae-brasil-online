<?php
declare(strict_types=1);

namespace Baja\Fila;

/**
 * An action the rules did not allow. Nothing was changed. The screen decides
 * by $reason and shows the message as it is.
 */
final class Refused extends \RuntimeException
{
    public const CLOSED = 'closed';
    public const EVENT_FINISHED = 'event_finished';
    public const HAS_NUMBER = 'has_number';
    public const CHANGED = 'changed';
    public const NOT_NEXT = 'not_next';
    public const SOMEONE_AT_DOOR = 'someone_at_door';
    public const SWAP_OFF = 'swap_off';
    public const NOT_ALLOWED = 'not_allowed';
    public const NO_SUCH_NUMBER = 'no_such_number';
    public const NO_SUCH_CAR = 'no_such_car';
    public const NO_SUCH_QUEUE = 'no_such_queue';
    public const HAS_NUMBERS = 'has_numbers';
    public const IN_USE = 'in_use';

    /** @param ?int $number the number it is about, so that the screen can say who changed it last */
    public function __construct(public readonly string $reason, string $message, public readonly ?int $number = null)
    {
        parent::__construct($message);
    }

    public static function changed(?int $number = null): self
    {
        return new self(self::CHANGED, 'A fila acabou de mudar. Confira antes de tentar de novo.', $number);
    }

    public static function noSuchQueue(): self
    {
        return new self(self::NO_SUCH_QUEUE, 'Esta fila não existe.');
    }

    public static function noSuchNumber(): self
    {
        return new self(self::NO_SUCH_NUMBER, 'Esta senha não existe nesta fila.');
    }
}
