<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Configuracao\ConfigStore;
use Baja\Configuracao\OpenCheck;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Every config of every event in the development database (about 770, from
 * more than ten years of competitions) opens in the new editor and is saved
 * again without a difference (BAJAAPP-35).
 *
 * The editor does not show the stored text: it shows it with one key per
 * line. Here each config is laid out like that, written to the database, and
 * read back. Not one byte may be another. Each write is undone at once.
 */
final class ConfigSeedTest extends TestCase
{
    protected function setUp(): void
    {
        $skipped = WritableTestDatabase::whyUnavailable();
        if ($skipped !== null) {
            $this->markTestSkipped($skipped);
        }
    }

    public function testEveryConfigIsStoredAsItWas(): void
    {
        $connection = ConfigStore::connection();
        $different = [];
        $checked = 0;
        foreach (OpenCheck::all() as [$kind, $eventId, $id]) {
            $stored = ConfigStore::read($kind, $eventId, $id);
            if ($stored === null) {
                continue;  // the event of another test, removed since the list was made
            }
            $config = $stored->config;
            $typed = OpenCheck::untouched($config);
            $connection->beginTransaction();
            try {
                // Most of them have ended, and would refuse it.
                $connection->prepare('UPDATE evento SET finalizado = 0 WHERE evento_id = ?')->execute([$eventId]);
                ConfigStore::write($typed, null);
                $after = ConfigStore::read($kind, $eventId, $id);
            } finally {
                $connection->rollBack();
            }
            if ($after->version !== $stored->version || !$typed->sameAs($config)) {
                $different[] = "$kind->value $eventId $id";
            }
            $checked++;
        }
        $this->assertSame([], $different);
        $this->assertGreaterThan(700, $checked);
    }

    /**
     * What is wrong in an old config never blocks saving it: only errors that
     * a save adds do. scripts/config-open-check.php says the same of a
     * database no test can write to, such as the staging one.
     */
    public function testNoStoredConfigIsBlockedByItsOwnErrors(): void
    {
        $said = '';
        $exit = OpenCheck::run(static function (string $text) use (&$said): void {
            $said .= $text;
        });

        $this->assertStringContainsString(' 0 would not be saved as they are', $said);
        $this->assertSame(0, $exit);
    }
}
