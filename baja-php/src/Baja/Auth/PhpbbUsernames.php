<?php
declare(strict_types=1);

namespace Baja\Auth;

use Baja\Pessoa\Recusado;
use PDO;
use Throwable;

/**
 * The number of the forum account with a username (BAJAAPP-120), for HR's
 * page that connects an account to a person. Read-only.
 *
 * phpBB keeps each username twice: as it is shown, and "clean", in lower case
 * and without look-alike letters, which is what makes it unique. Here the
 * shown one has to match, upper and lower case aside. It never guesses: for
 * a name typed with other letters it finds nobody.
 */
final class PhpbbUsernames
{
    public function __construct(private ?PDO $pdo = null)
    {
    }

    /** @throws Recusado FORUM when the forum's database does not answer */
    public function idOf(string $username): ?int
    {
        $wanted = mb_strtolower(trim($username));
        if ($wanted === '') {
            return null;
        }
        try {
            // phpBB stores usernames already escaped for HTML.
            $query = $this->pdo()->prepare('SELECT user_id, username FROM phpbb_users WHERE LOWER(username) = ?');
            $query->execute([htmlspecialchars($wanted, ENT_COMPAT, 'UTF-8')]);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            // Not the original error: it may quote the query's values.
            error_log('PhpbbUsernames: the forum database did not answer (' . $e::class . ')');
            throw new Recusado(Recusado::FORUM, 'Não consegui consultar o fórum agora. Tente de novo em alguns minutos.');
        }
        return count($rows) === 1 ? (int) $rows[0]['user_id'] : null;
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
