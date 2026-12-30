<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Contagem\Service\RedisClient;
use Baja\Tests\Prova\Db\Support\AppApi;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;
use Baja\Tests\Support\WritableTestDatabase;

/**
 * The app's API for entering scores, /api/app/scores (BAJAAPP-136).
 *
 * The rules for a save are the ones of today's pages, in one service, and
 * their tests are in JudgeSavesTest, JudgeConflictsTest and
 * RollingCorrectionsTest. Here the questions are:
 *
 *   - does the same entry give the SAME stored data, points and log through
 *     the API as through the old page?
 *   - does each side notice what the other one saved?
 *   - does the app get everything its screens show, and only who may?
 *
 * The API's code runs here as in production, with the real database. Only the
 * forum login is made up. Every answer is compared with the contract,
 * docs/app-api.yaml.
 */
final class ScoresApiTest extends JudgeWorldTestCase
{
    protected const EVENT = '12SE';

    use AppApi;

    private int $sent = 0;

    /** @return array<string, mixed> */
    private function load(string $prova, string $more = '', ?string $judge = null): array
    {
        $answer = $this->call('GET', '/api/app/scores?evt=' . self::EVENT . "&p=$prova$more", judge: $judge);
        $this->assertSame(200, $answer->status);
        return self::json($answer);
    }

    /** @return array<string, mixed> the car's part of what load() gives */
    private function car(string $prova, int $car): array
    {
        return array_column($this->load($prova)['sheet']['cars'], null, 'number')[$car];
    }

    /** One save, as the app sends it: over the version stored now, unless $changes says another. */
    private function send(string $prova, int $car, string $action, array $values = [], array $changes = [], ?string $judge = null): array
    {
        $sheet = $this->load($prova)['sheet'];
        $answer = $this->call('POST', '/api/app/scores?evt=' . self::EVENT . "&p=$prova", $changes + [
            'id' => sprintf('00000000-0000-4000-8000-%012d', ++$this->sent),
            'action' => $action,
            'car' => $car,
            'form' => $sheet['form'],
            'version' => $action === 'add' ? null : array_column($sheet['cars'], 'version', 'number')[$car],
            'values' => $values,
        ], $judge);
        $this->assertSame(200, $answer->status, (string)json_encode($answer->body));
        return self::json($answer);
    }

    /** Every kind of entry this event has, to be made both ways. */
    public static function entries(): array
    {
        return [
            'normal, every kind of field' => ['NOR', ['PRES' => 'NÃO', 'T' => '12.34', 'PEN' => '-1.5', 'HORA' => '09:05', 'ITENS' => ['A', 'C'], 'NOTA' => '10']],
            'normal, only the first group' => ['NOR', ['PRES' => 'SIM', 'T' => '7', 'PEN' => '0', 'HORA' => '10:30', 'NOTA' => '']],
            'normal, a refused value' => ['NOR', ['PRES' => 'SIM', 'T' => '-7', 'PEN' => '0', 'HORA' => '10:30', 'NOTA' => '']],
            'rolling' => ['ROL', ['PTS' => '5', 'MOT' => 'Bandeira']],
            'lap counting' => ['LAP', ['DESCLAS' => 'SIM']],
        ];
    }

