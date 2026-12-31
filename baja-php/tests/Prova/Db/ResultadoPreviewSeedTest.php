<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\ConfigStore;
use Baja\Configuracao\OpenCheck;
use Baja\Configuracao\ResultadoPreview;
use Baja\Model\EventoQuery;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * "Como fica no site" (BAJAAPP-35), for every resultado of the development
 * database, from more than ten years of competitions: the table the editor
 * shows is the one the public results API gives, cell by cell. Only reads.
 */
final class ResultadoPreviewSeedTest extends TestCase
{
    protected function setUp(): void
    {
        $skipped = WritableTestDatabase::whyUnavailable();
        if ($skipped !== null) {
            $this->markTestSkipped($skipped);
        }
    }

    public function testEveryResultadoLooksAsOnTheSite(): void
    {
        [$different, $tables, $brackets] = [[], 0, 0];
        foreach (OpenCheck::all() as [$kind, $eventId, $id]) {
            // Events of other tests come and go: those of the seed have years from 14 on, and real names.
            if ($kind !== ConfigKind::Resultado || !preg_match('/^\\d\\d(BR|SU|SE|NE|NO)$/', $eventId)) {
                continue;
            }
            $stored = ConfigStore::read($kind, $eventId, $id);
            $event = EventoQuery::create()->findPk($eventId);
            if ($stored === null || $event === null) {
                continue;
            }
            $preview = ResultadoPreview::of($stored->config, null, []);
            if ($preview === null) {
                $brackets++;
                continue;
            }
            $published = ResultadoEndpoint::forEvento($event, ['id' => $id, 'display' => '1']);
            $asText = static fn(mixed $body): string => (string) json_encode(self::sorted((array) json_decode((string) json_encode($body), true)));
            // 24NE_GER is stored with a space too many after a prova's code. The editor takes it out.
            $site = ['prova_state' => null, 'provas' => array_map('trim', $published->body['provas'])] + (array) $published->body;
            if ($asText($preview['table']) !== $asText($site)) {
                $different[] = $id;
            }
            $tables++;
        }
        $this->assertSame([], $different);
        $this->assertGreaterThan(300, $tables);
        $this->assertLessThan(10, $brackets);
    }

    /** The names of the first level in one order. */
    private static function sorted(array $body): array
    {
        ksort($body);
        return $body;
    }
}
