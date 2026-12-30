<?php
declare(strict_types=1);

namespace Baja\Auth;

use Baja\Pessoa\Recusado;
use PDO;
use Throwable;

/**
 * Forum accounts by their name, and names by their number: for whoever becomes
 * a user here (UserAccounts), and for HR's page that connects an account to a
 * person (BAJAAPP-120). Read-only.
 *
 * phpBB keeps each username twice: as it is shown, and "clean", in lower case
 * and without look-alike letters, which is what makes it unique. Here the
 * shown one has to match, upper and lower case aside. It never guesses: for
 * a name typed with other letters it finds nobody.
 */
final class PhpbbUsernames implements ForumAccounts
{
    /** phpbb_users.user_type of accounts that are people's and in use: normal, and founder. */
    private const PEOPLE = [0, 3];

    public function __construct(private ?PDO $pdo = null)
    {
    }

    /** @throws Recusado FORUM when the forum's database does not answer */
    public function idOf(string $username): ?int
    {
        $rows = $this->named($username);
        return count($rows) === 1 ? (int) $rows[0]['user_id'] : null;
    }

    public function accountNamed(string $username): ?ForumAccount
    {
        $rows = $this->named($username);
        return count($rows) === 1 && in_array((int) $rows[0]['user_type'], self::PEOPLE, true)
            ? new ForumAccount((int) $rows[0]['user_id'], self::shown($rows[0]['username']))
            : null;
    }

    public function namesOf(array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($numbers), '?'));
        $names = [];
        foreach ($this->rows("SELECT user_id, username FROM phpbb_users WHERE user_id IN ($marks)", array_values($numbers)) as $row) {
            $names[(int) $row['user_id']] = self::shown($row['username']);
        }
        return $names;
    }

    /** @return list<array<string, mixed>> */
    private function named(string $username): array
    {
        $wanted = mb_strtolower(trim($username));
        return $wanted === '' ? [] : $this->rows(
            'SELECT user_id, username, user_type FROM phpbb_users WHERE LOWER(username) = ?',
            [htmlspecialchars($wanted, ENT_COMPAT, 'UTF-8')], // phpBB stores usernames already escaped for HTML.
        );
    }

    private static function shown(mixed $stored): string
    {
        return html_entity_decode((string) $stored, ENT_QUOTES, 'UTF-8');
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $values): array
    {
        try {
            $query = $this->pdo()->prepare($sql);
            $query->execute($values);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            // Not the original error: it may quote the query's values.
            error_log('PhpbbUsernames: the forum database did not answer (' . $e::class . ')');
            throw new Recusado(Recusado::FORUM, 'Não consegui consultar o fórum agora. Tente de novo em alguns minutos.');
        }
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $c = SessionStore::requireEnv('PHPBB_DB_HOST', 'PHPBB_DB_PORT', 'PHPBB_DB_NAME', 'PHPBB_DB_USER', 'PHPBB_DB_PASS');
            $this->pdo = new PDO("mysql:host={$c['PHPBB_DB_HOST']};port={$c['PHPBB_DB_PORT']};dbname={$c['PHPBB_DB_NAME']};charset=utf8mb4", $c['PHPBB_DB_USER'], $c['PHPBB_DB_PASS'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return $this->pdo;
    }
}
