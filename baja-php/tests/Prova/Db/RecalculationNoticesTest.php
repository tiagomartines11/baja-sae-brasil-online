<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Tests\Push\Support\PushWorld;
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
     * SITUATION: the event hides spoilers. "Prova normal" is in a table with
     * a hidden column.
     * EXPECTED: the team hears that its points are there, not which. When the
     * event is over, or the table hides nothing, it hears them as always.
     */
    public function testAHiddenPointIsNotSaid(): void
    {
        $this->world->putScore('NOR', 1, ['T' => 10, 'PEN' => 0]);
        $this->world->addResultado('ZZH', 'Tabela', ['NOR'], '$PONTOS_NOR');
        $columns = fn(string $json) => $this->world->execute('UPDATE resultado SET colunas = ? WHERE evento_id = ? AND nome = ?', [$json, self::EVENT, 'Tabela']);
        $said = function (int $spoilers): string {
            $this->world->execute('UPDATE evento SET spoilers = ? WHERE evento_id = ?', [$spoilers, self::EVENT]);
            Recalculations::request(self::EVENT, 'NOR', 1);
            JudgeWorld::asInARequest(function (): void {
                \Baja\Model\Map\EventoTableMap::clearInstancePool();
                \Baja\Model\Map\ResultadoTableMap::clearInstancePool();
                Recalculations::run(self::EVENT, 'NOR');
            });
            $messages = $this->messages();
            return end($messages)['texto'];
        };
        $hides = '{"colunas": [{"header": "Pontos", "val": "1", "val_spoilers": "\\"?\\""}]}';

        $columns($hides);
        $this->assertSame('#1 - Prova normal', $said(1));
        $this->assertSame('#1 - Prova normal: 100', $said(0));
        $columns('{"colunas": [{"header": "Pontos", "val": "1"}]}');
        $this->assertSame('#1 - Prova normal: 100', $said(1));
        $columns($hides);
        $this->world->execute("UPDATE resultado SET inputs = '| LAP |' WHERE evento_id = ? AND nome = 'Tabela'", [self::EVENT]);
        $this->assertSame('#1 - Prova normal: 100', $said(1), 'the table is about another prova');
    }

    /**
     * SITUATION: writing one of the messages fails.
     * EXPECTED: the points are there all the same. A notification never
     * undoes a score.
     */
    public function testAFailedNotificationDoesNotUndoThePoints(): void
    {
        $this->world->putScore('NOR', 1, ['T' => 10, 'PEN' => 0]);
        $this->world->putScore('NOR', 2, ['T' => 20, 'PEN' => 0]);
        Recalculations::request(self::EVENT, 'NOR', 1);
        Recalculations::request(self::EVENT, 'NOR', 2);

        // MySQL refuses the message of car 2, and only that one.
        $db = WritableTestDatabase::separatePdo();
        $db->exec("CREATE TRIGGER push_mensagem_test BEFORE INSERT ON push_mensagem FOR EACH ROW
                   IF NEW.equipes = CAST('[2]' AS JSON) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF");
        try {
            JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));
        } finally {
            $db->exec('DROP TRIGGER push_mensagem_test');
        }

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

    /**
     * SITUATION: 200 phones follow car 1, and their push service takes 20
     * seconds to answer each request.
     * EXPECTED: publishing the points does not wait for it, and it hears
     * nothing: sending is the worker's job.
     */
    public function testAPushServiceInTroubleDoesNotSlowAScore(): void
    {
        $con = WritableTestDatabase::propel();
        $phones = PushWorld::start();
        for ($i = 0; $i < 200; $i++) {
            $phones->phone($con, 'slow', [[self::EVENT, 1]]);
        }
        $this->world->putScore('NOR', 1, ['T' => 10, 'PEN' => 0]);
        Recalculations::request(self::EVENT, 'NOR', 1);

        $start = hrtime(true);
        JudgeWorld::asInARequest(fn() => Recalculations::run(self::EVENT, 'NOR'));
        $ms = (hrtime(true) - $start) / 1e6;
        $con->exec("DELETE FROM push_aparelho WHERE servico = 'teste'");

        $this->assertCount(1, $this->messages());
        $this->assertSame(0, $phones->requests());
        $this->assertLessThan(3000, $ms, 'the time of the points themselves');
    }
}
