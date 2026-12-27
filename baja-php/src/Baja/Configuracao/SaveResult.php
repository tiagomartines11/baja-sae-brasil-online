<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/** What became of a save. */
final class SaveResult
{
    public const SAVED = 'saved';
    /** What was sent is what is stored. */
    public const UNCHANGED = 'unchanged';
    /** Somebody changed the config since it was opened. */
    public const CONFLICT = 'conflict';
    /** It has new errors ($problems). */
    public const REFUSED = 'refused';
    /** The event is finished, and no reason was given. */
    public const REASON_NEEDED = 'reason_needed';
    /** A new one whose id is taken. */
    public const EXISTS = 'exists';

    /**
     * @param ?StoredConfig $stored what is stored now, whatever the result
     * @param list<Problem> $problems
     * @param bool $recalculated false when the points are still being worked out
     */
    public function __construct(
        public readonly string $status,
        public readonly ?StoredConfig $stored,
        public readonly array $problems = [],
        public readonly bool $recalculated = true,
    ) {
    }
}
