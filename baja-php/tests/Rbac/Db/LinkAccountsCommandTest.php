<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * scripts/vincular-contas.php: gives each row of `user` the number of its forum
 * account (docs/rbac.md, "Whose row is it").
 *
 * WHY IT MATTERS. It decides who gets the roles that exist. If it is too
 * trusting, somebody who took a freed name receives them; if it stops half way,
 * nobody can enter. So a doubtful row is only listed, and either all is written
 * or nothing.
 *
 * HOW. The real script, in a process of its own, on the test's made-up users
 * and a forum that the test makes: a database with one table. The other users
 * of the development database already have their numbers, so it leaves them.
 */
#[Group('rbac')]
final class LinkAccountsCommandTest extends RbacDbTestCase
{
    private const FORUM = 'zz_link_accounts_forum';

    /** A day before anything else in the test. */
    private const LONG_AGO = '2010-03-04';

    protected function setUp(): void
    {
        parent::setUp();
        $this->con->exec('DROP DATABASE IF EXISTS ' . self::FORUM);
        $this->con->exec('CREATE DATABASE ' . self::FORUM . ' CHARACTER SET utf8mb3 COLLATE utf8mb3_bin');
        $this->con->exec('CREATE TABLE ' . self::FORUM . '.phpbb_users (user_id INT UNSIGNED PRIMARY KEY, username VARCHAR(255) NOT NULL, user_type TINYINT NOT NULL, user_regdate INT UNSIGNED NOT NULL)');
        $this->account(1, 'Anonymous', type: 2);
    }

    protected function tearDown(): void
    {
        if (isset($this->con)) {
            $this->con->exec('DROP DATABASE IF EXISTS ' . self::FORUM);
            $this->con->exec("DELETE FROM log WHERE user LIKE 'zzrbac\\_%'");
        }
        parent::tearDown();
    }

    private function account(int $number, string $name, string $registered = self::LONG_AGO, int $type = 0): void
    {
        $this->con->prepare('INSERT INTO ' . self::FORUM . '.phpbb_users VALUES (?, ?, ?, ?)')->execute([$number, $name, $type, strtotime("$registered 12:00:00")]);
    }

    /** A row from before the numbers. */
    private function oldRow(string $name, ?string $role = null): int
    {
        $id = $this->user($name);
        $this->con->prepare('UPDATE user SET forum_user_id = NULL WHERE user_id = ?')->execute([$id]);
        if ($role !== null) {
            $this->giveDirectly($id, $role, $role === 'platform_admin' ? ScopeNode::platform() : ScopeNode::evento('96BR'));
        }
        return $id;
    }

    private function number(int $userId): ?int
    {
        $query = $this->con->prepare('SELECT forum_user_id FROM user WHERE user_id = ?');
        $query->execute([$userId]);
        $number = $query->fetchAll(PDO::FETCH_COLUMN)[0];
        return $number === null ? null : (int) $number;
    }

