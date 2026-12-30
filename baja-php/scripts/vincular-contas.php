<?php
declare(strict_types=1);

/**
 * Ties each row of `user` to its forum account (docs/rbac.md, "Whose row is it").
 *
 * A row that is tied to no account gives no access to anybody. From baja-infra/,
 * first to see what it would do, then to do it:
 *
 *   docker compose exec baja-app php scripts/vincular-contas.php
 *   docker compose exec baja-app php scripts/vincular-contas.php --apply
 *
 * It ties a row to the account with the same name, unless something says that
 * the name may have changed hands. Those rows are listed apart, each with the
 * reason. Whoever knows the person confirms them, one per run:
 *
 *   docker compose exec baja-app php scripts/vincular-contas.php --tie 40=812
 *   docker compose exec baja-app php scripts/vincular-contas.php --tie 40=812 --apply
 *
 * where 40 is the row (user.user_id) and 812 the account (phpbb_users.user_id).
 * The same option gives access back to somebody who lost it.
 *
 * It may run at any time, and changes nothing twice. Nothing is written without
 * --apply, and nothing at all on the forum.
 *
 * ON PURPOSE IN ONE FILE, with plain SQL and none of our classes but the
 * database connection: it has to run on the server before the release that
 * needs it, beside the code of the release before.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/config.php';

date_default_timezone_set('America/Sao_Paulo'); // As the site, for the days shown.

const ANONYMOUS = 1;
/** phpbb_users.user_type */
const NORMAL = 0;
const SWITCHED_OFF = 1;
const ROBOT = 2;

$stop = static function (string $why, int $code = 1): never {
    fwrite(STDERR, $why . "\n");
    exit($code);
};

// ---- What was asked ---------------------------------------------------------

$apply = false;
$tie = null;
for ($options = array_slice($argv, 1); $options !== [];) {
    $option = array_shift($options);
    if ($option === '--apply' && !$apply) {
        $apply = true;
    } elseif ($option === '--tie' && $tie === null && preg_match('/^([1-9]\d{0,9})=([1-9]\d{0,9})$/D', $options[0] ?? '', $found) === 1) {
        array_shift($options);
        $tie = ['row' => (int) $found[1], 'account' => (int) $found[2]];
    } else {
        $stop("Options: --apply, and --tie ROW=ACCOUNT (once, with two numbers). Without --apply nothing is written.", 2);
    }
}

// ---- What there is ----------------------------------------------------------

$db = \Propel\Runtime\Propel::getWriteConnection('resultados');
$rowsOf = static function (string $sql, array $values = []) use ($db): array {
    $query = $db->prepare($sql);
    $query->execute($values);
    return $query->fetchAll(PDO::FETCH_ASSOC);
};
$forum = (string) getenv('PHPBB_DB_NAME');
preg_match('/^\w+$/D', $forum) === 1 || $stop('PHPBB_DB_NAME is missing: run this inside the baja-app container.', 2);
$rowsOf("SHOW COLUMNS FROM user LIKE 'forum_user_id'") !== [] || $stop('The column user.forum_user_id does not exist yet: run the migration 1799650000 first.', 2);

/** Capital letters do not count, accents do, as on the forum. */
$same = static fn(string $name): string => mb_strtolower($name, 'UTF-8');
/** Names come from people: nothing in one may move the terminal's cursor. */
$shown = static fn(?string $name): string => '"' . preg_replace('/\p{C}/u', '?', (string) $name) . '"';
$day = static fn(int $moment): string => date('Y-m-d', $moment);

/** @var array<int, array{name: string, type: int, registered: int}> $accounts by number */
$accounts = [];
/** @var array<string, array<int, true>> $numbersByName */
$numbersByName = [];
foreach ($rowsOf("SELECT user_id, username, user_type, user_regdate FROM `$forum`.phpbb_users") as $a) {
    $number = (int) $a['user_id'];
    $name = html_entity_decode((string) $a['username'], ENT_QUOTES, 'UTF-8'); // phpBB stores names escaped for HTML.
    $accounts[$number] = ['name' => $name, 'type' => (int) $a['user_type'], 'registered' => (int) $a['user_regdate']];
    // Escaped too: that is how such a name used to be stored here.
    $numbersByName[$same($name)][$number] = $numbersByName[$same((string) $a['username'])][$number] = true;
}

// The first time each row was used, to compare with the day of the account.
/** @var array<string, int> $firstScore by name */
$firstScore = [];
foreach ($rowsOf('SELECT CONVERT(user USING utf8mb4) COLLATE utf8mb4_bin AS name, UNIX_TIMESTAMP(MIN(data)) AS moment FROM log WHERE user IS NOT NULL AND data IS NOT NULL GROUP BY 1') as $l) {
    $name = $same((string) $l['name']);
    $firstScore[$name] = min($firstScore[$name] ?? PHP_INT_MAX, (int) $l['moment']);
}
$firstRole = array_column($rowsOf('SELECT user_id, UNIX_TIMESTAMP(MIN(granted_at)) AS moment FROM user_role GROUP BY user_id'), 'moment', 'user_id');

