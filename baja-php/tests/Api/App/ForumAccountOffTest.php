<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Auth\SessionStore;

/**
 * An account that the forum shuts out is out of the app too, within a minute.
 *
 * To save a question to the forum's database on every request, the app keeps a
 * copy of each session in Redis. The copy must be short: the forum ends the
 * sessions of who it bans or deactivates, and of who changes the password, and
 * until the copy ends the app does not know.
 */
final class ForumAccountOffTest extends AppHttpTestCase
{
    public function testTheCopyOfASessionLastsAMinuteAtMost(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $sid = (string) $this->sid();
        $this->forgetCachedSession($sid);
        // Even with a server still configured for ten minutes.
        $store = new SessionStore(['SESSION_CACHE_TTL_SECONDS' => '600'] + SessionStore::requireEnv(
            'PHPBB_DB_HOST', 'PHPBB_DB_PORT', 'PHPBB_DB_NAME', 'PHPBB_DB_USER', 'PHPBB_DB_PASS', 'REDIS_HOST', 'REDIS_PORT'
        ));
        $this->assertSame('juiz1', $store->lookupBySessionId($sid)['username'] ?? null);

        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'));
        $left = $redis->ttl('baja:phpbb:session:' . $sid);
        $this->assertGreaterThan(0, $left);
        $this->assertLessThanOrEqual(60, $left);
    }

    /** The session is still in the forum's table, and the account is not in use any more. */
    public function testADeactivatedAccountIsNotLoggedIn(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->assertTrue($this->session($this->browser)['logged_in']);
        $type = $this->forumDb()->prepare('UPDATE phpbb_users SET user_type = ? WHERE user_id = ?');
        $id = $this->forumUserId('juiz1');
        try {
            $type->execute([1, $id]);
            $this->forgetCachedSession((string) $this->sid());
            $this->assertFalse($this->session($this->browser)['logged_in']);
        } finally {
            $type->execute([0, $id]);
        }
        $this->assertTrue($this->session($this->browser)['logged_in'], 'and back, with the account in use again');
    }
}
