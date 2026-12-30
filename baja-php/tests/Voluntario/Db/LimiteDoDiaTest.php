<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Tests\Unit\Util\ServidorFalso;
use Baja\Util\Entrega;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\EmailsComando;
use Baja\Voluntario\Email\Carteiro;
use Baja\Voluntario\Email\CarteiroSmtp;
use Baja\Voluntario\Email\EstadoServico;
use Baja\Voluntario\Email\Modelos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The e-mail service and the limit of a day (BAJAAPP-158).
 *
 * WHY IT MATTERS. Our mail server is Google's. It accepts 2000 messages in 24
 * hours from one account, and then refuses everything for up to a day. Two
 * things must never happen:
 *
 *   - the messages in the queue are given up because of that. Nothing is
 *     wrong with them: they only have to wait;
 *   - 2000 invitations go out in the morning, and in the afternoon the person
 *     whose activity changed cannot be told.
 *
 * So there are two limits: the one that Google tells us (first part), and our
 * own, lower, so that the first is hardly ever reached (second part).
 */
#[Group('voluntarios')]
final class LimiteDoDiaTest extends ServicoEmailDbTestCase
{
    private const HORA = 3600;

    /** @return int[] how many attempts each message has lost, in the order they entered the queue */
    private function tentativas(): array
    {
        return array_map('intval', $this->banco->coluna('SELECT tentativas FROM voluntario_email ORDER BY email_fila_id'));
    }

    private function comoEsta(): string
    {
        return $this->s->estadoEmails->ler()['situacao'];
    }

    /** This many messages left some hours ago. */
    private function jaSairam(int $quantos, float $horas): void
    {
        $pessoa = $this->pessoa('Muitas Mensagens');
        $modelo = $this->s->modelos->id('ZZEXEMPLO', Modelos::CONVITE, $this->campanha);
        $quando = $this->clock->now()->modify('-' . (int) ($horas * 60) . ' minutes')->format('Y-m-d H:i:s');
        foreach (array_chunk(range(1, $quantos), 500) as $parte) {
            $this->banco->executar(
                'INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, estado, tentativas, enviar_apos, enviado_em, criado_em) VALUES '
                . implode(', ', array_map(static fn(int $n): string => "('antes:$horas:$n', $modelo, $pessoa, 'enviado', 1, '$quando', '$quando', '$quando')", $parte))
            );
        }
    }

    // --- The mail server says that the limit was reached ---

    /**
     * The whole way, with a made-up mail server that answers as Google does:
     * "550 5.4.5", at the recipient or at the end of the message. For an hour
     * nothing goes, and nothing is given up. Then it accepts again, and
     * everything goes by itself, the urgent one first.
     */
    #[DataProvider('passos')]
    public function testTheMadeUpServerRefusesForAnHour(string $passo): void
    {
        $this->expectErrorLog();
        $this->ambiente('SMTP_HOST', '127.0.0.1');
        $this->ambiente('SMTP_SECURITY', 'none');
        $this->correio = new class ($passo) implements Carteiro {
            /** @var array<string, string> what the server answers; empty: it accepts everything */
            public array $respostas;
            /** @var string[] who it was asked to write to */
            public array $pedidos = [];

            public function __construct(string $passo)
            {
                $this->respostas = [$passo => '550 5.4.5 Daily user sending limit exceeded.'];
            }

            public function entregar(string $para, string $assunto, string $corpo, array $remetente): Entrega
            {
                $this->pedidos[] = strtok($para, '@');
                return ServidorFalso::comRespostas($this->respostas, static fn(): Entrega => (new CarteiroSmtp())->entregar($para, $assunto, $corpo, $remetente))[0];
            }
        };
        $this->convites(3);
        $this->naFila(Modelos::LINK_CONTA, 'Ana');

        $this->servico(self::HORA);
        $this->assertSame(['pendente' => 4], array_filter($this->s->fila->contagem()));
        $this->assertSame([0, 0, 0, 0], $this->tentativas());
        $this->assertCount(4, $this->correio->pedidos, 'one try now, and one every 15 minutes');

        $this->correio->respostas = [];
        $this->correio->pedidos = [];
        $this->servico(self::HORA / 2);
        $this->assertSame(['enviado' => 4], array_filter($this->s->fila->contagem()));
        $this->assertSame('ana', $this->correio->pedidos[0]);
    }

    /** @return array<string, array{string}> */
    public static function passos(): array
    {
        return ['at the recipient' => ['RCPT'], 'at the end of the message' => ['FIM']];
    }

