<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db\Support;

use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Propel;

/**
 * What the tests of the judges' saves share: the made-up event (JudgeWorld),
 * new for every test, and short ways to open and send the judge's pages
 * (JuizPages runs the real page files).
 *
 * They write, so only with BAJA_TEST_DB=1:
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite prova-db
 */
abstract class JudgeWorldTestCase extends TestCase
{
    use JuizPages;

    /** The event's id, different in every class, so classes can run side by side. */
    protected const EVENT = '';

    protected JudgeWorld $world;

    private ?string $token = null;

    protected function setUp(): void
    {
        $skipped = WritableTestDatabase::whyUnavailable();
        if ($skipped !== null) {
            $this->markTestSkipped($skipped);
        }
        Propel::disableInstancePooling();  // see WritableTestDatabase, which does it only once
        $this->world = new JudgeWorld(WritableTestDatabase::separatePdo(), static::EVENT, 'zz136_' . strtolower(static::EVENT));
        $this->world->create();
    }

    protected function tearDown(): void
    {
        if (isset($this->world)) {
            $this->world->remove();
        }
    }

    /** Back to how PHP starts: the test classes that run after this one count on it. */
    public static function tearDownAfterClass(): void
    {
        Propel::enableInstancePooling();
    }

    /** The page a judge fills in for one car. */
    protected function openEntry(string $prova, int $car, ?string $judge = null): array
    {
        return $this->openPage(static::EVENT, 'entry.php', $judge ?? $this->world->judge, ['p' => $prova, 't' => (string)$car]);
    }

    /**
     * Presses a button of that page ("Salvar" unless said otherwise), with
     * these fields filled in. Without '_versao' among them it is a form that
     * was already open when versions were introduced.
     */
    protected function saveEntry(string $prova, int $car, array $fields, string $button = 'Salvar', ?string $judge = null): array
    {
        return $this->runPage($this->entryRequest($prova, $car, $fields, $button, $judge));
    }

    /** The same request, not sent yet: for runPagesTogether(). */
    protected function entryRequest(string $prova, int $car, array $fields, string $button = 'Salvar', ?string $judge = null): array
    {
        return ['page' => 'save_entry.php', 'username' => $judge ?? $this->world->judge, 'event' => static::EVENT,
            'get' => ['p' => $prova, 't' => (string)$car], 'post' => ['_csrf' => $this->token(), 'submit' => $button] + $fields];
    }

    /** The version a page's form carries, to send back with it; null when it carries none. */
    protected static function versionIn(string $html): ?string
    {
        return preg_match('/name="_versao" value="(\d+)"/', $html, $found) ? $found[1] : null;
    }

    /** "Deletar Nota" (on a lap counting prova, "Limpar campos manuais"). */
    protected function deleteEntry(string $prova, int $car, array $fields = [], ?string $judge = null): array
    {
        return $this->submitForm(static::EVENT, 'save_entry.php', $judge ?? $this->world->judge, ['p' => $prova, 't' => (string)$car],
            ['_csrf' => $this->token(), 'delete' => 'Deletar Nota'] + $fields);
    }

    /** The form of a rolling prova: choose the car, fill in, save. */
    protected function saveRolling(string $prova, int $car, array $fields, string $button = 'Salvar'): array
    {
        return $this->submitForm(static::EVENT, 'save_rolling_entry.php', $this->world->judge, ['p' => $prova],
            ['_csrf' => $this->token(), 'submit' => $button, 'team' => (string)$car] + $fields);
    }

    /** The form's security token: the same for every form of one login, so it is read once. */
    protected function token(): string
    {
        return $this->token ??= $this->formTokenIn($this->openEntry('NOR', 1)['body']);
    }

    /** NOR's fields as the form sends them: a complete first group, the second one empty. */
    protected static function normalFields(string $time, array $others = []): array
    {
        return $others + ['PRES' => 'SIM', 'T' => $time, 'PEN' => '0', 'HORA' => '10:30', 'NOTA' => ''];
    }
}