    /**
     * Car 7 is saved on the old page and car 8 through the API, with the same
     * values. What is stored, the points and the log lines are the same.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('entries')]
    public function testTheApiAndTheOldPageStoreTheSame(string $prova, array $values): void
    {
        $this->world->putScore('LAP', 7, ['VOLTAS' => 10, 'LAST' => 100, 'BEST' => 9]);
        $this->world->putScore('LAP', 8, ['VOLTAS' => 10, 'LAST' => 100, 'BEST' => 9]);

        $prova === 'ROL' ? $this->saveRolling('ROL', 7, $values) : $this->saveEntry($prova, 7, $values);
        $answer = $this->send($prova, 8, $prova === 'ROL' ? 'add' : 'save', $values);

        $stored = fn(int $car) => preg_replace('/"ts": \d+/', '"ts": 0', (string)$this->world->one(
            'SELECT dados FROM input WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?', [self::EVENT, $prova, $car]
        ));
        $this->assertSame($stored(7), $stored(8));
        $this->assertSame($this->world->points($prova)[7] ?? null, $this->world->points($prova)[8] ?? null);
        $this->assertSame($this->world->version($prova, 7), $this->world->version($prova, 8));
        $log = array_map(fn(array $line) => [$line['user'], array_diff_key($line['data'], ['ts' => 0])], $this->world->logLines($prova));
        $this->assertSame(($values['T'] ?? '') === '-7' ? 'invalid' : 'saved', $answer['result']);
        if ($answer['result'] === 'saved') {
            $this->assertCount(2, $log);
            $this->assertEquals($log[0], $log[1]);
            $this->assertSame($this->world->version($prova, 8), $answer['version']);
        }
        $this->assertFalse($this->world->isOutdated($prova), 'the points were worked out after the answer');
    }

    /** What the screens show: the prova, its fields with their rules, the present cars and what is stored. */
    public function testOneCallHasEverythingTheScreensShow(): void
    {
        $this->saveEntry('NOR', 3, self::normalFields('10', ['ITENS' => ['A', 'B']]));

        $answer = $this->load('NOR');
        $sheet = $answer['sheet'];

        $this->assertSame(['Prova normal', 'normal'], [$sheet['name'], $sheet['kind']]);
        $fields = array_column($sheet['fields'], null, 'code');
        $this->assertSame(['PRES', 'T', 'PEN', 'HORA', 'ITENS', 'NOTA'], array_keys($fields));
        $this->assertSame(['number', 2, false], [$fields['T']['type'], $fields['T']['precision'], $fields['T']['negative']]);
        $this->assertSame([['label' => 'Bom', 'value' => '10'], ['label' => 'Ruim', 'value' => '0']], $fields['NOTA']['options']);
        $this->assertTrue($fields['ITENS']['multiple']);
        $cars = array_column($sheet['cars'], null, 'number');
        $this->assertCount(JudgeWorld::CARS - 1, $cars);
        $this->assertArrayNotHasKey(JudgeWorld::ABSENT, $cars, 'as in the old list');
        $this->assertSame('10', $cars[3]['values']['T'], 'as the old form shows it, not 10.0');
        $this->assertSame('A,B', $cars[3]['values']['ITENS']);
        $this->assertArrayNotHasKey('NOTA', $cars[3]['values']);
        $this->assertSame([1, true, 0, false], [$cars[3]['version'], $cars[3]['exists'], $cars[4]['version'], $cars[4]['exists']]);
    }

    /** The lap counting's fields are shown, marked as not for typing, and clearing keeps them. */
    public function testALapCountingProvaOnlyLetsThePeoplesFieldsBeTyped(): void
    {
        $this->world->putScore('LAP', 7, ['VOLTAS' => 10, 'LAST' => 100, 'BEST' => 9]);
        $this->assertSame('laps', $this->load('LAP')['sheet']['kind']);
        $counted = array_column($this->load('LAP')['sheet']['fields'], 'counted', 'code');
        $this->assertSame(['VOLTAS' => true, 'LAST' => true, 'BEST' => true, 'DESCLAS' => false], $counted);

        $this->send('LAP', 7, 'save', ['DESCLAS' => 'SIM']);
        $answer = $this->send('LAP', 7, 'clear');

        $this->assertSame('saved', $answer['result']);
        $this->assertSame(['VOLTAS' => '10', 'LAST' => '100', 'BEST' => '9'], $answer['stored']['values']);
    }

    /**
     * An open screen asks every 10 seconds. With nothing new the answer has
     * no sheet, only a few bytes. After another judge saves, it has one.
     */
    public function testAskingAgainIsShortUntilSomethingChanges(): void
    {
        $first = $this->load('NOR');

        $again = $this->load('NOR', '&state=' . $first['state']);
        $this->assertNull($again['sheet']);
        $this->assertLessThan(200, strlen((string)json_encode(['phones' => []] + $again)));

        $this->saveEntry('NOR', 3, self::normalFields('10'), judge: $this->world->otherJudge);
        $after = $this->load('NOR', '&state=' . $first['state']);
        $this->assertNotNull($after['sheet']);
        $this->assertNotSame($first['state'], $after['state']);
    }

    /** Recalculating changes the points and nothing on this screen: no judge downloads it all again for that. */
    public function testOtherCarsPointsAreNotNews(): void
    {
        $this->saveEntry('NOR', 3, self::normalFields('10'));
        $state = $this->load('NOR')['state'];

        $this->world->pointsAfterAFullRecalculation('NOR');

        $this->assertNull($this->load('NOR', "&state=$state")['sheet']);
    }

