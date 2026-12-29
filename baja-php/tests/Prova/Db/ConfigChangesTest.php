<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;

/**
 * "O que muda nos resultados": what the editor shows BEFORE a save must be
 * what the save then does (BAJAAPP-35).
 *
 * The preview works everything out in memory and stores nothing. So each
 * test asks for the preview, writes down what is stored, saves, and compares
 * what really changed with what was promised. The made-up event is explained
 * in ConfigWorldTestCase.
 */
final class ConfigChangesTest extends ConfigWorldTestCase
{
    protected const EVENT = '12CG';

    /** @return array<string, array<int, array<string, mixed>>> the stored points, by prova and car */
    private function points(): array
    {
        $statement = $this->world->database->prepare('SELECT prova_id, equipe_id, pontos FROM input WHERE evento_id = ? ORDER BY 1, 2');
        $statement->execute([self::EVENT]);
        $points = [];
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$prova, $car, $pontos]) {
            $points[$prova][(int) $car] = (array) json_decode((string) $pontos, true);
        }
        return $points;
    }

    /** Asks for the preview, checks that it stored nothing, saves, and compares. Gives the preview. */
    private function assertThePreviewIsWhatTheSaveDoes(string $kind, string $id, callable $edit): array
    {
        $page = $this->open($kind, $id);
        $typed = $edit($page);
        $before = $this->points();
        $changes = $this->press('check', $page, $typed + ['changes' => true])['changes'];
        $this->assertNotNull($changes);
        $this->assertSame($before, $this->points(), 'the preview stores nothing');

        $this->assertSame('saved', $this->press('save', $page, $typed)['result']);

        $after = $this->points();
        $really = [];
        foreach ($after as $prova => $cars) {
            foreach ($cars as $car => $values) {
                foreach ($values + ($before[$prova][$car] ?? []) as $name => $ignored) {
                    [$old, $new] = [$before[$prova][$car][$name] ?? null, $values[$name] ?? null];
                    if ($old !== $new) {
                        $really["$prova $car $name"] = [$old, $new];
                    }
                }
            }
        }
        $promised = [];
        foreach ($changes['provas'] as $prova) {
            foreach ($prova['cars'] as $car) {
                foreach ($car['values'] as $value) {
                    $promised["{$prova['id']} {$car['car']} {$value['name']}"] = [$value['before'], $value['after']];
                }
            }
        }
        $this->assertEquals($really, $promised);
        // Asked again after the save, nothing changes any more.
        $now = $this->press('check', $this->open($kind, $id), ['changes' => true])['changes'];
        $this->assertSame([[], []], [$now['provas'], $now['resultados']]);
        return $changes;
    }

    /**
     * NOR's formula turns around: now the SLOWEST car gets most. Cars 3 and 4
     * enter the top 2, so BON changes for all four; the overall page changes;
     * and the page of the lap counting is not even mentioned.
     */
    public function testAFormulaThatReachesAnotherProvaThroughThePositions(): void
    {
        $this->assertSame([1 => 10, 2 => 10, 3 => 0, 4 => 0], array_intersect_key($this->world->points('BON'), [1 => 0, 2 => 0, 3 => 0, 4 => 0]));

        $changes = $this->assertThePreviewIsWhatTheSaveDoes('prova', 'NOR',
            static fn(array $page): array => ['text' => str_replace('ROUND(100 * $Tmin / $T, 2) + $PEN', '$T', $page['text'])]);

        $this->assertSame(['NOR', 'BON'], array_column($changes['provas'], 'id'));
        $this->assertEqualsCanonicalizing(['12CG_NOR', '12CG_GER'], array_column($changes['resultados'], 'id'));
        $overall = array_column(array_column($changes['resultados'], null, 'id')['12CG_GER']['cars'], null, 'car');
        $this->assertSame(['before' => 1, 'after' => 4], $overall[1]['position']);
        $this->assertSame(['before' => 4, 'after' => 1], $overall[4]['position']);
        $this->assertSame(['name' => 'Pontos', 'before' => '25', 'after' => '50'], array_values(array_filter($overall[4]['values'], static fn(array $value): bool => $value['name'] === 'Pontos'))[0]);
    }

    /** The resultado NOR now ranks the slowest first. No point of NOR changes, but BON reads its positions. */
    public function testAResultadoOtherProvasReadPositionsFrom(): void
    {
        $changes = $this->assertThePreviewIsWhatTheSaveDoes('resultado', 'NOR',
            static fn(array $page): array => ['text' => preg_replace('/"pos": "[^"]*"/', '"pos_order": "asc", "pos": "Pontos"', $page['text'], 1)]);

        $this->assertSame(['BON'], array_column($changes['provas'], 'id'));
        $this->assertContains('12CG_GER', array_column($changes['resultados'], 'id'));
    }

    /** Only a label of a field changes. The admin sees that no result does, and which pages were compared. */
    public function testAChangeThatTouchesNoResult(): void
    {
        $changes = $this->assertThePreviewIsWhatTheSaveDoes('prova', 'NOR',
            static fn(array $page): array => ['text' => str_replace('Penalidade', 'Punição', $page['text'])]);

        $this->assertSame([[], []], [$changes['provas'], $changes['resultados']]);
        $this->assertEqualsCanonicalizing(['12CG_NOR', '12CG_GER'], array_column($changes['unchanged'], 'id'));
    }
}
