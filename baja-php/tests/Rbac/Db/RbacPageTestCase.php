<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Tests\Prova\Db\Support\JuizPages;

/**
 * Base of the RBAC tests that go through a real page (BAJAAPP-115).
 *
 * The made-up world is RbacDbTestCase's (events 96BR, 96SE, 96SU, 96AR, 96FA,
 * users zzrbac_<name>, grants written with giveDirectly()). Each request
 * runs the real page file in a PHP process of its own, logged in as the
 * user named, as php-fpm would run it behind nginx (JuizPages and
 * tests/Prova/Db/Support/run-juiz-page.php explain how). No web server,
 * no forum: the database is all it needs, so CI runs these too.
 *
 * Unlike the rest of RbacDbTestCase, the pages use the real clock (today),
 * not the test's 1 March 2099. The world's events are in 2099, so their
 * grants are still running today either way.
 */
abstract class RbacPageTestCase extends RbacDbTestCase
{
    use JuizPages;

    /**
     * The form token every page prints for the test's made-up session
     * (Baja\Auth\Csrf: an HMAC of the form's name with the session id that
     * run-juiz-page.php sets). A page refuses a change without it.
     */
    protected static function formToken(): string
    {
        return hash_hmac('sha256', 'juiz', 'juiz-page-test-session');
    }

    /** Opens /<event>/<page>?<query> as zzrbac_<user>. */
    protected function openAs(string $user, string $event, string $page, array $query = []): array
    {
        $this->user($user);
        return $this->openPage($event, $page, 'zzrbac_' . $user, $query);
    }

    /** Sends a form to /<event>/<page>?<query> as zzrbac_<user>, with the form token added. */
    protected function submitAs(string $user, string $event, string $page, array $query, array $fields): array
    {
        $this->user($user);
        return $this->submitForm($event, $page, 'zzrbac_' . $user, $query, $fields + ['_csrf' => self::formToken()]);
    }

    /** The same, for a page of the queue site (fila/). */
    protected function submitToQueuePageAs(string $user, string $page, array $fields): array
    {
        $this->user($user);
        return $this->runPage(['dir' => 'fila', 'page' => $page, 'username' => 'zzrbac_' . $user, 'event' => '96BR', 'get' => [], 'post' => $fields]);
    }

    /** One value from the database. */
    protected function value(string $sql, array $params = []): mixed
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(\PDO::FETCH_COLUMN)[0] ?? null;
    }
}
