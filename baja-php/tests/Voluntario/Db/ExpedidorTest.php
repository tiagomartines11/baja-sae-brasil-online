<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Tests\Support\WritableTestDatabase;
use Baja\Util\Entrega;
use Baja\Voluntario\Email\AjustesServico;
use Baja\Voluntario\Email\EstadoServico;
use Baja\Voluntario\Email\Expedidor;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Email\SinalDeVida;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * The service that sends the e-mails within seconds (BAJAAPP-158).
 *
 * WHY IT MATTERS. On the morning of the event HR moves somebody to another
 * place. That e-mail has to arrive in a minute, even if 300 invitations are
 * waiting; and nobody may ever get the same one twice.
 *
 * HOW TIME PASSES HERE. Nobody waits. The service asks to sleep two seconds,
 * and the test answers at once, after moving the clock two seconds. So
 * servico(60) is a whole minute of the service, and takes no time. What
 * should happen in the middle of it is said before, with aos():
 *
 *     $this->aos(20, fn() => ...);     when 20 seconds have passed, HR does this
 *     $this->servico(60);              the service works for one minute
 *
 * What really cannot be pretended (MySQL going away, the service being
 * killed) is tried on the real thing by
 * baja-infra/tests/app-stack/email-worker-test.sh.
 */
#[Group('voluntarios')]
final class ExpedidorTest extends AlocacaoDbTestCase
{
    /** Seconds since the beginning of the test. */
    private float $segundos = 0.0;
    /** @var array<int, callable> second => what happens then */
    private array $planos = [];
    /** @var list<array{0: float, 1: string}> when each e-mail went, and to whom */
    private array $saidas = [];
    /** @var string[] what the service wrote in its log */
    private array $anotado = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['SMTP_HOST' => 'nenhum.invalid', 'SMTP_PORT' => '25', 'SMTP_FROM_EMAIL' => 'teste@exemplo.invalid', 'VOLUNTARIO_EMAIL_POR_MINUTO' => '60'] as $nome => $valor) {
            $this->ambiente($nome, $valor);
        }
        $this->carteiro->durante = function (): void {
            $this->saidas[] = [$this->segundos, strtok(end($this->carteiro->enviados)['para'], '@')];
        };
    }

    protected function comLugar(array $quem): array
    {
        $gente = parent::comLugar($quem);
        $this->saidas = []; // What they got on the way there.
        return $gente;
    }

    private function aos(int $segundo, callable $acontece): void
    {
        $this->planos[$segundo] = $acontece;
    }

    private function passar(float $segundos): void
    {
        $inicio = $this->clock->now()->modify('-' . (int) floor($this->segundos) . ' seconds');
        $this->segundos += $segundos;
        $this->clock->moveTo($inicio->modify('+' . (int) floor($this->segundos) . ' seconds')->format('Y-m-d H:i:s'));
        foreach ($this->planos as $segundo => $acontece) {
            if ($segundo <= $this->segundos) {
                unset($this->planos[$segundo]);
                $acontece();
            }
        }
    }

    private function novoServico(): Expedidor
    {
        $anotar = function (string $linha): void {
            $this->anotado[] = $linha;
        };
        return new Expedidor(
            $this->s->despacho, $this->s->estadoEmails, $this->s->fila, $this->carteiro, AjustesServico::doAmbiente(), new SinalDeVida('', $anotar), $anotar,
            tempo: fn(): float => $this->segundos,
            dormir: fn(float $s) => $this->passar($s),
        );
    }

    /** The service works for this long. */
    private function servico(int $segundos): void
    {
        $this->novoServico()->rodar($segundos);
    }

    /** Somebody the program knows, with an address: ana@exemplo.invalid. */
    private function conhecida(string $nome): int
    {
        $id = $this->pessoa("$nome Teste");
        $this->s->pessoas->adicionarEmail($id, mb_strtolower($nome) . '@exemplo.invalid');
        return $id;
    }

    /** Puts one message in the queue, to a new person with this name. */
    private function naFila(string $modelo, string $nome): void
    {
        $this->s->fila->colocar("teste:$nome", $modelo, 'ZZEXEMPLO', $this->conhecida($nome), ['campanha_id' => $this->campanha]);
    }

    private function convites(int $quantos): void
    {
        for ($i = 1; $i <= $quantos; $i++) {
            $this->naFila(Modelos::CONVITE, "Convidada$i");
        }
    }

    private function estadoDe(string $nome): string
    {
        return (string) $this->banco->valor("SELECT CONCAT(estado, COALESCE(CONCAT(' ', erro), '')) FROM voluntario_email WHERE chave = ?", ["teste:$nome"]);
    }

    /** @return string[] who got something, in order */
    private function quem(): array
    {
        return array_column($this->saidas, 1);
    }

    // --- Within seconds ---

    /** Ana asks for a link while the service is looking at an empty queue. Two seconds later, at most, it has left. */
    public function testItLeavesWithinSeconds(): void
    {
        $this->aos(31, fn() => $this->naFila(Modelos::LINK_CONTA, 'Ana'));
        $this->servico(60);
        $this->assertSame(['ana'], $this->quem());
        $this->assertLessThanOrEqual(34, $this->saidas[0][0]);
    }

    /**
     * Thirty invitations are leaving, one a second. In the middle, Ana is
     * waiting for her link in front of the page. She waits for one other
     * message at most, and not for the twenty that were there before hers.
     */
    public function testAnUrgentOneDoesNotWaitForTheInvitations(): void
    {
        $this->convites(30);
        $this->aos(10, fn() => $this->naFila(Modelos::LINK_CONTA, 'Ana'));
        $this->servico(60);
        $this->assertCount(31, $this->saidas);
        $lugar = array_search('ana', $this->quem(), true);
        $this->assertLessThanOrEqual(12, $this->saidas[$lugar][0]);
        $this->assertGreaterThan(5, $lugar, 'some invitations had gone before');
    }

    /** They entered the queue in the wrong order. The most urgent goes first. */
    public function testTheOrder(): void
    {
        $this->naFila(Modelos::CONVITE, 'Invitation');
        $this->naFila(Modelos::CONTA_LIGADA, 'Confirmation');
        $this->naFila(Modelos::LINK_CONTA, 'Link');
        $this->servico(20);
        $this->assertSame(['link', 'confirmation', 'invitation'], $this->quem());
    }

    /** What HR does in a hurry is urgent also when its text is the one of an ordinary result: Ana comes from the waitlist. */
    public function testACallFromTheWaitlistIsUrgent(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $linha = $this->linha('projeto', self::QUA);
        $this->s->candidatos->decidir($ana, EstadoCandidatura::LISTA_DE_ESPERA, 'Teste', $this->rh);
        $this->s->candidatos->chamar($ana, [$linha], 'Voltou', $this->rh);
        $this->assertSame([2], $this->banco->coluna("SELECT prioridade FROM voluntario_email WHERE chave LIKE 'chamada:%'"));
        $this->mandar($ana);
        $this->assertSame([2], $this->banco->coluna("SELECT prioridade FROM voluntario_email WHERE chave LIKE 'alocacao:%'"));
    }

    // --- The 30 seconds of a notice ---

    /**
     * HR tells Ana that she is in Projeto on Wednesday, and 20 seconds later
     * sees that it was Thursday, and tells her again. Ana gets one e-mail,
     * about 30 seconds after the second time.
     */
    public function testACorrectionTakesThePlaceOfTheNotice(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->aos(20, function () use ($ana): void {
            $this->por($ana, $this->linha('projeto', self::QUI));
            $this->mandar($ana);
        });
        $this->servico(120);
        $this->assertSame(['ana'], $this->quem());
        $this->assertEqualsWithDelta(52, $this->saidas[0][0], 3);
        $this->assertSame(['cancelado', 'enviado'], $this->banco->coluna("SELECT estado FROM voluntario_email WHERE chave LIKE 'alocacao:%' ORDER BY email_fila_id"));
    }

    // --- How many a minute ---

    /** The mail server accepts 20 a minute: in no minute there are more, however long the queue is. */
    public function testNeverMoreThanTheServerAccepts(): void
    {
        $this->ambiente('VOLUNTARIO_EMAIL_POR_MINUTO', '20');
        $this->convites(45);
        $this->servico(180);
        $quando = array_column($this->saidas, 0);
        $this->assertCount(45, $quando);
        for ($minuto = 0; $minuto < 180; $minuto++) {
            $this->assertLessThanOrEqual(20, count(array_filter($quando, static fn(float $s) => $s >= $minuto && $s < $minuto + 60)));
        }
    }

    /** One that is not sent after all, because the address is not on this server's list, does not take a place in the minute. */
    public function testWhatDoesNotGoTakesNoTime(): void
    {
        $this->ambiente('VOLUNTARIO_EMAIL_POR_MINUTO', '6');
        $this->ambiente('VOLUNTARIO_EMAIL_PERMITIDOS', 'ultima@exemplo.invalid');
        $this->convites(10);
        $this->naFila(Modelos::CONVITE, 'Ultima');
        $this->servico(5);
        $this->assertSame(['ultima'], $this->quem());
        $this->assertSame('bloqueado nao_permitido', $this->estadoDe('Convidada1'));
    }

    // --- The mail server refuses ---

    /** Both are refused once. The link is tried again after a minute; the invitation, after five. */
    public function testAnUrgentOneIsTriedAgainSooner(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->naFila(Modelos::CONVITE, 'Bia');
        $this->carteiro->respostas = [Entrega::RECUSADA, Entrega::RECUSADA];
        $this->servico(400);
        $this->assertSame(['ana', 'bia', 'ana', 'bia'], $this->quem());
        $this->assertEqualsWithDelta(60, $this->saidas[2][0] - $this->saidas[0][0], 3);
        $this->assertEqualsWithDelta(300, $this->saidas[3][0] - $this->saidas[1][0], 3);
    }

    /**
     * The mail server is down for ten minutes, with 40 messages waiting. After
     * three refusals in a row the service tries only one a minute: otherwise
     * each message would use up its attempts, and be given up. HR reads that
     * the server refuses, and since when. When it comes back, everything goes.
     */
    public function testTheMailServerIsDown(): void
    {
        $inicio = $this->clock->now()->format('Y-m-d H:i');
        $this->convites(40);
        $this->carteiro->respostas = array_fill(0, 12, Entrega::RECUSADA);
        $this->servico(500);
        $this->assertLessThanOrEqual(12, count($this->saidas));
        $estado = $this->s->estadoEmails->ler();
        $this->assertSame([EstadoServico::RECUSADO, $inicio], [$estado['situacao'], substr($estado['desde'], 0, 16)]);
        $this->assertStringContainsString('the mail server refuses every message', implode("\n", $this->anotado));

        // A new process of the service, as every 15 minutes, still knows it.
        $antes = count($this->saidas);
        $this->servico(50);
        $this->assertLessThanOrEqual($antes + 1, count($this->saidas));

        $this->carteiro->respostas = [];
        $this->servico(900);
        $this->assertSame(EstadoServico::FUNCIONANDO, $this->s->estadoEmails->ler()['situacao']);
        $this->assertSame(['enviado' => 40], array_filter($this->s->fila->contagem()));
    }

    // --- Never twice, and never lost ---

    /**
     * Two messages were left halfway when the last service died. Ana's was
     * still being written: it certainly did not go, and goes now. Bia's had
     * been handed to the mail server: nobody knows, so it is not sent again,
     * and HR reads that it may not have arrived.
     */
    public function testWhatWasLeftHalfway(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->naFila(Modelos::LINK_CONTA, 'Bia');
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviando', tentativas = 1, erro = IF(chave = 'teste:Ana', 'preparando', NULL)");
        $this->servico(20);
        $this->assertSame(['ana'], $this->quem());
        $this->assertSame(['enviado', 'incerto interrompido'], [$this->estadoDe('Ana'), $this->estadoDe('Bia')]);
        $this->assertStringContainsString('1 message(s) were on their way', implode("\n", $this->anotado));
    }

    /** A message that makes the service die each time it is written is given up after five times. The others go on. */
    public function testAMessageThatAlwaysKillsTheService(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->naFila(Modelos::CONVITE, 'Bia');
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviando', tentativas = 5, erro = 'preparando' WHERE chave = 'teste:Ana'");
        $this->servico(20);
        $this->assertSame(['bia'], $this->quem());
        $this->assertSame('falhou interrompido', $this->estadoDe('Ana'));
    }

    /** Somebody left the old command in the crontab, and it is sending. The service waits for its turn, and says why. */
    public function testOnlyOneSendsAtATime(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $outro = WritableTestDatabase::separatePdo();
        $outro->query("SELECT GET_LOCK('baja_voluntario_email', 0)")->fetchColumn();
        $this->aos(30, fn() => $outro->query("SELECT RELEASE_LOCK('baja_voluntario_email')")->fetchColumn());
        $this->servico(40);
        $this->assertSame(['ana'], $this->quem());
        $this->assertGreaterThanOrEqual(30, $this->saidas[0][0]);
        $this->assertStringContainsString('another program is sending', implode("\n", $this->anotado));
    }

    /** "docker compose stop" while Ana's message is on its way: it finishes, is written down as sent, and nothing else begins. */
    public function testItIsAskedToStop(): void
    {
        $this->naFila(Modelos::LINK_CONTA, 'Ana');
        $this->naFila(Modelos::CONVITE, 'Bia');
        $servico = $this->novoServico();
        $this->carteiro->durante = $servico->parar(...);
        $servico->rodar(60);
        $this->assertSame(['enviado', 'pendente'], [$this->estadoDe('Ana'), $this->estadoDe('Bia')]);
        $this->assertSame(1, (int) WritableTestDatabase::separatePdo()->query("SELECT IS_FREE_LOCK('baja_voluntario_email')")->fetchColumn(), 'the next one can start');
    }

    // --- What HR and the monitor are told ---

    /** It works; it was stopped a minute ago, which a restart also takes; it was stopped long ago. */
    public function testWhetherItIsRunning(): void
    {
        $this->assertSame(['situacao' => EstadoServico::PARADO, 'desde' => null], $this->s->estadoEmails->ler(), 'never started here');
        $this->servico(30);
        $this->assertSame(['situacao' => EstadoServico::FUNCIONANDO, 'desde' => null], $this->s->estadoEmails->ler());
        $this->passar(60);
        $this->assertSame(EstadoServico::FUNCIONANDO, $this->s->estadoEmails->ler()['situacao']);
        $this->passar(90);
        $this->assertSame(EstadoServico::PARADO, $this->s->estadoEmails->ler()['situacao']);
        $this->assertNotNull($this->s->estadoEmails->ler()['desde']);
    }

    /** A server whose .env does not say how many a minute sends nothing, says so in the log, and HR reads that it stopped. */
    public function testWithoutTheSettingNothingIsSent(): void
    {
        foreach ([null, '', 'vinte', '0', '-5', '601', '20.5'] as $valor) {
            $this->ambiente('VOLUNTARIO_EMAIL_POR_MINUTO', $valor);
            $this->anotado = [];
            $this->naFila(Modelos::LINK_CONTA, 'Pessoa' . bin2hex(random_bytes(3)));
            $this->servico(20);
            $this->assertSame([], $this->saidas);
            $this->assertStringContainsString('VOLUNTARIO_EMAIL_POR_MINUTO', $this->anotado[0]);
        }
        $this->assertSame(EstadoServico::PARADO, $this->s->estadoEmails->ler()['situacao']);
    }
}
