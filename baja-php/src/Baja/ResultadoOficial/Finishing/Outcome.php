<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

/** What became of ending the event, of opening it again or of a new calculation. */
final class Outcome
{
    public const DONE = 'done';
    /** Something stops it, or a choice or its reason is missing. */
    public const REFUSED = 'refused';
    /** It is not what the person read any more: the page has what there is now. */
    public const CHANGED = 'changed';
    /** Somebody else did it first. */
    public const ALREADY = 'already';
    /** Scores kept coming in, or something is still being saved. Trying again may be enough. */
    public const BUSY = 'busy';
    /** An error of ours, already in the log. Nothing was saved. */
    public const FAILED = 'failed';

    /** @param ?string $message in Portuguese; null when there is nothing to say */
    public function __construct(public readonly string $result, public readonly ?string $message = null, public readonly ?Check $check = null)
    {
    }
}
