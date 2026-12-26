<?php
declare(strict_types=1);

namespace Baja\Auth;

use Baja\Pessoa\ContaForum;
use Baja\Pessoa\ContasForum;
use Baja\Pessoa\Recusado;
use PDO;
use Throwable;

/**
 * Forum accounts, read from phpBB's own tables (BAJAAPP-119). Read-only.
 *
 * WHEN IS AN ADDRESS CONFIRMED? phpBB does not write it down. What it has is
 * a setting: with "account activation: by user" (require_activation = 1) and
 * e-mail switched on, a new account, or one that changes its address, stays
 * inactive until the link sent to that address is opened. So with that
 * setting an ACTIVE account proves the address. With any other setting it
 * proves nothing. Neither does a founder's: phpBB never asks them again.
 * The setting may have been different when an old account was made, so the
 * day it was made comes too, and each program says since when it counts.
 *
 * The forum's CPF field is not read here, nor anywhere: nobody checks it.
 */
final class PhpbbContas implements ContasForum
{
    private const ANONIMO = 1;
    private const NORMAL = 0;
    private const FUNDADOR = 3;

    /** @param PDO|null $pdo for tests; otherwise it connects with the PHPBB_DB_* settings on the first use */
    public function __construct(private ?PDO $pdo = null)
    {
    }

    public function buscar(int $forumUserId): ?ContaForum
    {
        if ($forumUserId <= self::ANONIMO) {
            return null;
        }
        try {
            $comando = $this->pdo()->prepare('SELECT user_id, username, user_email, user_type, user_regdate FROM phpbb_users WHERE user_id = ?');
            $comando->execute([$forumUserId]);
            $conta = $comando->fetch(PDO::FETCH_ASSOC);
            if ($conta === false || !in_array((int) $conta['user_type'], [self::NORMAL, self::FUNDADOR], true)) {
                return null;
            }
            $ajustes = $this->pdo()->query("SELECT config_name, config_value FROM phpbb_config WHERE config_name IN ('require_activation', 'email_enable')")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {
            // Not the original error: it may quote the query's values.
            error_log('PhpbbContas: the forum database did not answer (' . $e::class . ')');
            throw new Recusado(Recusado::FORUM, 'Não consegui consultar o fórum agora. Tente de novo em alguns minutos.');
        }
        return new ContaForum(
            (int) $conta['user_id'],
            html_entity_decode((string) $conta['username'], ENT_QUOTES, 'UTF-8'), // phpBB stores names already escaped for HTML.
            (string) $conta['user_email'],
            (int) $conta['user_type'] === self::NORMAL && ($ajustes['require_activation'] ?? '') === '1' && ($ajustes['email_enable'] ?? '') === '1',
            (int) $conta['user_regdate'] > 0 ? date('Y-m-d', (int) $conta['user_regdate']) : null
        );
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
