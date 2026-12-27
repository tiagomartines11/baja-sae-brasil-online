<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * What a handler returns instead of an array when the answer is a file, such
 * as a photo, and not JSON. Errors are still JSON.
 */
final class Content
{
    /** @param int $keptFor seconds that the person's own browser may keep it. Nothing in between ever does */
    public function __construct(public readonly string $type, public readonly string $bytes, public readonly int $keptFor)
    {
    }
}