    /** @return array{int, string} the exit code, and everything it printed */
    private function command(string ...$options): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/scripts/vincular-contas.php', ...$options], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, ['PHPBB_DB_NAME' => self::FORUM] + getenv());
        $printed = (string) stream_get_contents($pipes[1]);
        return [proc_close($process), $printed];
    }

    /** The line of a row, and the reason under it. */
    private static function about(int $row, string $printed): string
    {
        return preg_match("/^  row $row, .*\\n(?:      .*\\n)*/m", $printed, $found) === 1 ? $found[0] : '';
    }

    // --- All of them ------------------------------------------------------------------------

    /**
     * SITUATION: three rows from before the numbers, each with its account.
     * EXPECTED: shown first, the administrator on top; written only with
     * --apply; and nothing left to do after that.
     */
    public function testItShowsThenTiesAndIsDone(): void
    {
        [$bia, $judge, $admin] = [$this->oldRow('bia'), $this->oldRow('Caio', 'event_manager'), $this->oldRow('dora', 'platform_admin')];
        $this->account(501, 'zzrbac_bia');
        $this->account(502, 'zzrbac_caio'); // Capital letters do not count.
        $this->account(503, 'zzrbac_dora');

        [$code, $shown] = $this->command();
        $this->assertSame(0, $code, $shown);
        $this->assertStringStartsWith("Trial: nothing is written.", $shown);
        $this->assertStringContainsString("To tie: 3\n"
            . "  row $admin, \"zzrbac_dora\" -> account 503, registered on 2010-03-04: PLATFORM ADMINISTRATOR, 1 active role\n"
            . "  row $judge, \"zzrbac_Caio\" -> account 502, registered on 2010-03-04: 1 active role\n"
            . "  row $bia, \"zzrbac_bia\" -> account 501, registered on 2010-03-04: 0 active roles\n", $shown);
        $this->assertSame([null, null, null], [$this->number($bia), $this->number($judge), $this->number($admin)]);

        [$code, $done] = $this->command('--apply');
        $this->assertSame(0, $code, $done);
        $this->assertStringContainsString('Tied now: 3', $done);
        $this->assertSame([501, 502, 503], [$this->number($bia), $this->number($judge), $this->number($admin)]);

        [$code, $again] = $this->command('--apply');
        $this->assertSame(0, $code);
        $this->assertStringContainsString("To tie: 0\n", $again);
        $this->assertStringContainsString('Nobody listed apart has an active role or a queue code.', $again);
    }

    /** Each reason not to trust a name. Nothing of it is written, even with --apply. */
    public function testDoubtfulRowsAreListedApart(): void
    {
        $this->account(500, 'zzrbac_admin');
        $this->oldRow('admin', 'platform_admin');
        $rows = [];

        $rows['no account'] = [$this->oldRow('nobody'), 'there is no forum account with this name'];
        $rows['another name for the database'] = [$this->oldRow('andre'), 'there is no forum account with this name'];
        $this->account(510, 'zzrbac_andré');
        $rows['robot'] = [$this->oldRow('robot'), 'a robot of the forum'];
        $this->account(511, 'zzrbac_robot', type: 2);
        $rows['switched off'] = [$this->oldRow('off'), 'switched off'];
        $this->account(512, 'zzrbac_off', type: 1);
        $rows['several'] = [$this->oldRow('twice'), 'more than one forum account matches: 513, 514'];
        $this->account(513, 'zzrbac_twice');
        $this->account(514, 'zzrbac_Twice');
        $rows['taken'] = [$this->oldRow('taken'), 'already belongs to the row ' . $this->user('owner')];
        $this->account(800000 + $this->user('owner'), 'zzrbac_taken');

        // The name may have changed hands: used here before the account existed.
        $rows['a score before it'] = [$score = $this->oldRow('score'), '(a score): the name may have changed hands'];
        $this->con->exec("INSERT INTO log (user, pagina, equipe, dados, data) VALUES ('zzrbac_SCORE', '96BR_X', 1, '{}', '2015-06-07 10:00:00')");
        $this->account(515, 'zzrbac_score', '2016-01-01');
        $rows['a role before it'] = [$this->oldRow('role', 'event_manager'), 'was registered on 2100-01-01, after the row was first used, on 2099-01-01 (a role)'];
        $this->account(516, 'zzrbac_role', '2100-01-01');
        $rows['the earlier of the two'] = [$both = $this->oldRow('both', 'event_manager'), 'on 2015-06-08 (a score)'];
        $this->con->exec("INSERT INTO log (user, pagina, equipe, dados, data) VALUES ('zzrbac_both', '96BR_X', 1, '{}', '2015-06-08 10:00:00')");
        $this->account(517, 'zzrbac_both', '2016-01-01');

        [$code, $printed] = $this->command('--apply');
        $this->assertSame(0, $code, $printed);
        $this->assertStringContainsString("To tie: 1\n", $printed);
        foreach ($rows as $case => [$row, $reason]) {
            $this->assertStringContainsString($reason, self::about($row, $printed), $case);
            $this->assertNull($this->number($row), $case);
        }
        $this->assertStringContainsString("--tie $score=515 --apply", self::about($score, $printed), 'how to confirm');
        $this->assertStringContainsString('ATTENTION: rows listed apart that have an active role or a queue code: 2.', $printed);
        $this->assertStringNotContainsString("--tie {$rows['robot'][0]}=", $printed);
    }

    public function testAVolunteersRecordWithAnotherAccountIsADoubt(): void
    {
        $row = $this->oldRow('bia');
        $this->account(501, 'zzrbac_bia');
        $this->con->prepare("INSERT INTO pessoa (codigo, nome, forum_user_id, user_id, origem, criado_em) VALUES ('zzrbac-link', 'Bia Inventada', 799777, ?, 'manual', NOW())")->execute([$row]);
        try {
            $this->assertStringContainsString("the volunteer's record of this row points to another account, 799777", self::about($row, $this->command()[1]));
        } finally {
            $this->con->exec("DELETE FROM pessoa WHERE codigo = 'zzrbac-link'");
        }
    }

    /** A team's code to use a queue is not a role, but its owner would miss it too. */
    public function testAQueueCodeCountsAsAnAccess(): void
    {
        $row = $this->oldRow('team');
        $this->con->prepare("UPDATE user SET permissions = '| index | 96BR_FILA_1_42 | 96BR_FILA_1_ADMIN | 00XX_FILA_1_42 |' WHERE user_id = ?")->execute([$row]);
        $printed = $this->command()[1];
        $this->assertStringContainsString('0 active roles, 1 queue code', self::about($row, $printed), 'only of an event that goes on, and not the old code of a manager');
        $this->assertStringContainsString('ATTENTION: rows listed apart that have an active role or a queue code: 1.', $printed);
    }

    /** With no administrator tied, nobody could put anything right on the site. */
    public function testItRefusesWhenNoAdministratorWouldBeTied(): void
    {
        $row = $this->oldRow('bia', 'event_manager');
        $this->account(501, 'zzrbac_bia');
        $this->oldRow('admin', 'platform_admin'); // no account
        [$code, $printed] = $this->command('--apply');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no platform administrator would be tied', $printed);
        $this->assertNull($this->number($row));
    }

    /** After it, a change of name and an account that is gone are shown, and nothing changes. */
    public function testTiedRowsToLookAt(): void
    {
        [$renamed, $gone] = [$this->user('ana'), $this->user('bia')];
        $this->account(800000 + $renamed, 'zzrbac_ana_maria');
        $printed = $this->command('--apply')[1];
        $this->assertStringContainsString('is now called "zzrbac_ana_maria"', self::about($renamed, $printed));
        $this->assertStringContainsString('no longer exists on the forum', self::about($gone, $printed));
        $this->assertSame([800000 + $renamed, 800000 + $gone], [$this->number($renamed), $this->number($gone)]);
    }

    // --- One row, by hand -------------------------------------------------------------------

    /** The way to confirm a doubtful row: it repeats the reason, and writes only with --apply. */
    public function testOneRowIsConfirmedByHand(): void
    {
        $row = $this->oldRow('role', 'event_manager');
        $this->account(516, 'zzrbac_role', '2100-01-01');
        [$code, $shown] = $this->command('--tie', "$row=516");
        $this->assertSame(0, $code, $shown);
        $this->assertStringContainsString("Row $row, \"zzrbac_role\": 1 active role.\nTo tie to the account 516, \"zzrbac_role\", registered on 2100-01-01.\nATTENTION: the account 516 was registered on", $shown);
        $this->assertStringContainsString('Trial: nothing was written', $shown);
        $this->assertNull($this->number($row));

        $other = $this->oldRow('other');
        $this->account(517, 'zzrbac_other');
        [$code, $done] = $this->command('--tie', "$row=516", '--apply');
        $this->assertSame([0, 516, null], [$code, $this->number($row), $this->number($other)], 'that row only: ' . $done);
        $this->assertStringContainsString('already tied', $this->command('--tie', "$row=516", '--apply')[1]);
    }

    /** Also for a row that was tied to the wrong account, and says so. */
    public function testATiedRowMayBeTiedToAnother(): void
    {
        $row = $this->user('ana');
        $this->account(520, 'zzrbac_ana_maria');
        [$code, $printed] = $this->command('--tie', "$row=520", '--apply');
        $this->assertSame(0, $code, $printed);
        $this->assertStringContainsString('ATTENTION: today it is tied to the account ' . (800000 + $row), $printed);
        $this->assertStringContainsString('ATTENTION: the names are different', $printed);
        $this->assertSame(520, $this->number($row));
    }

    public function testWhatCannotBeTiedByHandEither(): void
    {
        $row = $this->oldRow('ana');
        $owner = $this->user('owner');
        $this->account(800000 + $owner, 'zzrbac_owner');
        $this->account(521, 'zzrbac_robot', type: 2);
        $this->account(522, 'zzrbac_off', type: 1);
        foreach ([1 => 'Anonymous', 521 => 'a robot', 522 => 'switched off', 599 => 'there is no forum account 599', 800000 + $owner => "already belongs to the row $owner"] as $number => $reason) {
            [$code, $printed] = $this->command('--tie', "$row=$number", '--apply');
            $this->assertSame([1, null], [$code, $this->number($row)], $printed);
            $this->assertStringContainsString($reason, $printed);
        }
        $this->assertStringContainsString('There is no row 4000000000', $this->command('--tie', '4000000000=521')[1]);
    }

    public function testAnOptionThatDoesNotExistWritesNothing(): void
    {
        $row = $this->oldRow('dora', 'platform_admin');
        $this->account(503, 'zzrbac_dora');
        foreach ([['--aply'], ['--apply', '--tie'], ['--tie', "$row"], ['--tie', "$row=503", '--tie', "$row=503"], ['--apply', 'x']] as $options) {
            $this->assertSame(2, $this->command(...$options)[0], implode(' ', $options));
        }
        $this->assertNull($this->number($row));
    }

    /** A name with codes that move the cursor could make the terminal show another line than the real one. */
    public function testANameCannotPlayWithTheTerminal(): void
    {
        $row = $this->user('ana');
        $this->account(800000 + $row, "zzrbac_\e[2Jx");
        $printed = $this->command()[1];
        $this->assertStringNotContainsString("\e", $printed);
        $this->assertStringContainsString('"zzrbac_?[2Jx"', $printed);
    }
}
