<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Util;

use Baja\Util\Entrega;
use Baja\Util\Mailer;
use PHPUnit\Framework\TestCase;

/**
 * What the mail server did with a message (Mailer::entregar, BAJAAPP-119).
 *
 * WHY IT MATTERS. The queue decides by this answer whether to try again. If
 * "nobody knows" is taken for "refused", somebody gets the same e-mail twice.
 *
 * smtp-falso.php, next to this file, plays the mail server.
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
        $processo = proc_open([PHP_BINARY, __DIR__ . '/smtp-falso.php', json_encode($respostas)], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $canos);
        putenv('SMTP_PORT=' . trim(fgets($canos[1])));
        $entrega = Mailer::entregar(['ana@exemplo.invalid'], 'Olá, Ana', "Corpo da mensagem\n", ['rh@exemplo.invalid'], 'RH', 'Voluntários');
        $recebida = stream_get_contents($canos[1]);
        proc_close($processo);
        return [$entrega, $recebida];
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
            'try this address later' => [['RCPT' => '450 4.2.1 <ana@exemplo.invalid> mailbox busy'], Entrega::RECUSADA],
            'the message was refused' => [['FIM' => '554 5.7.1 looks like spam'], Entrega::RECUSADA],
            'too many messages' => [['MAIL' => '451 4.7.0 slow down'], Entrega::RECUSADA],
            'hung up before the message' => [['MAIL' => null], Entrega::RECUSADA],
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
        $this->assertStringNotContainsString('ana@', $log, 'the server repeats the address in its errors; the log must not');
    }

    public function testNobodyThere(): void
    {
        $this->expectErrorLog();
        putenv('SMTP_PORT=1');
        $this->assertSame(Entrega::RECUSADA, Mailer::entregar(['ana@exemplo.invalid'], 'a', 'b'));
        $this->assertFalse(Mailer::enviar(['ana@exemplo.invalid'], 'a', 'b'), 'the older function, which other pages use, still says only yes or no');
    }
}
