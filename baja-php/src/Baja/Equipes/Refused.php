<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * A change of the registry that was not made. Nothing was written. The message
 * is in Portuguese, for the person.
 */
final class Refused extends \RuntimeException
{
    /** Something typed is wrong: $fields says what, field by field. */
    public const INVALID = 'invalid';
    /** Somebody else changed it since the screen was opened. */
    public const CONFLICT = 'conflict';
    /** A rule says no, whatever was typed. */
    public const RULE = 'rule';
    /** The person may not change this one. */
    public const NOT_ALLOWED = 'not_allowed';
    public const NOT_FOUND = 'not_found';

    /**
     * @param array<string, string> $fields
     * @param ?array<string, mixed> $stored with CONFLICT, the record as the other person left it
     */
    public function __construct(public readonly string $reason, string $message, public readonly array $fields = [], public readonly ?array $stored = null)
    {
        parent::__construct($message);
    }

    /** @param non-empty-array<string, string> $fields */
    public static function invalid(array $fields): self
    {
        return new self(self::INVALID, implode(' ', $fields), $fields);
    }
}