    /**
     * The longest it can take: 24 hours. The process of the service ends every
     * 15 minutes and another one begins, as in production, and each of them
     * still knows about the limit. HR reads since when.
     */
    public function testAWholeDay(): void
    {
        $inicio = $this->clock->now()->format('Y-m-d H:i');
        $this->convites(5);
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->carteiro->respostas = array_fill(0, 200, Entrega::LIMITE_DIARIO);
        for ($processo = 0; $processo < 24 * 4; $processo++) {
            $this->servico(self::HORA / 4);
        }
        $this->assertSame(['pendente' => 6], array_filter($this->s->fila->contagem()));
        $this->assertSame([0, 0, 0, 0, 0, 0], $this->tentativas());
        $this->assertEqualsWithDelta(96, count($this->saidas), 2, 'four tries an hour');
        $estado = $this->s->estadoEmails->ler();
        $this->assertSame([EstadoServico::LIMITE_DO_DIA, $inicio], [$estado['situacao'], substr($estado['desde'], 0, 16)]);
        $this->assertStringContainsString('the limit of the day was reached', implode("\n", $this->anotado), 'the monitor hears nothing while it lasts, and the log says why');

        $this->carteiro->respostas = [];
        $this->servico(self::HORA / 2);
        $this->assertSame(['enviado' => 6], array_filter($this->s->fila->contagem()));
        $this->assertSame(EstadoServico::FUNCIONANDO, $this->comoEsta());
    }

    /** While the limit lasts, the server may also answer something else, or not at all. That costs nobody an attempt either. */
    public function testOtherRefusalsDuringTheLimit(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->carteiro->respostas = [Entrega::LIMITE_DIARIO, Entrega::RECUSADA, Entrega::NAO_ATENDE, Entrega::RECUSADA, Entrega::RECUSADA];
        $this->servico(self::HORA);
        $this->assertCount(4, $this->saidas);
        $this->assertSame([0], $this->tentativas());
        $this->assertSame(EstadoServico::LIMITE_DO_DIA, $this->comoEsta(), 'only an accepted message ends it');
        $this->servico(self::HORA);
        $this->assertSame('enviado', $this->estadoDe('Ana'));
    }

    /** The message that found the limit was cancelled, and nothing else waits. HR does not go on reading about a limit. */
    public function testNothingWaitsAnyMore(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->carteiro->respostas = [Entrega::LIMITE_DIARIO];
        $this->servico(60);
        $this->assertSame(EstadoServico::LIMITE_DO_DIA, $this->comoEsta());
        $this->banco->executar("UPDATE voluntario_email SET estado = 'cancelado'");
        $this->servico(self::HORA / 2);
        $this->assertSame(EstadoServico::FUNCIONANDO, $this->comoEsta());
    }

    /**
     * Another trouble that is ours, and not of the messages: somebody changed
     * the password of the account on Friday, and it is noticed on Monday. No
     * message was given up. Each try was another message, so one that the
     * server would never take cannot stand in front of the others.
     */
    public function testTheAccountIsRefusedForThreeDays(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->convites(2);
        $this->carteiro->respostas = array_fill(0, 10000, Entrega::NAO_ATENDE);
        $this->servico(10 * 60);
        $this->assertSame(['ana', 'convidada1', 'convidada2'], array_values(array_unique($this->quem())));
        $this->assertSame(EstadoServico::RECUSADO, $this->comoEsta());

        $this->passar(72 * self::HORA); // The service was off. What it finds is the same.
        $this->servico(self::HORA);
        $this->assertSame(['pendente' => 3], array_filter($this->s->fila->contagem()));
        $this->assertSame([0, 0, 0], $this->tentativas());

        $this->carteiro->respostas = [];
        $this->servico(10 * 60);
        $this->assertSame(['enviado' => 3], array_filter($this->s->fila->contagem()));
    }

    // --- Our own limit: VOLUNTARIO_EMAIL_POR_DIA ---

    /** 1200 of the 1500 have left. Ana's link goes. The invitation waits, until the 1200 are more than 24 hours old. */
    public function testTheLastOnesAreForUrgentMessages(): void
    {
        $this->jaSairam(1199, 23);
        $this->naFila(Modelos::CONVITE, 'Bia');
        $this->naFila(Modelos::CONVITE, 'Caio');
        $this->servico(20);
        $this->assertSame(['bia'], $this->quem(), 'the last one that was not urgent');
        $this->assertSame(EstadoServico::SO_URGENTES, $this->comoEsta());

        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->servico(20);
        $this->assertSame(['bia', 'ana'], $this->quem());
        $this->assertSame('pendente', $this->estadoDe('Caio'));
        $this->assertSame([], $this->anotado, 'this is as it should be: no alarm');

        $this->passar(self::HORA);
        $this->servico(20);
        $this->assertSame(['bia', 'ana', 'caio'], $this->quem());
        $this->assertSame(EstadoServico::FUNCIONANDO, $this->comoEsta());
    }

