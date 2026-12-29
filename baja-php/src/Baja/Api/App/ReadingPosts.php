<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * The POSTs of HR's pages that SAVE NOTHING (BAJAAPP-155).
 *
 * They are POSTs only because a search has a name in it, and an address ends up
 * in logs and in the browser's history. Whoever has voluntario.read, and so may
 * change nothing, may call these and no other POST: Endpoint refuses to be made
 * otherwise.
 *
 * Before adding one here, make sure that it writes nothing: no state, no e-mail,
 * no record of who read it. ReaderTest calls each one and compares the database.
 */
final class ReadingPosts
{
    private const HR = '/api/app/manage/volunteers';

    public const LIST = [
        self::HR . '/registrations',
        self::HR . '/event/signups',
        self::HR . '/round/selection/people',
        self::HR . '/round/waitlist/people',
        self::HR . '/round/people',
        self::HR . '/round/items/people',
    ];
}
