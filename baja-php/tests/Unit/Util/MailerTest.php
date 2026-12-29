<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Util;

use Baja\Util\Entrega;
use Baja\Util\Mailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the mail server did with a message (Mailer::entregar, BAJAAPP-119).
 *
 * WHY IT MATTERS. The queue decides by this answer whether to try again. If
 * "nobody knows" is taken for "refused", somebody gets the same e-mail twice.
 *
 * smtp-falso.php, next to this file, plays the mail server. Each test says
 * what it answers, and at which step.
 */
final class MailerTest extends TestCase
{
    private const AJUSTES = ['SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => '', 'SMTP_USER' => null, 'SMTP_SECURITY' => 'none', 'SMTP_FROM_EMAIL' => 'sistema@exemplo.invalid', 'SMTP_FROM_NAME' => 'Sistema'];
    private array $antes;

    protected function setUp(): void
    {
        $this->antes = [$_ENV, array_map('getenv', array_combine(array_keys(self::AJUSTES), array_keys(self::AJUSTES)))];
        foreach (self::AJUSTES as $nome => $valor) {
            unset($_ENV[$nome]);
            putenv($valor === null ? $nome : "$nome=$valor");
        }
    }

    protected function tearDown(): void
    {
        [$_ENV, $ajustes] = $this->antes;
        foreach ($ajustes as $nome => $valor) {
            putenv($valor === false ? $nome : "$nome=$valor");
        }
    }

    /** @return array{0: Entrega, 1: string} what entregar() said, and the message the server received */
    private function entregar(array $respostas): array
    {
        return ServidorFalso::comRespostas($respostas, static fn(): Entrega => Mailer::entregar(['ana@exemplo.invalid'], 'Olá, Ana', "Corpo da mensagem\n", ['rh@exemplo.invalid'], 'RH', 'Voluntários'));
    }

    /** It goes out with the volunteers' own sender name and reply address. The sending address stays the server's, or it would be taken for spam. */
    public function testAccepted(): void
    {
        [$entrega, $recebida] = $this->entregar([]);
        $this->assertSame(Entrega::ACEITA, $entrega);
        $this->assertMatchesRegularExpression('/^From: =\?utf-8\?.*<sistema@exemplo\.invalid>/mi', $recebida);
        $this->assertStringContainsString('<rh@exemplo.invalid>', $recebida);
        $this->assertStringContainsString('Corpo da mensagem', $recebida);
    }

    public function testEveryWayToFail(): void
    {
        $casos = [
            'this address does not exist' => [['RCPT' => '550 5.1.1 <ana@exemplo.invalid> no such user'], Entrega::ENDERECO_RECUSADO],
            'the domain does not exist' => [['RCPT' => '553 5.1.2 <ana@exemplo.invalid> no such domain'], Entrega::ENDERECO_RECUSADO],
            'the same code, but not about the recipient' => [['FIM' => '550 5.1.1 what?'], Entrega::RECUSADA],
            'try this address later' => [['RCPT' => '450 4.2.1 <ana@exemplo.invalid> mailbox busy'], Entrega::RECUSADA],
            'a mailbox that is closed, or only busy: Google says the same of both' => [['RCPT' => '550 5.2.1 <ana@exemplo.invalid>'], Entrega::RECUSADA],
            'a full mailbox' => [['RCPT' => '552 5.2.2 <ana@exemplo.invalid> out of storage'], Entrega::RECUSADA],
            'a refusal that does not say why' => [['RCPT' => '550 <ana@exemplo.invalid> no'], Entrega::RECUSADA],
            'the message is too big' => [['FIM' => '552 5.3.4 too big'], Entrega::RECUSADA],

            'our sender does not exist, said at the recipient' => [['RCPT' => '550 5.1.8 sender address rejected'], Entrega::NAO_ATENDE],
            'we may not send through this server' => [['RCPT' => '554 5.7.1 <ana@exemplo.invalid> relay denied'], Entrega::NAO_ATENDE],
            'they take us for spam' => [['FIM' => '554 5.7.1 looks like spam'], Entrega::NAO_ATENDE],
            'too fast' => [['MAIL' => '451 4.7.0 slow down'], Entrega::NAO_ATENDE],
            'too fast, and hung up' => [['RCPT' => '421 4.7.28 unusual rate of e-mail'], Entrega::NAO_ATENDE],
            'our sender is refused, without saying why' => [['MAIL' => '550 no'], Entrega::NAO_ATENDE],
            'hung up before the message' => [['MAIL' => null], Entrega::NAO_ATENDE],

            'hung up after the whole message, without an answer' => [['FIM' => null], Entrega::INCERTA],
            'hung up in the goodbye, after accepting' => [['QUIT' => null], Entrega::ACEITA],
        ];
        $arquivo = tempnam(sys_get_temp_dir(), 'log');
        $antes = ini_set('error_log', $arquivo);
        try {
            foreach ($casos as $caso => [$respostas, $esperada]) {
                $this->assertSame($esperada, $this->entregar($respostas)[0], $caso);
            }
        } finally {
            ini_set('error_log', (string) $antes);
            $log = (string) file_get_contents($arquivo);
            unlink($arquivo);
        }
        $this->assertStringContainsString('Mailer: send failed', $log);
        $this->assertStringContainsString('[RCPT TO: 550 5.1.1]', $log, 'whoever reads the log has to see the code');
        $this->assertStringNotContainsString('ana@', $log, 'the server repeats the address in its errors; the log must not');
    }

    /**
     * Google accepts 2000 messages a day from one account. After that it
     * refuses everything, for up to 24 hours, with the code 5.4.5. It is about
     * us: the first version of this took it for "Ana's address does not
     * exist", and would have given up every message in the queue.
     *
     * It may come at any step, so each of them is tried here.
     */
    #[DataProvider('passos')]
    public function testTheLimitOfADay(string $passo, array $antes = []): void
    {
        $this->expectErrorLog();
        putenv('SMTP_USER=' . ($passo === 'AUTH' ? 'sistema@exemplo.invalid' : ''));
        // As Google writes it: in more than one line.
        $limite = "550-5.4.5 Daily user sending limit exceeded. For more information on Gmail\r\n550 5.4.5 sending limits go to https://exemplo.invalid";
        $this->assertSame(Entrega::LIMITE_DIARIO, $this->entregar($antes + [$passo => $limite])[0]);
    }

    /** @return array<string, array{0: string, 1?: array<string, string>}> */
    public static function passos(): array
    {
        return [
            'on signing in' => ['AUTH', ['EHLO' => "250-falso\r\n250 AUTH LOGIN"]],
            'at the sender' => ['MAIL'],
            'at the recipient' => ['RCPT'],
            'before the message' => ['DATA'],
            'at the end of the message' => ['FIM'],
        ];
    }

    /** The password was changed, and nobody told this server. That is about us too, however long it lasts. */
    public function testAWrongPassword(): void
    {
        $this->expectErrorLog();
        putenv('SMTP_USER=sistema@exemplo.invalid');
        $this->assertSame(Entrega::NAO_ATENDE, $this->entregar(['EHLO' => "250-falso\r\n250 AUTH LOGIN", 'AUTH' => '535 5.7.8 Username and Password not accepted'])[0]);
    }

    public function testNobodyThere(): void
    {
        $this->expectErrorLog();
        putenv('SMTP_PORT=1');
        $this->assertSame(Entrega::NAO_ATENDE, Mailer::entregar(['ana@exemplo.invalid'], 'a', 'b'));
        $this->assertFalse(Mailer::enviar(['ana@exemplo.invalid'], 'a', 'b'), 'the older function, which other pages use, still says only yes or no');
    }
}