    /**
     * Ana has the car open in the app; Bruno saves it on the old page. Ana is
     * refused, sees both values, who and when, and what is stored now. Over
     * the new version, her second try is accepted.
     */
    public function testAConflictWithTheOldPage(): void
    {
        $opened = $this->car('NOR', 7)['version'];
        $this->saveEntry('NOR', 7, self::normalFields('10.25'), judge: $this->world->otherJudge);

        $refused = $this->send('NOR', 7, 'save', self::normalFields('9.75'), ['version' => $opened]);

        $this->assertSame('conflict', $refused['result']);
        $this->assertNull($refused['version']);
        $this->assertSame($this->world->otherJudge, $refused['conflict']['by']);
        $this->assertSame(['T' => ['typed' => '9.75', 'stored' => '10.25']], $refused['conflict']['fields']);
        $this->assertSame('10.25', $refused['stored']['values']['T']);
        $this->assertEquals(10.25, $this->world->stored('NOR', 7)['T'], 'nothing was overwritten');

        $again = $this->send('NOR', 7, 'save', self::normalFields('9.75'), ['version' => $refused['stored']['version']]);
        $this->assertSame('saved', $again['result']);
    }

    /** The other way round: saved in the app, refused on the old page that was open. */
    public function testTheOldPageNoticesASaveMadeInTheApp(): void
    {
        $opened = self::versionIn($this->openEntry('NOR', 7)['body']);
        $this->send('NOR', 7, 'save', self::normalFields('10.25'));

        $refused = $this->saveEntry('NOR', 7, self::normalFields('9.75') + ['_versao' => $opened], judge: $this->world->otherJudge);

        $this->assertSame(409, $refused['status']);
        $this->assertStringContainsString('10.25', $refused['body']);
    }

    /** Clearing follows the same rule, and the judge sees what is there before trying again. */
    public function testClearingACarSomebodyJustSavedIsRefused(): void
    {
        $this->send('NOR', 7, 'save', self::normalFields('10.25'));
        $opened = $this->car('NOR', 7)['version'];
        $this->send('NOR', 7, 'save', self::normalFields('11'), judge: $this->world->otherJudge);

        $refused = $this->send('NOR', 7, 'clear', [], ['version' => $opened]);
        $this->assertSame('conflict', $refused['result']);
        $this->assertSame('11', $refused['stored']['values']['T']);

        $this->assertSame('saved', $this->send('NOR', 7, 'clear')['result']);
        $this->assertFalse($this->car('NOR', 7)['exists']);
    }

    /** Type a penalty wrong, correct it, and remove another: what a judge at the endurance does. */
    public function testARollingEntryIsCorrectedAndRemoved(): void
    {
        $this->send('ROL', 7, 'add', ['PTS' => '50', 'MOT' => 'Excesso']);
        $added = $this->send('ROL', 7, 'add', ['PTS' => '10', 'MOT' => 'Bandeira']);
        [$first, $second] = $added['stored']['entries'];
        $this->assertSame(['PTS' => '50', 'MOT' => 'Excesso'], $first['values']);
        $this->assertStringStartsWith(date('Y-m-d'), $first['at']);

        $corrected = $this->send('ROL', 7, 'correct', ['PTS' => '5', 'MOT' => 'Excesso'], ['entry' => $first['id']]);
        $this->assertSame('saved', $corrected['result']);
        $this->assertSame(['5', '10'], array_map(fn(array $entry) => $entry['values']['PTS'], $corrected['stored']['entries']));

        $removed = $this->send('ROL', 7, 'remove', [], ['entry' => $second['id']]);
        $this->assertSame('saved', $removed['result']);
        $this->assertEquals([5], array_column($this->world->stored('ROL', 7)['entries'], 'PTS'));

        $gone = $this->send('ROL', 7, 'remove', [], ['entry' => $second['id']]);
        $this->assertSame(['conflict', true], [$gone['result'], $gone['conflict']['deleted']]);
    }

    /** The answer was lost and the phone sends the same penalty again: one penalty. */
    public function testTheSameSaveTwiceCountsOnce(): void
    {
        $id = ['id' => '3b1f0c52-7d4e-4a91-9c39-5e0c7a1b2d3f'];
        $first = $this->send('ROL', 7, 'add', ['PTS' => '10', 'MOT' => 'Excesso'], $id);
        $second = $this->send('ROL', 7, 'add', ['PTS' => '10', 'MOT' => 'Excesso'], $id);

        $this->assertSame([$first['result'], $first['version']], [$second['result'], $second['version']]);
        $this->assertCount(1, $this->world->stored('ROL', 7)['entries']);
    }

