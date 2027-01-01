<?php
declare(strict_types=1);

namespace Robos\Testes;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * GuardaTest says that the refusal is right. This says that nobody can go
 * around it: each command is run for real, as robos.sh runs it, on a server
 * that does not have the mark, and must stop before touching anything.
 */
final class ComandosTest extends ComBanco
{
    /** @return list<array{string}> */
    public static function comandos(): array
    {
        // Read from the program itself, so that a command added later is tested too.
        preg_match_all("/case '([a-z-]+)':/", (string) file_get_contents(dirname(__DIR__) . '/robos.php'), $p);
        return array_map(static fn(string $comando): array => [$comando], $p[1]);
    }

    public function testThereAreCommandsToTest(): void
    {
        self::assertContains(['apagar'], self::comandos());
        self::assertCount(8, self::comandos());
    }

    /** What the containers of each server really have in their environment. */
    private const STAGING = [
        'ROBOS_PERMITIDOS' => 'staging', 'ENV' => 'prod', 'BAJA_DOMAIN' => 'bajasaebrasil.com.br', 'LISTEN_MODE' => 'listen-proxied',
        'SMTP_HOST' => 'mailpit', 'VOLUNTARIO_EMAIL_PERMITIDOS' => '@exemplo.invalid,@robos.invalid',
    ];
    private const PRODUCAO_COM_A_MARCA = [
        'ROBOS_PERMITIDOS' => 'staging', 'ENV' => 'prod', 'BAJA_DOMAIN' => 'bajasaebrasil.net', 'LISTEN_MODE' => 'listen-tls',
        'SMTP_HOST' => 'smtp.exemplo.invalid', 'VOLUNTARIO_EMAIL_PERMITIDOS' => '*',
    ];

    /**
     * The whole way, with nothing written by hand in between: the real
     * command reads the environment, the forum's settings in the database and
     * a real Mailpit (rodar.sh starts one), and says yes or no.
     */
    public function testTheRealCommandSaysYesOnStagingAndNoInProduction(): void
    {
        $this->forumDe('bajasaebrasil.com.br', 'mailpit');
        [$saiu, $disse] = $this->rodar('conferir', self::STAGING);
        self::assertSame(0, $saiu, $disse);
        self::assertStringContainsString('Pode: marca "staging"', $disse);
        [$saiu, $disse] = $this->rodar('conferir', ['ENV' => ''] + self::STAGING);
        self::assertSame(3, $saiu, 'an empty ENV: ' . $disse);

        $this->forumDe('bajasaebrasil.net', 'smtp.exemplo.invalid');
        [$saiu, $disse] = $this->rodar('conferir', self::PRODUCAO_COM_A_MARCA);
        self::assertSame(3, $saiu, $disse);
        foreach (['O domínio', 'LISTEN_MODE', 'cookie_domain', 'SMTP_HOST', 'fórum não vão', 'VOLUNTARIO_EMAIL_PERMITIDOS'] as $motivo) {
            self::assertStringContainsString($motivo, $disse);
        }
    }

    /** On staging, real people's answers are in the same tables. */
    public function testWhoMayReadSensitiveAnswersAndTheRegionalAreOnlyForTheTestStack(): void
    {
        $this->forumDe('bajasaebrasil.com.br', 'mailpit');
        $antes = $this->fotografia();
        foreach ([['leitor' => 'robo-903'], ['regional' => ['conta' => 'robo-905', 'programa' => 'BAJA_SU']]] as $aMais) {
            [$saiu, $disse] = $this->rodar('preparar', self::STAGING, json_encode($aMais + self::plano(), JSON_THROW_ON_ERROR));
            self::assertSame(1, $saiu, $disse);
            self::assertStringContainsString('só para a pilha de teste', $disse);
        }
        self::assertSame($antes, $this->fotografia());
    }

    /** Only in the tests' own database, which is thrown away. */
    private function forumDe(string $dominio, string $smtp): void
    {
        foreach (['cookie_domain' => ".$dominio", 'email_enable' => '1', 'smtp_delivery' => '1', 'smtp_host' => $smtp] as $nome => $valor) {
            $this->banco->executar('REPLACE INTO phpbb_baja.phpbb_config (config_name, config_value) VALUES (?, ?)', [$nome, $valor]);
        }
    }

    /**
     * @param array<string, string> $servidor
     * @return array{int, string} how it ended and what it said
     */
    private function rodar(string $comando, array $servidor, string $entrada = ''): array
    {
        $processo = proc_open([PHP_BINARY, dirname(__DIR__) . '/robos.php', $comando, '--autor=superadmin'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $canos, null, $servidor + getenv());
        fwrite($canos[0], $entrada);
        fclose($canos[0]);
        $disse = stream_get_contents($canos[1]) . stream_get_contents($canos[2]);
        return [proc_close($processo), $disse];
    }

    #[DataProvider('comandos')]
    public function testStopsWhereRobotsMayNotRun(string $comando): void
    {
        $this->robos();
        $antes = $this->fotografia();
        foreach ([[], self::PRODUCAO_COM_A_MARCA] as $servidor) {
            [$saiu, $disse] = $this->rodar($comando, $servidor);
            self::assertSame(3, $saiu, $disse);
            self::assertStringContainsString('OS ROBÔS NÃO RODAM AQUI', $disse);
        }
        self::assertSame($antes, $this->fotografia());
    }
}
