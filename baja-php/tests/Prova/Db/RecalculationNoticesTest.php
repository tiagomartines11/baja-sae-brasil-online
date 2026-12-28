<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Notas\Recalculations;
use Baja\Notas\ScoreRows;
use Baja\Site\OneSignalClient;
use Baja\Site\ResultsInTheApp;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;

/**
 * Two things around a recalculation (BAJAAPP-136).
 *
 * The team is told its new points on its phones. The points now exist only
 * after the recalculation, so the notification waits for it: a save leaves
 * the car's number with the prova's mark, and whoever works the points out
 * sends the messages afterwards. (No message leaves these tests: they put a
 * function in the place of the service.)
 *
 * And the old spreadsheet's "truncate", which deletes every score of a prova.
 */
final class RecalculationNoticesTest extends JudgeWorldTestCase
{
    protected const EVENT = '08SE';

    protected function tearDown(): void
    {
        OneSignalClient::useTransport(null);
        parent::tearDown();
    }

    /** Three saves, of two cars, wait for one recalculation: each team gets one message, with its new points, that opens its own page in the app. */
    public function testEachTeamIsToldOnceAndAfterThePoints(): void
    {
        $this->world->putScore('NOR', 1, ['T' => 10, 'PEN' => 0]);
        $this->world->putScore('NOR', 2, ['T' => 20, 'PEN' => 0]);
        $sent = $opens = [];
        OneSignalClient::useTransport(function (array $message) use (&$sent, &$opens): bool {
            $sent[] = $message['contents']['en'];
            $opens[] = $message['url'];
            return true;
        });
        foreach ([1, 2, 1] as $car) {
            Recalculations::request(self::EVENT, 'NOR', $car);
        }
        $this->assertSame([], $sent, 'nothing before the points exist');

        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));

        $this->assertSame(['#1 - Prova normal: 100', '#2 - Prova normal: 50'], $sent);
        $this->assertSame([ResultsInTheApp::teamAddress(self::EVENT, 1), ResultsInTheApp::teamAddress(self::EVENT, 2)], $opens);
        Recalculations::request(self::EVENT, 'NOR');
        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));
        $this->assertCount(2, $sent, 'and nobody is told twice');
    }

    /** The service does not answer: one try, not one per car, and the points are there all the same. */
    public function testAServiceThatDoesNotAnswerIsTriedOnce(): void
    {
        $tries = 0;
        OneSignalClient::useTransport(function () use (&$tries): bool {
            $tries++;
            return false;
        });
        foreach ([1, 2, 3] as $car) {
            $this->world->putScore('NOR', $car, ['T' => 10 * $car, 'PEN' => 0]);
            Recalculations::request(self::EVENT, 'NOR', $car);
        }

        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));

        $this->assertSame(1, $tries);
        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertEquals([1 => 100, 2 => 50, 3 => 33.33], $this->world->points('NOR'));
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
