<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\ConfigStore;
use Baja\Configuracao\ConfigValidator;
use Baja\Configuracao\Draft;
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
    /** @return list<array{ConfigKind, string, string}> */
    private static function all(): array
    {
        $all = [];
        $rows = ConfigStore::connection()->query(
            "SELECT 'prova', evento_id, prova_id FROM prova UNION ALL SELECT 'resultado', evento_id, resultado_id FROM resultado UNION ALL SELECT 'menu', evento_id, '' FROM evento"
        );
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as [$kind, $eventId, $id]) {
            $all[] = [ConfigKind::from($kind), (string) $eventId, (string) $id];
        }
        return $all;
    }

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
        foreach (self::all() as [$kind, $eventId, $id]) {
            $stored = ConfigStore::read($kind, $eventId, $id);
            if ($stored === null) {
                continue;  // the event of another test, removed since the list was made
            }
            $config = $stored->config;
            $typed = new Draft($kind, $eventId, $id, $config->name, $config->provas, $config->json->pretty());
            $connection->beginTransaction();
            try {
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

    /** What is wrong in an old config never blocks saving it: only errors that a save adds do. */
    public function testNoStoredConfigIsBlockedByItsOwnErrors(): void
    {
        $blocked = [];
        foreach (self::all() as [$kind, $eventId, $id]) {
            $config = ConfigStore::read($kind, $eventId, $id)?->config;
            foreach ($config === null ? [] : ConfigValidator::problems($config, $config) as $problem) {
                if ($problem->blocks()) {
                    $blocked[] = "$kind->value $eventId $id: $problem->message";
                }
            }
        }
        $this->assertSame([], $blocked);
    }
}