$active = 'g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > NOW())';
$roles = array_column($rowsOf("SELECT g.user_id, COUNT(*) AS many FROM user_role g WHERE $active GROUP BY g.user_id"), 'many', 'user_id');
$admins = array_column($rowsOf("SELECT DISTINCT g.user_id FROM user_role g JOIN role r ON r.role_id = g.role_id WHERE $active AND r.code = 'platform_admin'"), 'user_id', 'user_id');

// The volunteers' records came in a later release than the roles.
$volunteers = $rowsOf("SHOW TABLES LIKE 'pessoa'") === [] ? []
    : array_column($rowsOf('SELECT user_id, forum_user_id FROM pessoa WHERE user_id IS NOT NULL AND forum_user_id IS NOT NULL'), 'forum_user_id', 'user_id');

$openEvents = array_column($rowsOf('SELECT evento_id FROM evento WHERE COALESCE(finalizado, 0) = 0'), 'evento_id', 'evento_id');
/** The codes that let a team use a queue ({EVT}_FILA_{n}_{team}) in events that are not over: not roles, but an access too. */
$queueCodes = static fn(?string $codes): int => count(array_filter(
    array_map('trim', explode('|', (string) $codes)),
    static fn(string $code): bool => preg_match('/^([^_]+)_FILA_[^_]+_(?!ADMIN$)[^_]+$/D', $code, $found) === 1 && isset($openEvents[$found[1]])
));

/** @var array<int, array{name: string, account: ?int, roles: int, codes: int, admin: bool}> $rows */
$rows = [];
foreach ($rowsOf('SELECT user_id, username, permissions, forum_user_id FROM user ORDER BY username, user_id') as $u) {
    $id = (int) $u['user_id'];
    $rows[$id] = [
        'name' => (string) $u['username'],
        'account' => $u['forum_user_id'] === null ? null : (int) $u['forum_user_id'],
        'roles' => (int) ($roles[$id] ?? 0),
        'codes' => $queueCodes($u['permissions']),
        'admin' => isset($admins[$id]),
    ];
}
/** @var array<int, int> $rowOfAccount the row by the account's number */
$rowOfAccount = array_flip(array_filter(array_map(static fn(array $row): ?int => $row['account'], $rows)));

// ---- Whose is each row? -----------------------------------------------------

/** What makes it impossible for this row to be of this account; null when it may be. */
$impossible = static function (int $id, int $number) use ($accounts, $rowOfAccount, $rows, $shown): ?string {
    $account = $accounts[$number] ?? null;
    $owner = $rowOfAccount[$number] ?? $id;
    return match (true) {
        $account === null => "there is no forum account $number",
        $number === ANONYMOUS || $account['type'] === ROBOT => "the account $number is " . ($number === ANONYMOUS ? 'the forum\'s "Anonymous"' : 'a robot of the forum'),
        $account['type'] === SWITCHED_OFF => "the account $number is switched off on the forum",
        $owner !== $id => "the account $number already belongs to the row $owner, " . $shown($rows[$owner]['name']),
        default => null,
    };
};
/** @return list<string> what makes it doubtful */
$doubts = static function (int $id, int $number) use ($accounts, $rows, $firstScore, $firstRole, $volunteers, $same, $day): array {
    $doubts = [];
    $score = $firstScore[$same($rows[$id]['name'])] ?? null;
    $role = isset($firstRole[$id]) ? (int) $firstRole[$id] : null;
    $first = min($score ?? PHP_INT_MAX, $role ?? PHP_INT_MAX);
    if ($first < $accounts[$number]['registered']) {
        $doubts[] = "the account $number was registered on " . $day($accounts[$number]['registered']) . ', after the row was first used, on '
            . $day($first) . ($first === $score ? ' (a score)' : ' (a role)') . ': the name may have changed hands';
    }
    if (isset($volunteers[$id]) && (int) $volunteers[$id] !== $number) {
        $doubts[] = "the volunteer's record of this row points to another account, {$volunteers[$id]}";
    }
    return $doubts;
};
$access = static fn(array $row): string => implode(', ', array_filter([
    $row['admin'] ? 'PLATFORM ADMINISTRATOR' : null,
    $row['roles'] . ($row['roles'] === 1 ? ' active role' : ' active roles'),
    $row['codes'] > 0 ? $row['codes'] . ($row['codes'] === 1 ? ' queue code' : ' queue codes') : null,
]));
$describe = static fn(int $number): string => "account $number, " . $shown($accounts[$number]['name']) . ', registered on ' . $day($accounts[$number]['registered']);

