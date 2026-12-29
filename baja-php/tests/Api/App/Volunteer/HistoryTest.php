<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Voluntario\Historico;

/**
 * "Histórico no Baja", the card of the profile that changes one event at a
 * time (BAJAAPP-135).
 *
 * The page sends the number of an event, so the main question here is
 * whether somebody can send the number of an event that is not theirs.
 */
final class HistoryTest extends VolunteerApiTestCase
{
    private const HISTORY = 'profile/history';

    private Caller $ana;
    private int $project;
    private int $final;

    protected function setUp(): void
    {
        parent::setUp();
        // The event of the tests happened last year, so it can be chosen.
        $this->con->exec("UPDATE evento SET ano = 2098, titulo = 'Competição Nacional 2098' WHERE evento_id = '96ZX'");
        [$this->project, $this->final] = array_map(fn(string $code): int => (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = ?", [$code]), ['projeto', 'final']);
        $this->ana = $this->registered('Ana Teste');
    }

    /** @param array<string, mixed> $change */
    private function add(Caller $caller, array $change = []): Answer
    {
        return $this->post($caller, self::HISTORY, $change + ['event' => '96ZX', 'event_text' => null, 'year' => null, 'activities' => [$this->project]]);
    }

    /** @return list<array<string, mixed>> */
    private function facts(Caller $caller): array
    {
        return $this->card($caller, 'history')['data']['facts'];
    }

    /** One that we recorded ourselves. @return int its number */
    private function ours(Caller $caller): int
    {
        $person = (int) $this->s->pessoas->porConta($caller->forumUserId);
        return $this->s->historico->registrar($person, ['atividade_catalogo_id' => $this->project, 'certeza' => Historico::ALOCADO, 'evento_texto' => 'Regional', 'ano' => 2097], null);
    }

    /** She chooses from what the server offers, and the answer is the whole card, as the page shows it. */
    public function testAddingCorrectingAndRemoving(): void
    {
        $options = $this->get($this->ana, self::HISTORY . '/options')->body;
        $this->assertSame([['code' => '96ZX', 'name' => 'Competição Nacional 2098', 'year' => 2098]], $options['events']);
        $this->assertContains($this->project, array_column($options['activities'], 'id'));

        $added = $this->add($this->ana);
        $this->assertSame(200, $added->status, (string) json_encode($added->body));
        [$fact] = $added->body['card']['data']['facts'];
        $this->assertSame(['Competição Nacional 2098', '96ZX', 2098, $this->project, 'Você informou', true], [$fact['event'], $fact['event_code'], $fact['year'], $fact['activity_id'], $fact['certainty'], $fact['is_own']]);
        $this->assertEquals($added->body['card'], $this->card($this->ana, 'history'));

        $body = ['id' => $fact['id'], 'event' => null, 'event_text' => 'Regional Sul', 'year' => 2001, 'activity' => $this->final];
        [$corrected] = $this->ask('PUT', $this->ana, self::HISTORY, $body)->body['card']['data']['facts'];
        $this->assertSame(['Regional Sul', null, 2001, $this->final], [$corrected['event'], $corrected['event_code'], $corrected['year'], $corrected['activity_id']]);

        $this->assertSame([], $this->ask('DELETE', $this->ana, self::HISTORY, ['id' => $corrected['id']])->body['card']['data']['facts']);
    }

    /**
     * She did two things at one event, and says so once. Then she sends one of
     * them again, with a third: nothing is saved, not even the third, and the
     * message says which one is already there.
     */
    public function testEverythingDoneAtOneEventAtOnce(): void
    {
        $third = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'relatorio'");
        $facts = $this->add($this->ana, ['activities' => [$this->project, $this->final]])->body['card']['data']['facts'];
        $this->assertEqualsCanonicalizing([$this->project, $this->final], array_column($facts, 'activity_id'));
        $this->assertSame(['96ZX'], array_values(array_unique(array_column($facts, 'event_code'))));

        $again = $this->add($this->ana, ['activities' => [$this->final, $third]]);
        $this->assertRefused(422, 'invalid_fields', $again);
        $this->assertSame(['activities'], array_keys($again->body['fields']));
        $this->assertStringContainsString('Já está no seu histórico', $again->body['fields']['activities']);
        $this->assertCount(2, $this->facts($this->ana));
    }

    /** What is wrong is said beside its field, with the page's names. */
    public function testTheErrorsHaveThePagesNames(): void
    {
        foreach ([
            'year' => ['event' => null, 'event_text' => 'Regional', 'year' => 2100],
            'event_text' => ['event' => null, 'year' => 2097],
            'event' => ['event' => 'nao-existe'],
            'activities' => ['activities' => []],
        ] as $field => $change) {
            $answer = $this->add($this->ana, $change);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame([$field], array_keys($answer->body['fields']));
        }
        $this->assertSame([], $this->facts($this->ana));
    }

    /**
     * "Outra atividade" asks "Qual?". The options say which activities ask, and
     * what is wrong with the text has the number of the activity, because two
     * of them may ask at once.
     */
    public function testOutraAtividadeAsksWhich(): void
    {
        [$other] = array_values(array_filter($this->get($this->ana, self::HISTORY . '/options')->body['activities'], static fn(array $a): bool => $a['asks_which']));
        $refused = $this->add($this->ana, ['activities' => [$other['id']]]);
        $this->assertRefused(422, 'invalid_fields', $refused);
        $this->assertSame(["detail_{$other['id']}" => 'Escreva qual foi a atividade.'], $refused->body['fields']);

        [$fact] = $this->add($this->ana, ['activities' => [$other['id']], 'details' => [(string) $other['id'] => 'Montagem']])->body['card']['data']['facts'];
        $this->assertSame(['Outra atividade', 'Montagem'], [$fact['activity'], $fact['detail']]);
        [$fact] = $this->ask('PUT', $this->ana, self::HISTORY, ['id' => $fact['id'], 'event' => '96ZX', 'event_text' => null, 'year' => null, 'activity' => $this->final])->body['card']['data']['facts'];
        $this->assertNull($fact['detail']);
    }

    /** Somebody else's, one of ours and one that does not exist: the same answer for the three, and nothing changes. */
    public function testOnlyWhatTheyWroteThemselves(): void
    {
        $bia = $this->registered('Bia Teste');
        $this->add($bia);
        $hers = $this->facts($bia);
        $ours = $this->ours($this->ana);
        $answers = [];
        foreach ([$hers[0]['id'], $ours, 999999999] as $id) {
            $answers[] = $this->ask('PUT', $this->ana, self::HISTORY, ['id' => $id, 'event' => '96ZX', 'event_text' => null, 'year' => null, 'activity' => $this->final]);
            $answers[] = $this->ask('DELETE', $this->ana, self::HISTORY, ['id' => $id]);
        }
        $answers[] = $this->post($this->ana, self::HISTORY . '/mistake', ['id' => $hers[0]['id'], 'text' => 'Não fui.']);
        foreach ($answers as $answer) {
            $this->assertRefused(404, 'not_found', $answer);
            $this->assertEquals($answers[0]->body, $answer->body);
        }
        $this->assertEquals($hers, $this->facts($bia));
        $this->assertSame([$ours], array_column($this->facts($this->ana), 'id'));
    }

    /** Something we recorded is wrong. She cannot change it, and can tell HR: it stays as it is, with a mark. */
    public function testPointingOutAMistake(): void
    {
        $id = $this->ours($this->ana);
        $this->assertFalse($this->facts($this->ana)[0]['is_own']);
        foreach (['', null, str_repeat('a', 501)] as $text) {
            $answer = $this->post($this->ana, self::HISTORY . '/mistake', ['id' => $id, 'text' => $text]);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame(['text'], array_keys($answer->body['fields']));
        }
        [$fact] = $this->post($this->ana, self::HISTORY . '/mistake', ['id' => $id, 'text' => 'Fui em outra atividade.'])->body['card']['data']['facts'];
        $this->assertSame([true, false, 'Regional'], [$fact['is_disputed'], $fact['is_settled'], $fact['event']]);
    }

    /** "Nunca participei". Adding an event takes the mark away; with an event there, the mark is refused. */
    public function testNever(): void
    {
        $never = fn(mixed $yes): Answer => $this->ask('PUT', $this->ana, self::HISTORY . '/never', ['never' => $yes]);
        $this->assertTrue($never(true)->body['card']['data']['never_took_part']);
        $this->assertFalse($never(false)->body['card']['data']['never_took_part']);
        $this->assertRefused(422, 'invalid_fields', $never('sim'));
        $never(true);
        $this->assertFalse($this->add($this->ana)->body['card']['data']['never_took_part']);
        $this->assertRefused(409, 'not_possible_now', $never(true));
    }

    /** Somebody who is not a volunteer has no such card: refused before anything is written. */
    public function testNotForWhoIsNotAVolunteer(): void
    {
        $caio = $this->newcomer('Caio Teste');
        $this->assertRefused(404, 'not_found', $this->add($caio));
        $this->assertRefused(404, 'not_found', $this->ask('PUT', $caio, self::HISTORY . '/never', ['never' => true]));
        $person = (int) $this->s->pessoas->porConta($caio->forumUserId);
        $this->assertSame([0, 0], [$this->quantas('voluntario_historico', "pessoa_id = $person"), $this->quantas('voluntario_cadastro', "pessoa_id = $person")]);
        $this->assertRefused(401, 'not_logged_in', $this->get(null, self::HISTORY . '/options'));
    }
}
