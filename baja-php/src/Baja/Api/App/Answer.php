<?php
declare(strict_types=1);

namespace Baja\Api\App;

/** An answer before it is sent. The Dispatcher adds the headers they all have. */
final class Answer
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param ?Content $content a file, sent instead of $body
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        public readonly array $headers = [],
        public readonly ?Content $content = null,
    ) {
    }
}
