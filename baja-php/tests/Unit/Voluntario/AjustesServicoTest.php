<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Email\AjustesServico;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the .env tells the e-mail service (BAJAAPP-158). The rule: when a
 * setting is missing or misspelled, NOTHING IS SENT. The messages wait in the
 * queue, which harms less than hundreds of them sent faster than the mail
 * server accepts, which would then refuse us for hours.
 */
final class AjustesServicoTest extends TestCase
{
    private const NOMES = ['VOLUNTARIO_EMAIL_POR_MINUTO', 'VOLUNTARIO_EMAIL_POR_DIA', 'VOLUNTARIO_EMAIL_PERMITIDOS', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_FROM_EMAIL'];
    /** @var array<string, string|false> */
    private array $antes = [];

    protected function setUp(): void
    {
        foreach (self::NOMES as $nome) {
            $this->antes[$nome] = getenv($nome);
        }
        $this->com(['VOLUNTARIO_EMAIL_POR_MINUTO' => '60', 'VOLUNTARIO_EMAIL_POR_DIA' => false, 'VOLUNTARIO_EMAIL_PERMITIDOS' => '*', 'SMTP_HOST' => 'nenhum.invalid', 'SMTP_PORT' => '25', 'SMTP_FROM_EMAIL' => 'teste@exemplo.invalid']);
    }

    protected function tearDown(): void
    {
        $this->com($this->antes);
    }

    /** @param array<string, string|false> $valores */
    private function com(array $valores): void
    {
        foreach ($valores as $nome => $valor) {
            unset($_ENV[$nome]);
            putenv($valor === false ? $nome : "$nome=$valor");
        }
    }

    #[DataProvider('numeros')]
    public function testHowManyAMinute(string $escrito, int $vale): void
    {
        $this->com(['VOLUNTARIO_EMAIL_POR_MINUTO' => $escrito]);
        $ajustes = AjustesServico::doAmbiente();
        $this->assertSame([$vale, $vale === 0 ? 1 : 0], [$ajustes->porMinuto, count($ajustes->problemas)]);
    }

    /** @return array<string, array{string, int}> what is written, and how many a minute it means; 0: nothing is sent */
    public static function numeros(): array
    {
        return [
            'an ordinary number' => ['20', 20], 'the most' => ['600', 600], 'the least' => ['1', 1], 'with spaces around' => [' 60 ', 60],
            'missing' => ['', 0], 'zero' => ['0', 0], 'too many' => ['601', 0], 'words' => ['vinte', 0], 'a fraction' => ['20.5', 0], 'negative' => ['-5', 0],
        ];
    }

    /** How many a day may be missing: then it is 1500, below the 2000 that Google accepts. Misspelled, nothing is sent, as above. */
    public function testHowManyADay(): void
    {
        $this->assertSame([1500, []], [AjustesServico::doAmbiente()->porDia, AjustesServico::doAmbiente()->problemas]);
        foreach (['' => 1500, '1' => 1, ' 900 ' => 900, '10000' => 10000] as $escrito => $vale) {
            $this->com(['VOLUNTARIO_EMAIL_POR_DIA' => (string) $escrito]);
            $this->assertSame([$vale, []], [AjustesServico::doAmbiente()->porDia, AjustesServico::doAmbiente()->problemas], (string) $escrito);
        }
        foreach (['0', '10001', 'mil', '1.500', '-1'] as $escrito) {
            $this->com(['VOLUNTARIO_EMAIL_POR_DIA' => $escrito]);
            $this->assertStringContainsString('VOLUNTARIO_EMAIL_POR_DIA', AjustesServico::doAmbiente()->problemas[0] ?? 'nothing is wrong', $escrito);
        }
    }

    /** Nobody said who may receive. The messages must wait for that, and not be given up one by one. */
    public function testWithoutWhoMayReceive(): void
    {
        $this->com(['VOLUNTARIO_EMAIL_PERMITIDOS' => false]);
        $this->assertStringContainsString('VOLUNTARIO_EMAIL_PERMITIDOS', AjustesServico::doAmbiente()->problemas[0]);
        $this->com(['VOLUNTARIO_EMAIL_PERMITIDOS' => '@exemplo.invalid']);
        $this->assertSame([], AjustesServico::doAmbiente()->problemas);
    }

    /** Without a mail server each message would be refused, and use up its attempts. */
    public function testWithoutAMailServer(): void
    {
        $this->com(['SMTP_HOST' => false]);
        $this->assertStringContainsString('SMTP_HOST', AjustesServico::doAmbiente()->problemas[0]);
    }
}
