<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Email\Permitidos;
use PHPUnit\Framework\TestCase;

/**
 * Who a server may write to (BAJAAPP-119).
 *
 * WHY IT MATTERS. A test server often has a copy of the real database. One
 * test there must not send "you were selected" to hundreds of real people.
 */
final class PermitidosTest extends TestCase
{
    private array $antes;

    protected function setUp(): void
    {
        $this->antes = [getenv('ENV'), getenv('VOLUNTARIO_EMAIL_PERMITIDOS'), $_ENV];
    }

    protected function tearDown(): void
    {
        [$env, $lista, $_ENV] = $this->antes;
        putenv($env === false ? 'ENV' : "ENV=$env");
        putenv($lista === false ? 'VOLUNTARIO_EMAIL_PERMITIDOS' : "VOLUNTARIO_EMAIL_PERMITIDOS=$lista");
    }

    private function servidor(?string $env, ?string $lista): void
    {
        unset($_ENV['ENV'], $_ENV['VOLUNTARIO_EMAIL_PERMITIDOS']);
        putenv($env === null ? 'ENV' : "ENV=$env");
        putenv($lista === null ? 'VOLUNTARIO_EMAIL_PERMITIDOS' : "VOLUNTARIO_EMAIL_PERMITIDOS=$lista");
    }

    private function pode(?string $env, ?string $lista, string $email): bool
    {
        $this->servidor($env, $lista);
        return Permitidos::pode($email);
    }

    /**
     * Somebody forgot the line. A server that says nothing writes to nobody,
     * whatever it says it is: staging also runs with ENV=prod. The same when
     * what is written cannot be anybody.
     */
    public function testAnEmptyListMeansNobody(): void
    {
        foreach (['prod', 'dev', 'staging', '', null] as $env) {
            foreach ([null, '', ' , ', 'todos', '*@exemplo.invalid'] as $lista) {
                $this->assertFalse($this->pode($env, $lista, 'ana@exemplo.invalid'), var_export([$env, $lista], true));
                $this->assertTrue(Permitidos::ninguem());
                $this->assertStringContainsString('NOBODY', Permitidos::descricao());
            }
        }
    }

    /** Production says it: a star alone is everybody. */
    public function testAStarMeansEverybody(): void
    {
        foreach (['*', ' * ', '@equipe.invalid, *'] as $lista) {
            $this->assertTrue($this->pode('prod', $lista, 'ana@exemplo.invalid'));
            $this->assertSame([false, 'everybody'], [Permitidos::ninguem(), Permitidos::descricao()]);
        }
    }

    /** The log says who may receive, and keeps nobody's address. */
    public function testTheLogHasNobodysAddress(): void
    {
        $this->servidor('prod', 'ana@exemplo.invalid, @equipe.invalid, bia@exemplo.invalid');
        $this->assertSame('only @equipe.invalid, 2 other address(es)', Permitidos::descricao());
    }

    /** With a list, only the list: also in production. A domain does not include other domains that end like it. */
    public function testWithAList(): void
    {
        $lista = 'Ana@Exemplo.invalid, @equipe.invalid,';
        foreach (['dev', 'prod', null] as $env) {
            $this->assertTrue($this->pode($env, $lista, 'ana@exemplo.invalid'));
            $this->assertTrue($this->pode($env, $lista, 'Qualquer@Equipe.invalid'));
            $this->assertFalse($this->pode($env, $lista, 'bia@exemplo.invalid'));
            $this->assertFalse($this->pode($env, $lista, 'x@outra-equipe.invalid'));
            $this->assertFalse($this->pode($env, $lista, 'x@sub.equipe.invalid'));
        }
    }
}