    /**
     * The link that proves an address goes to whatever somebody typed, so we
     * do not decide how many there are. They have a small share of the day:
     * 100 of the 1500, or a tenth when the number is low. Here it is 20 a day,
     * so 2 of them go. The third waits, and holds nobody: Bia's invitation
     * goes although it is less urgent.
     */
    public function testConfirmationsHaveASmallShareOfTheDay(): void
    {
        $this->ambiente('VOLUNTARIO_EMAIL_POR_DIA', '20');
        $this->confirmacoes(3);
        $this->naFila(Modelos::CONVITE, 'Bia');
        $this->servico(60);
        $this->assertSame(['novo1', 'novo2', 'bia'], $this->quem());
        $this->assertSame([], $this->anotado, 'this is as it should be: no alarm');

        $this->passar(24 * self::HORA);
        $this->servico(20);
        $this->assertSame(['novo1', 'novo2', 'bia', 'novo3'], $this->quem());
    }

    /** Only the part for urgent messages is left. Somebody waits for a link to log in, and it goes. The confirmation of an address waits, although it is also a link. */
    public function testConfirmationsNeverUseThePartForUrgentMessages(): void
    {
        $this->jaSairam(1200, 23);
        $this->confirmacoes(1);
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->servico(20);
        $this->assertSame(['ana'], $this->quem());

        $this->passar(self::HORA);
        $this->servico(20);
        $this->assertSame(['ana', 'novo1'], $this->quem());
    }

    /** This many people, each with a new address that waits for its link: novo1, novo2... */
    private function confirmacoes(int $quantas): void
    {
        foreach (range(1, $quantas) as $n) {
            $this->s->emailsPessoa->pedir($this->pessoa("Pessoa $n"), 'ZZEXEMPLO', "novo$n@exemplo.invalid");
        }
    }

    /** All 1500 have left: also the urgent ones wait. HR reads it, the monitor hears nothing, and nobody asks the mail server in vain. */
    public function testNothingIsLeftOfToday(): void
    {
        $this->jaSairam(1500, 23);
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->servico(60);
        $this->assertSame([], $this->saidas);
        $this->assertSame(['pendente', 0], [$this->estadoDe('Ana'), $this->tentativas()[1500]]);
        $this->assertSame(EstadoServico::LIMITE_DO_DIA, $this->comoEsta());
        $this->assertStringContainsString('VOLUNTARIO_EMAIL_POR_DIA was reached', implode("\n", $this->anotado));

        $this->passar(self::HORA);
        $this->servico(20);
        $this->assertSame(['ana'], $this->quem());
        $this->assertSame(EstadoServico::FUNCIONANDO, $this->comoEsta());
    }

    /** What left more than 24 hours ago does not count, at any time of the day. What may have left does. */
    public function testWhatCounts(): void
    {
        $this->ambiente('VOLUNTARIO_EMAIL_POR_DIA', '10');
        $this->jaSairam(50, 24.1);
        $this->jaSairam(9, 5);
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->naFila(Modelos::LINK_CONTA, 'Bia');
        $this->carteiro->respostas = [Entrega::INCERTA];
        $this->servico(60);
        $this->assertSame(['ana'], $this->quem());
        $this->assertSame(['incerto sem_resposta', 'pendente'], [$this->estadoDe('Ana'), $this->estadoDe('Bia')]);
    }

    /** A server with a very low number. The 300 would be more than everything, so half of it is kept, and invitations also go. */
    public function testAVeryLowNumber(): void
    {
        $this->ambiente('VOLUNTARIO_EMAIL_POR_DIA', '10');
        $this->convites(8);
        $this->servico(60);
        $this->assertCount(5, $this->saidas);
    }

    /** The command by hand, with the service stopped, obeys the same limit, and says so. */
    public function testTheCommand(): void
    {
        $this->jaSairam(1200, 2);
        $this->naFila(Modelos::CONVITE, 'Bia');
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $saida = '';
        $dizer = static function (string $texto) use (&$saida): void {
            $saida .= $texto;
        };
        $comando = fn(string ...$opcoes): int => (new EmailsComando($this->s, $dizer, $this->carteiro, static fn() => null))->rodar($opcoes);
        $this->assertSame(Comando::OK, $comando('--enviar'));
        $this->assertSame(['ana'], $this->quem());
        $this->assertStringContainsString('só vão os urgentes', $saida);

        // The mail server says that it was reached: the command does not go on asking.
        $this->carteiro->respostas = [Entrega::LIMITE_DIARIO];
        $this->convites(3);
        $this->assertSame(Comando::FALHOU, $comando('--enviar', '--por-dia=9000'));
        $this->assertCount(2, $this->saidas);
        $this->assertSame(Comando::USO, $comando('--enviar', '--por-dia=muitos'));
    }
}
