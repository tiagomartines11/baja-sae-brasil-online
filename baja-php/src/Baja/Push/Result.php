<?php
declare(strict_types=1);

namespace Baja\Push;

/** How one message to one device went. */
final class Result
{
    public function __construct(
        public readonly int $messageId,
        public readonly int $deviceId,
        public readonly string $service,
        public readonly Outcome $outcome,
        /** 1 for the first. */
        public readonly int $attempt,
        public readonly int $expiresAtMs,
        /** What the push service asked for (Retry-After). */
        public readonly int $retryAfterMs = 0,
    ) {
    }
}