    /** The prova's fields changed while the save waited on the phone. It is refused, not stored as something else. */
    public function testASaveFromAnOlderForm(): void
    {
        $form = $this->load('ROL')['sheet']['form'];
        $this->world->execute("UPDATE prova SET params = JSON_SET(params, '$.inputs[0].name', 'Pontos perdidos') WHERE evento_id = ? AND prova_id = 'ROL'", [self::EVENT]);

        $answer = $this->send('ROL', 7, 'add', ['PTS' => '10', 'MOT' => 'Excesso'], ['form' => $form]);

        $this->assertSame('form_changed', $answer['result']);
        $this->assertNull($this->world->stored('ROL', 7));
    }

    /** A value that is not allowed comes back with the same words as on the old page. */
    public function testARefusedValueSaysWhy(): void
    {
        $answer = $this->send('NOR', 7, 'save', self::normalFields('1,5'));

        $this->assertSame('invalid', $answer['result']);
        $this->assertStringContainsString($answer['errors']['T'], html_entity_decode($this->saveEntry('NOR', 7, self::normalFields('1,5'))['body']));
        $this->assertNull($this->world->stored('NOR', 7));
    }

    /** A request that is not shaped as the contract says is a mistake of the app: nothing is even tried. */
    public function testAMalformedSaveIsRefused(): void
    {
        $good = ['id' => '3b1f0c52-7d4e-4a91-9c39-5e0c7a1b2d3f', 'action' => 'save', 'car' => 7, 'form' => str_repeat('0', 16), 'version' => 0, 'values' => []];
        $spoiled = [
            'id' => ['id' => '7'], 'action' => ['action' => 'add'], 'car' => ['car' => '7'], 'form' => ['form' => ''], 'version' => ['version' => null],
            'entry' => ['entry' => '1-000000000000'], 'values' => ['values' => ['T' => 10]], 'phone' => ['phone' => 'x'], 'waiting' => ['waiting' => -1], 'more' => ['more' => 1],
        ];
        foreach ($spoiled as $field => $change) {
            $answer = $this->call('POST', '/api/app/scores?evt=' . self::EVENT . '&p=NOR', $change + $good);
            $this->assertSame([422, [$field]], [$answer->status, array_keys($answer->body['fields'] ?? [])], $field);
        }
    }

    /**
     * Who may type scores in one prova sees and saves that one only. Another
     * prova, another event and one that does not exist get the same answer.
     */
    public function testOnlyWhoMayEnterScoresThere(): void
    {
        $this->world->addProva('OUT', 'Prova de outros juízes', ['inputs' => [['code' => 'T', 'name' => 'Tempo', 'type' => 'number', 'pass' => 1]]]);
        foreach (['evt=' . self::EVENT . '&p=OUT', 'evt=26BR&p=AVF', 'evt=' . self::EVENT . '&p=ZZZ'] as $place) {
            foreach (['GET', 'POST'] as $method) {
                $answer = $this->call($method, "/api/app/scores?$place", $method === 'POST' ? ['x' => 1] : null);
                $this->assertSame([403, 'forbidden'], [$answer->status, $answer->body['code']], "$method $place");
            }
        }
    }

    /** Tournaments have no screen in the app: the answer says where to go. */
    public function testATournamentIsNotEnteredHere(): void
    {
        $this->world->addProva('TOR', 'Torneio', ['type' => 'tournament', 'inputs' => [['code' => 'T', 'name' => 'Tempo', 'type' => 'number', 'pass' => 1]]]);
        $this->world->letJudgeScore('TOR');

        $this->assertSame(404, $this->call('GET', '/api/app/scores?evt=' . self::EVENT . '&p=TOR')->status);
    }

