<?php
declare(strict_types=1);

namespace Baja\Push;

/** What a push service's answer means for us. */
enum Outcome
{
    /** It took the message, and will hand it to the device. */
    case DELIVERED;
    /** 404, 410: the person turned notifications off, or the browser is gone. */
    case GONE;
    /** Down, slow or busy. */
    case TRY_AGAIN;
    /** Any other refusal is a mistake of ours: the device stays. */
    case OUR_MISTAKE;

    public static function ofStatus(int $status): self
    {
        return match (true) {
            $status >= 200 && $status < 300 => self::DELIVERED,
            $status === 404 || $status === 410 => self::GONE,
            $status === 408 || $status === 429 || $status >= 500 => self::TRY_AGAIN,
            default => self::OUR_MISTAKE,
        };
    }

    /** Where push_mensagem counts it, once it is final. */
    public function column(): string
    {
        return match ($this) {
            self::DELIVERED => 'entregues',
            self::GONE => 'removidos',
            self::TRY_AGAIN, self::OUR_MISTAKE => 'falharam',
        };
    }
}
