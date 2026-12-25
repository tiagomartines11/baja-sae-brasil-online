<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Juiz;

use Baja\Juiz\RegistroDoUsuario;
use PHPUnit\Framework\TestCase;

/**
 * Which of a judge's score entries juiz/user.php shows (BAJAAPP-115).
 *
 * Each saved score is a row of the `log` table, named by its page:
 * "<event>_<prova>", e.g. "26BR_END" for the Enduro of 26BR. The page is
 * opened for one event, and used to show every row of the user, from every
 * event. These tests use made-up rows (no database).
 */
final class RegistroDoUsuarioTest extends TestCase
{
    /** A made-up log row: only its page matters here. */
    private static function entrada(string $pagina): object
    {
        return new class($pagina) {
            public function __construct(private string $pagina) {}
            public function getPagina(): string { return $this->pagina; }
        };
    }

    private static function paginas(array $resultado): array
    {
        return array_map(fn($e) => $e->getPagina(), $resultado['visiveis']);
    }

    /**
     * SITUATION: entries in 26BR's Enduro, in 26SE's Enduro, and a page
     * with a confusable name (26BR_ENDX is no prova of 26BR).
     * EXPECTED: only 26BR_END is shown, and the others are not even counted.
     */
    public function testOnlyThisEventsProvasAreShown(): void
    {
        $result = RegistroDoUsuario::filtrar(
            [self::entrada('26BR_END'), self::entrada('26SE_END'), self::entrada('26BR_ENDX')],
            '26BR', ['END', 'ACE'], false, fn() => false
        );

        $this->assertSame(['26BR_END'], self::paginas($result));
        $this->assertSame(0, $result['ocultas']);
    }

    /**
     * SITUATION: the event hides spoilers. The viewer may see the
     * Acceleration's data but not the Enduro's.
     * EXPECTED: the Acceleration entry is shown; the Enduro entry is not,
     * and is counted, so the page can say one was left out.
     */
    public function testDuringSpoilersOnlyProvasTheViewerMaySeeAreShown(): void
    {
        $result = RegistroDoUsuario::filtrar(
            [self::entrada('26BR_END'), self::entrada('26BR_ACE')],
            '26BR', ['END', 'ACE'], true, fn(string $prova) => $prova === 'ACE'
        );

        $this->assertSame(['26BR_ACE'], self::paginas($result));
        $this->assertSame(1, $result['ocultas']);
    }

    /** Without spoilers, who the viewer is does not matter (the function is not even asked). */
    public function testWithoutSpoilersEveryEntryOfTheEventIsShown(): void
    {
        $result = RegistroDoUsuario::filtrar(
            [self::entrada('26BR_END')],
            '26BR', ['END'], false, fn() => throw new \LogicException('not asked without spoilers')
        );

        $this->assertSame(['26BR_END'], self::paginas($result));
    }
}
