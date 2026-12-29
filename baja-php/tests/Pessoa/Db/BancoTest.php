<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Pessoa\Recusado;
use Baja\Tests\Support\OutraConexao;
use Baja\Tests\Voluntario\Db\VoluntarioDbTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Two transactions in each other's way (BAJAAPP-119).
 *
 * WHAT A DEADLOCK IS. A transaction holds each row it changed until it ends.
 *
 *     we change Ana                 another process changes Bia
 *     we want Bia: wait for it      it wants Ana: waits for us
 *
 * Neither can ever go on. MySQL sees it, and cancels one of the two: all it
 * had written is gone. Nobody did anything wrong, and doing it again works.
 * It happens to volunteers who send the form at the same instant, and they
 * used to get an "Erro interno".
 *
 * So Banco::transacao() starts again by itself, up to 3 times. These tests
 * use a second process with a connection of its own, and make a real
 * deadlock each time. MySQL cancels the one that wrote less, so the other
 * process also changes 30 more people: the one cancelled is always ours.
 */
#[Group('voluntarios')]
final class BancoTest extends VoluntarioDbTestCase
{
    private int $caio;
    private int $ana;
    private int $bia;
    private ?OutraConexao $outra = null;
    /** How many times the work began. */
    private int $vezes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->caio, $this->ana, $this->bia] = [$this->pessoa('Caio Teste'), $this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        for ($i = 0; $i < 30; $i++) {
            $this->pessoa('Peso Teste'); // They come after Bia, so "from Bia on" is Bia and these.
        }
        $this->con->exec('SET SESSION innodb_lock_wait_timeout = 5'); // So that a mistake here fails, instead of waiting for minutes.
    }

    protected function tearDown(): void
    {
        $this->outra?->largar();
        $this->con->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        parent::tearDown();
    }

    /** Changes Ana and then Bia. The first $impasses times, the other process is in the middle of changing them the other way round. */
    private function mexer(int $impasses): string
    {
        $this->outra?->largar();
        $this->outra = null;
        if (++$this->vezes <= $impasses) {
            $this->outra = new OutraConexao("UPDATE pessoa SET apelido = 'outra' WHERE pessoa_id >= $this->bia", "UPDATE pessoa SET apelido = 'outra' WHERE pessoa_id = $this->ana");
        }
        $this->anotar($this->ana);
        $this->outra?->pedir();
        $this->anotar($this->bia);
        return 'pronto';
    }

    private function anotar(int $pessoa): void
    {
        $this->banco->executar("UPDATE pessoa SET apelido = CONCAT(COALESCE(apelido, ''), 'x') WHERE pessoa_id = ?", [$pessoa]);
    }

    /** @return array<int, ?string> one "x" for each time something was written about Ana and about Bia, and stayed */
    private function escrito(): array
    {
        return $this->banco->coluna('SELECT apelido FROM pessoa WHERE pessoa_id IN (?, ?) ORDER BY pessoa_id', [$this->ana, $this->bia]);
    }

    /** One deadlock. The work begins again, the caller gets its answer, and everything is written once. */
    public function testItStartsAgain(): void
    {
        $this->assertSame('pronto', $this->banco->transacao(fn() => $this->mexer(1)));
        $this->assertSame([2, ['x', 'x']], [$this->vezes, $this->escrito()]);
    }

    /** Three deadlocks in a row still work. With a fourth it gives up: the caller gets the error, and nothing was written. */
    public function testUpToThreeTimes(): void
    {
        $this->banco->transacao(fn() => $this->mexer(3));
        $this->assertSame([4, ['x', 'x']], [$this->vezes, $this->escrito()]);

        $this->vezes = 0;
        $this->recusa(Recusado::BANCO, fn() => $this->banco->transacao(fn() => $this->mexer(99)));
        $this->assertSame([4, ['x', 'x']], [$this->vezes, $this->escrito()], 'the first time and three more');
    }

    /** Only a deadlock. Any other error, from the database or not, is told at once. */
    public function testOtherErrorsAreNotRepeated(): void
    {
        $codigo = $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$this->bia]);
        foreach ([Recusado::BANCO => fn() => $this->banco->executar('UPDATE pessoa SET codigo = ? WHERE pessoa_id = ?', [$codigo, $this->ana]), Recusado::ESTADO => fn() => throw new Recusado(Recusado::ESTADO, 'Não.')] as $motivo => $falhar) {
            $this->vezes = 0;
            $this->recusa($motivo, fn() => $this->banco->transacao(function () use ($falhar): void {
                $this->vezes++;
                $this->anotar($this->ana);
                $falhar();
            }));
            $this->assertSame([1, [null, null]], [$this->vezes, $this->escrito()], $motivo);
        }
    }

    /** One transaction inside another. What the outer one wrote is gone too, so it is the outer one that starts again. */
    public function testOnlyTheOutermostStartsAgain(): void
    {
        $fora = 0;
        $this->banco->transacao(function () use (&$fora): void {
            $fora++;
            $this->anotar($this->caio);
            $this->banco->transacao(fn() => $this->mexer(1));
        });
        $this->assertSame([2, 2, 'x', ['x', 'x']], [$fora, $this->vezes, $this->banco->valor('SELECT apelido FROM pessoa WHERE pessoa_id = ?', [$this->caio]), $this->escrito()]);
    }

    /**
     * Code inside catches the error and goes on writing, as if only one step
     * had failed. MySQL already ended the transaction, so that write would
     * stay by itself: half a form. It is refused, and all of it starts again.
     */
    public function testAnErrorThatWasCaughtOnTheWay(): void
    {
        $this->banco->transacao(function (): void {
            try {
                $this->mexer(1);
            } catch (Recusado) {
            }
            if ($this->vezes === 1) {
                $this->recusa(Recusado::BANCO, fn() => $this->anotar($this->ana));
            }
        });
        $this->assertSame([2, ['x', 'x']], [$this->vezes, $this->escrito()]);

        $this->vezes = 0;
        $this->banco->transacao(function (): void {
            try {
                $this->mexer(1);
            } catch (Recusado) { // And then nothing else: the work looks finished.
            }
        });
        $this->assertSame([2, ['xx', 'xx']], [$this->vezes, $this->escrito()]);
    }

    /**
     * The same deadlock, but in code of the application that uses the
     * connection without Banco, as giving a role does: the error comes as it
     * is. And something still reads after it, which makes Propel lose count of
     * its transactions. The next transaction must be a real one: here it
     * fails, so what it wrote must go.
     */
    public function testADeadlockOutsideThisClass(): void
    {
        $this->banco->transacao(function (): void {
            if (++$this->vezes === 1) {
                $this->outra = new OutraConexao("UPDATE pessoa SET apelido = 'outra' WHERE pessoa_id >= $this->bia", "UPDATE pessoa SET apelido = 'outra' WHERE pessoa_id = $this->ana");
            } else {
                $this->outra?->largar();
                $this->outra = null;
            }
            $this->anotar($this->ana);
            $this->outra?->pedir();
            try {
                $this->con->exec("UPDATE pessoa SET apelido = 'x' WHERE pessoa_id = $this->bia");
            } finally {
                $this->con->query('SELECT 1')->fetchAll();
            }
        });
        $this->assertSame([2, ['x', 'x']], [$this->vezes, $this->escrito()]);
        $this->recusa(Recusado::ESTADO, fn() => $this->banco->transacao(function (): void {
            $this->anotar($this->ana);
            throw new Recusado(Recusado::ESTADO, 'Não.');
        }));
        $this->assertSame(['x', 'x'], $this->escrito());
    }

    /** A command opened the transaction itself, to undo everything after a simulation. It gets the error: what it did before is gone, and only it knows how to begin again. */
    public function testNotInsideATransactionOfACommand(): void
    {
        $this->con->beginTransaction();
        try {
            $this->recusa(Recusado::BANCO, fn() => $this->banco->transacao(fn() => $this->mexer(1)));
        } finally {
            $this->con->rollBack();
        }
        $this->assertSame([1, [null, null]], [$this->vezes, $this->escrito()]);
    }
}
