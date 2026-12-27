<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Auth\PhpbbContas;
use Baja\Pessoa\Recusado;
use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Reading forum accounts (BAJAAPP-119).
 *
 * THE QUESTION THAT MATTERS: did the forum make this account prove its
 * address? If the answer is wrongly "yes", anybody could register with
 * somebody else's address and get their record.
 *
 * The tables here are TEMPORARY, with the few columns that are read: they
 * exist only in this connection, and the real forum is not touched.
 */
#[Group('voluntarios')]
final class PhpbbContasTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $motivo = WritableTestDatabase::whyUnavailable();
        if ($motivo !== null) {
            $this->markTestSkipped($motivo);
        }
        $this->pdo = WritableTestDatabase::separatePdo();
        $this->pdo->exec("CREATE TEMPORARY TABLE phpbb_users (user_id INT PRIMARY KEY, username VARCHAR(255), user_email VARCHAR(100), user_type TINYINT, user_regdate INT)");
        $this->pdo->exec("CREATE TEMPORARY TABLE phpbb_config (config_name VARCHAR(190) PRIMARY KEY, config_value VARCHAR(190))");
        // Types: 0 normal, 1 not activated, 2 a robot, 3 the founder. Account 1 is "anonymous".
        $this->pdo->exec("INSERT INTO phpbb_users VALUES (1, 'Anonymous', '', 2, 0), (50, 'Ana &amp; Bia', 'ana@exemplo.invalid', 0, " . strtotime('2017-03-16 23:59:59') . "), (51, 'inativa', 'x@exemplo.invalid', 1, 0), (52, 'robo', 'x@exemplo.invalid', 2, 0), (53, 'fundador', 'f@exemplo.invalid', 3, 0)");
        $this->ajustar('1', '1');
    }

    private function ajustar(string $ativacao, string $email): void
    {
        $this->pdo->exec("REPLACE INTO phpbb_config VALUES ('require_activation', '$ativacao'), ('email_enable', '$email')");
    }

    public function testWhoIsAnAccount(): void
    {
        $contas = new PhpbbContas($this->pdo);
        $ana = $contas->buscar(50);
        $this->assertSame([50, 'Ana & Bia', 'ana@exemplo.invalid', true, '2017-03-16'], [$ana->id, $ana->usuario, $ana->email, $ana->emailConfirmado, $ana->criadaEm]);
        foreach ([0, 1, 51, 52, 99] as $id) {
            $this->assertNull($contas->buscar($id), "account $id");
        }
        $this->assertFalse($contas->buscar(53)->emailConfirmado, 'the forum never asks the founder to confirm');
        $this->assertNull($contas->buscar(53)->criadaEm, 'the forum does not say when');
    }

    /** Activation settings of phpBB: 0 none, 1 by the user (by e-mail), 2 by an administrator, 3 closed. Only 1, with e-mail switched on, proves anything. */
    public function testWhenTheAddressIsConfirmed(): void
    {
        foreach ([['0', '1', false], ['1', '1', true], ['2', '1', false], ['3', '1', false], ['1', '0', false], ['1', '', false]] as [$ativacao, $email, $confirmada]) {
            $this->ajustar($ativacao, $email);
            $this->assertSame($confirmada, (new PhpbbContas($this->pdo))->buscar(50)->emailConfirmado, "require_activation=$ativacao, email_enable=$email");
        }
        $this->pdo->exec('DELETE FROM phpbb_config');
        $this->assertFalse((new PhpbbContas($this->pdo))->buscar(50)->emailConfirmado);
    }

    /** The forum's database is down: say "try again", not "no such account". */
    public function testTheForumDoesNotAnswer(): void
    {
        $this->expectErrorLog();
        $this->pdo->exec('DROP TEMPORARY TABLE phpbb_users');
        try {
            (new PhpbbContas($this->pdo))->buscar(50);
            $this->fail('It should have been refused.');
        } catch (Recusado $e) {
            $this->assertSame(Recusado::FORUM, $e->motivo);
        }
    }
}
