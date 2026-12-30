<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Email\SinalDeVida;
use PHPUnit\Framework\TestCase;

/**
 * What the e-mail service tells the monitor (Uptime Kuma, BAJAAPP-158).
 *
 * The monitor expects a visit every minute, and warns when none comes. So
 * when something is wrong the service must keep quiet. A visit "to say that
 * something is wrong" would turn the alarm off.
 *
 * No network here: "monitor://" is an address invented by this test, and
 * opening it only writes down that somebody came.
 */
final class SinalDeVidaTest extends TestCase
{
    /** @var string[] */
    public static array $visitas = [];
    public static bool $responde = true;
    /** @var string[] */
    private array $anotado = [];

    protected function setUp(): void
    {
        [self::$visitas, self::$responde] = [[], true];
        stream_wrapper_register('monitor', MonitorDeMentira::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister('monitor');
    }

    private function sinal(string $url): SinalDeVida
    {
        return new SinalDeVida($url, function (string $linha): void {
            $this->anotado[] = $linha;
        });
    }

    public function testItVisitsWhileAllIsWell(): void
    {
        $sinal = $this->sinal('monitor://segredo');
        $sinal->dar([]);
        $sinal->dar([]);
        $this->assertSame(['monitor://segredo?status=up&msg=OK&ping=', 'monitor://segredo?status=up&msg=OK&ping='], self::$visitas);
        $this->assertSame([], $this->anotado);
    }

    /** The reason is written once, and not every minute. So is the end of it. */
    public function testItKeepsQuietWhenSomethingIsWrong(): void
    {
        $sinal = $this->sinal('monitor://segredo');
        $sinal->dar(['the mail server refuses every message']);
        $sinal->dar(['the mail server refuses every message']);
        $this->assertSame([], self::$visitas);
        $sinal->dar([]);
        $this->assertCount(1, self::$visitas);
        $this->assertSame(['NO HEARTBEAT WHILE THIS LASTS: the mail server refuses every message', 'all is well again'], $this->anotado);
    }

    /** The monitor is down: e-mails go on. Its address is not in the log, because whoever has it can turn the alarm off. */
    public function testTheMonitorDoesNotAnswer(): void
    {
        self::$responde = false;
        $this->sinal('monitor://segredo')->dar([]);
        $this->assertSame(['the monitor did not answer'], $this->anotado);
    }

    /** In dev there is no monitor. */
    public function testNoMonitor(): void
    {
        $this->sinal('')->dar([]);
        $this->assertSame([[], []], [self::$visitas, $this->anotado]);
    }
}

/** What PHP calls when somebody opens "monitor://...". */
final class MonitorDeMentira
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $endereco): bool
    {
        SinalDeVidaTest::$visitas[] = $endereco;
        return SinalDeVidaTest::$responde;
    }

    public function stream_read(int $quantos): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    /** @return array<mixed> */
    public function stream_stat(): array
    {
        return [];
    }
}