    /**
     * Before the results are trusted, the prova's page lists the phones. Ana's
     * said it holds 2 saves; Bruno's holds none. Those with something unsent
     * come first. When Bruno logs in on Ana's phone, her line stays.
     */
    public function testTheListOfPhones(): void
    {
        RedisClient::get()?->del('notas:aparelhos:' . self::EVENT . ':ROL');  // what an earlier run left
        [$ana, $bruno] = [$this->world->judge, $this->world->otherJudge];
        $this->load('ROL', '&phone=00000000000000b1&waiting=0', $bruno);
        $phones = $this->load('ROL', '&phone=00000000000000a1&waiting=2&attention=1', $ana)['phones'];

        $this->assertSame([$ana, 2, 1, true], [$phones[0]['username'], $phones[0]['waiting'], $phones[0]['attention'], $phones[0]['this_phone']]);
        $this->assertSame([$bruno, 0, false], [$phones[1]['username'], $phones[1]['waiting'], $phones[1]['this_phone']]);
        $this->assertLessThan(5, $phones[1]['seconds_ago']);

        $this->load('ROL', '&phone=00000000000000a1&waiting=0', $bruno);
        $waiting = array_filter($this->load('ROL')['phones'], fn(array $phone) => $phone['waiting'] > 0);
        $this->assertSame([$ana], array_column($waiting, 'username'));

        // Her phone sends them, and each save says how many are left.
        $this->send('ROL', 7, 'add', ['PTS' => '10', 'MOT' => 'Excesso'], ['phone' => '00000000000000a1', 'waiting' => 0]);
        $this->assertSame([0], array_values(array_unique(array_column($this->load('ROL')['phones'], 'waiting'))));
    }

    /** Whoever asks without the session's token gets the scores, and no phone is noted. */
    public function testAPhoneIsNotedOnlyForOurOwnPage(): void
    {
        RedisClient::get()?->del('notas:aparelhos:' . self::EVENT . ':ROL');
        foreach ([null, 'another-token'] as $token) {
            $_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
            $this->assertSame([], $this->load('ROL', '&phone=00000000000000a1&waiting=9')['phones']);
        }
        $_SERVER['HTTP_X_CSRF_TOKEN'] = \Baja\Api\App\SessionToken::current();
        $this->assertCount(1, $this->load('ROL', '&phone=00000000000000a1&waiting=9')['phones']);
    }

    /**
     * SITUATION: Ana has used seven phones in this prova, one after another.
     * EXPECTED: the last five are listed. Bruno's, older than all, stays.
     */
    public function testAFewPhonesOfEachPerson(): void
    {
        [$ana, $bruno] = [$this->world->judge, $this->world->otherJudge];
        $this->notedBefore([100 => ['00000000000000b1', $bruno]] + array_combine(range(60, 10, 10), array_map(static fn(int $i): array => ["00000000000000a$i", $ana], range(1, 6))));
        $phones = $this->load('ROL', '&phone=00000000000000a7&waiting=0', $ana)['phones'];
        $this->assertSame([$bruno, $ana, $ana, $ana, $ana, $ana], array_column($phones, 'username'));
        $this->assertSame([100, 40, 30, 20, 10, 0], array_map(static fn(array $phone): int => (int) round($phone['seconds_ago'], -1), $phones));
    }

    /** A prova lists 300 phones at most: the longest silent leaves. Who was forgotten leaves too. */
    public function testTheMostPhonesOfAProva(): void
    {
        $before = [];
        for ($i = 1; $i <= 300; $i++) {
            $before[$i * 100] = [sprintf('%016x', $i), "zz_juiz_$i"];
        }
        $this->notedBefore($before + [3 * 86400 => ['00000000000000ff', 'zz_antigo']]);
        $names = array_column($this->load('ROL', '&phone=00000000000000a1&waiting=0')['phones'], 'username');
        $this->assertCount(300, $names);
        $this->assertContains($this->world->judge, $names);
        $this->assertContains('zz_juiz_299', $names);
        $this->assertNotContains('zz_juiz_300', $names);
        $this->assertSame(300, RedisClient::get()->hLen('notas:aparelhos:' . self::EVENT . ':ROL'));
    }

    /** @param array<int, array{string, string}> $phones seconds ago => [phone, whose] */
    private function notedBefore(array $phones): void
    {
        $redis = RedisClient::get();
        if ($redis === null) {
            $this->markTestSkipped('needs Redis');
        }
        $key = 'notas:aparelhos:' . self::EVENT . ':ROL';
        $redis->del($key);
        foreach ($phones as $ago => [$phone, $user]) {
            $redis->hSet($key, "$phone:$user", (string) json_encode([0, 0, time() - $ago]));
        }
    }
}