/** Writes the ties, all or none. @param array<int, int> $ties the account by row */
$write = static function (array $ties) use ($db, $rows, $stop): void {
    $db->beginTransaction();
    try {
        // Only while the row is as it was shown.
        $update = $db->prepare('UPDATE user SET forum_user_id = ? WHERE user_id = ? AND forum_user_id <=> ?');
        foreach ($ties as $id => $number) {
            $update->execute([$number, $id, $rows[$id]['account']]);
            $update->rowCount() === 1 || throw new RuntimeException("the row $id changed meanwhile");
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        $stop('Nothing was written: ' . $error->getMessage());
    }
};

// ---- One row, by hand -------------------------------------------------------

if ($tie !== null) {
    ['row' => $id, 'account' => $number] = $tie;
    isset($rows[$id]) || $stop("There is no row $id in the user table.");
    echo "Row $id, " . $shown($rows[$id]['name']) . ': ' . $access($rows[$id]) . ".\n";
    if ($rows[$id]['account'] === $number) {
        echo "It is already tied to the account $number. Nothing to do.\n";
        exit(0);
    }
    $why = $impossible($id, $number);
    $why === null || $stop("It cannot be tied: $why.");
    echo 'To tie to the ' . $describe($number) . ".\n";
    if ($rows[$id]['account'] !== null) {
        echo "ATTENTION: today it is tied to the account {$rows[$id]['account']}, which loses it.\n";
    }
    if ($same($accounts[$number]['name']) !== $same($rows[$id]['name'])) {
        echo "ATTENTION: the names are different.\n";
    }
    foreach ($doubts($id, $number) as $doubt) {
        echo "ATTENTION: $doubt.\n";
    }
    if ($apply) {
        $write([$id => $number]);
    }
    echo $apply ? "Tied.\n" : "Trial: nothing was written. If this is the same person, run it again with --apply.\n";
    exit(0);
}

// ---- All of them ------------------------------------------------------------

/** @var array<int, int> $ties the account by row */
$ties = [];
/** @var array<int, array{why: string, account: ?int}> $apart by row; account: the one to confirm, when there is just one */
$apart = [];
$tied = 0;
$look = [];
foreach ($rows as $id => $row) {
    if ($row['account'] !== null) {
        $tied++;
        $account = $accounts[$row['account']] ?? null;
        if ($account === null) {
            $look[$id] = "its account {$row['account']} no longer exists on the forum";
        } elseif ($same($account['name']) !== $same($row['name'])) {
            $look[$id] = "its account {$row['account']} is now called " . $shown($account['name']);
        }
        continue;
    }
    $numbers = $row['name'] === '' ? [] : array_keys($numbersByName[$same($row['name'])] ?? []);
    if (count($numbers) !== 1) {
        $apart[$id] = ['why' => $numbers === [] ? 'there is no forum account with this name' : 'more than one forum account matches: ' . implode(', ', $numbers), 'account' => null];
        continue;
    }
    $why = $impossible($id, $numbers[0]);
    $why ??= in_array($numbers[0], $ties, true) ? "the row " . array_search($numbers[0], $ties, true) . " would be tied to the same account, $numbers[0]" : null;
    if ($why !== null) {
        $apart[$id] = ['why' => $why, 'account' => null];
    } elseif (($doubt = $doubts($id, $numbers[0])) !== []) {
        $apart[$id] = ['why' => implode('; ', $doubt), 'account' => $numbers[0]];
    } else {
        $ties[$id] = $numbers[0];
    }
}

// Platform administrators first, then who has roles, then the others.
$order = static fn(int $a, int $b): int => [$rows[$b]['admin'], $rows[$b]['roles'] > 0] <=> [$rows[$a]['admin'], $rows[$a]['roles'] > 0] ?: strcmp($rows[$a]['name'], $rows[$b]['name']);
uksort($ties, $order);
uksort($apart, $order);

echo $apply ? "" : "Trial: nothing is written. Use --apply to write.\n\n";
echo 'To tie: ' . count($ties) . "\n";
foreach ($ties as $id => $number) {
    echo "  row $id, " . $shown($rows[$id]['name']) . ' -> ' . "account $number, registered on " . $day($accounts[$number]['registered']) . ': ' . $access($rows[$id]) . "\n";
}
echo "\nListed apart, not tied: " . count($apart) . "\n";
foreach ($apart as $id => ['why' => $why, 'account' => $number]) {
    echo "  row $id, " . $shown($rows[$id]['name']) . ': ' . $access($rows[$id]) . "\n      $why\n";
    echo $number === null ? '' : "      if it is the same person: --tie $id=$number --apply\n";
}
echo "\nTied before: $tied\n";
foreach ($look as $id => $why) {
    echo "  row $id, " . $shown($rows[$id]['name']) . ': ' . $access($rows[$id]) . "\n      $why\n";
}

if ($apply && $ties !== []) {
    $admin = array_filter($rows, static fn(array $row, int $id): bool => $row['admin'] && (isset($ties[$id]) || ($row['account'] !== null && isset($accounts[$row['account']]))), ARRAY_FILTER_USE_BOTH);
    $admin !== [] || $stop("\nNothing was written: no platform administrator would be tied, and nobody could give access to the others.\nConfirm an administrator first, with --tie.");
    $write($ties);
}
echo $apply ? "\nTied now: " . count($ties) . "\n" : "\n";
$waiting = count(array_filter(array_intersect_key($rows, $apart), static fn(array $row): bool => $row['roles'] > 0 || $row['codes'] > 0));
echo $waiting === 0
    ? "Nobody listed apart has an active role or a queue code.\n"
    : "ATTENTION: rows listed apart that have an active role or a queue code: $waiting. They give no access until they are confirmed with --tie.\n";
