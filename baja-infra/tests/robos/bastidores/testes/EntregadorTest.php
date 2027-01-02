<?php
declare(strict_types=1);

namespace Robos\Testes;

use Baja\Pessoa\Recusado;
use Baja\Tests\Voluntario\CarteiroDeTeste;
use Baja\Voluntario\Email\Modelos;
use Robos\Entregador;
use Robos\Robo;

/**
 * The robots' own sender of e-mails. What happens to it when the database
 * refuses something, as in a deadlock?
 *
 * A trigger stands for the database that refuses: the next @recusas changes of
 * the queue fail, with the same error as a real deadlock.
 */
final class EntregadorTest extends ComBanco
{
    private CarteiroDeTeste $carteiro;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('VOLUNTARIO_EMAIL_PERMITIDOS=@robos.invalid');
        $this->carteiro = new CarteiroDeTeste();
        $ana = $this->voluntario('robo-003', 'robo-003@robos.invalid', 'Robô Três');
        $this->banco->executar('DELETE FROM voluntario_email'); // What the registration itself put there.
        $this->s->fila->colocar('teste:ana', Modelos::CONTA_LIGADA, Robo::PROGRAMA, $ana, ['esperar' => 30]);
        $this->banco->con->exec("CREATE TRIGGER recusar BEFORE UPDATE ON voluntario_email FOR EACH ROW BEGIN IF @recusas > 0 THEN SET @recusas = @recusas - 1; SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213; END IF; END");
    }

    protected function tearDown(): void
    {
        putenv('VOLUNTARIO_EMAIL_PERMITIDOS');
        if (isset($this->banco)) {
            $this->banco->con->exec('DROP TRIGGER IF EXISTS recusar');
            $this->banco->con->exec('SET @recusas = NULL');
        }
        parent::tearDown();
    }

    /** Refused once: the robots would wait in vain for every e-mail after it if this stopped here. It goes on, and the message goes once. */
    public function testGoesOnAfterADeadlock(): void
    {
        $this->banco->con->exec('SET @recusas = 1');
        self::assertSame(1, $this->ate(2));
        self::assertSame(['robo-003@robos.invalid'], array_column($this->carteiro->enviados, 'para'));
        self::assertSame('enviado', $this->estado());
    }

    /** The season ends just when the database refuses. The last message is not forgotten. */
    public function testTheLastTurnAlsoBeginsAgain(): void
    {
        $this->banco->con->exec('SET @recusas = 1');
        self::assertSame(1, $this->ate(0));
    }

    /** Refused every time: something is wrong, and the report of the season must say so. Nothing is lost. */
    public function testGivesUpWhenItNeverWorks(): void
    {
        $this->banco->con->exec('SET @recusas = 1000');
        try {
            $this->ate(0);
            self::fail('It should have stopped.');
        } catch (Recusado $e) {
            self::assertSame(Recusado::BANCO, $e->motivo);
            self::assertSame(['pendente', []], [$this->estado(), $this->carteiro->enviados]);
        }
    }

    /** Sends until it was asked this many times whether to stop. */
    private function ate(int $vezes): int
    {
        return (new Entregador($this->s, $this->carteiro))->ate(static function () use (&$vezes): bool {
            return $vezes-- <= 0;
        });
    }

    private function estado(): string
    {
        return (string) $this->banco->valor("SELECT estado FROM voluntario_email WHERE chave = 'teste:ana'");
    }
}
