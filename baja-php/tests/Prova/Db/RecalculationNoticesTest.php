<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Notas\Recalculations;
use Baja\Notas\ScoreRows;
use Baja\Site\ResultsInTheApp;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;
use Baja\Tests\Support\WritableTestDatabase;

/**
 * Two things around a recalculation (BAJAAPP-136).
 *
 * The team is told its new points on its phones. The points now exist only
 * after the recalculation, so the notification waits for it: a save leaves
 * the car's number with the prova's mark, and whoever works the points out
 * puts the messages in the queue of phone notifications (Baja\Push), in the
 * same transaction. (Nothing sends them here; tests/Push has that part.)
 *
 * And the old spreadsheet's "truncate", which deletes every score of a prova.
 */
final class RecalculationNoticesTest extends JudgeWorldTestCase
{
    protected const EVENT = '08SE';

    /** @return list<array<string, mixed>> the messages waiting to be sent */
    private function messages(): array
    {
        return WritableTestDatabase::separatePdo()
            ->query("SELECT texto, link, equipes, tipo FROM push_mensagem WHERE evento_id = '08SE' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Three saves, of two cars, wait for one recalculation: each team gets one message, with its new points, that opens its own page in the app. */
    public function testEachTeamIsToldOnceAndAfterThePoints(): void
    {
        $this->world->putScore('NOR', 1, ['T' => 10, 'PEN' => 0]);
        $this->world->putScore('NOR', 2, ['T' => 20, 'PEN' => 0]);
        foreach ([1, 2, 1] as $car) {
            Recalculations::request(self::EVENT, 'NOR', $car);
        }
        $this->assertSame([], $this->messages(), 'nothing before the points exist');

        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));

        $this->assertSame([
            ['texto' => '#1 - Prova normal: 100', 'link' => ResultsInTheApp::teamAddress(self::EVENT, 1), 'equipes' => '[1]', 'tipo' => 'nota'],
            ['texto' => '#2 - Prova normal: 50', 'link' => ResultsInTheApp::teamAddress(self::EVENT, 2), 'equipes' => '[2]', 'tipo' => 'nota'],
        ], $this->messages());
        Recalculations::request(self::EVENT, 'NOR');
        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));
        $this->assertCount(2, $this->messages(), 'and nobody is told twice');
    }

    /**
     * SITUATION: writing one of the messages fails.
     * EXPECTED: the points are there all the same. A notification never
     * undoes a score.
     */
    public function testAFailedNotificationDoesNotUndoThePoints(): void
    {
        $this->world->putScore('NOR', 1, ['T' => 10, 'PEN' => 0]);
        // 0 is not a team: Baja\Push\Audience refuses it, because it would mean everybody.
        $this->world->putScore('NOR', 0, ['T' => 20, 'PEN' => 0]);
        Recalculations::request(self::EVENT, 'NOR', 0);
        Recalculations::request(self::EVENT, 'NOR', 1);

        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));

        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertSame(['[1]'], array_column($this->messages(), 'equipes'));
    }

    /** A judge has car 1 open when the spreadsheet deletes everything: their save is refused, not mixed in. */
    public function testAFormOpenSinceBeforeATruncateIsRefused(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10.25'));
        $open = self::versionIn($this->openEntry('NOR', 1)['body']);

        ScoreRows::deleteAll(self::EVENT, 'NOR');

        $this->assertNull($this->world->stored('NOR', 1));
        $answer = $this->saveEntry('NOR', 1, self::normalFields('11.5') + ['_versao' => (string)$open]);
        $this->assertSame(409, $answer['status']);
        $this->assertStringContainsString('11.5', $answer['body'], 'what was typed is still on the screen');
        $this->assertNull($this->world->stored('NOR', 1));
    }
}
