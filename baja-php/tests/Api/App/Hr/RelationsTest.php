<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * What HR decides about a relation with a team.
 *
 * Everybody answers one question in their own words. Ana's brother is in
 * "Equipe Inventada"; Bia is its adviser; Caio wrote "Não". All three wait
 * until HR reads them, Caio too: nothing here reads the text by itself.
 */
#[Group('voluntarios')]
final class RelationsTest extends HrApiTestCase
{
    private const BROTHER = 'Meu irmão é da Equipe Inventada.';

    /** @param array<string, mixed> $body */
    private function evaluate(Caller $hr, int $id, array $body): Answer
    {
        $relation = $this->record($hr, $id)->body['relation'];
        return $this->manage($hr, 'registration/evaluate-relation', $body + ['id' => $id, 'relation' => $relation['id'], 'seen' => $relation['result']]);
    }

    /** @return list<string> the names with this filter */
    private function names(Caller $hr, string $filter): array
    {
        return array_column($this->listed($hr, ['relation' => $filter]), 'name');
    }

    /** @return array<int, int> registration => the number of its answer, as the list has it */
    private function relations(Caller $hr): array
    {
        return array_map(static fn(array $r): int => $r['id'], array_column($this->listed($hr), 'relation', 'id'));
    }

    /**
     * HR opens "waiting for evaluation", reads each text on the list, and
     * marks two. Meanwhile Bia changed her answer, and a colleague restricted
     * Davi: those two are skipped, and HR is told who and why.
     */
    public function testClearingSeveralAndWhoWasSkipped(): void
    {
        $ana = $this->waiting('Ana Teste', '111222333', ['teams' => self::BROTHER]);
        $biaCaller = $this->registered('Bia Teste', ['teams' => 'Fui de uma equipe.']);
        $bia = $this->registrationOf($biaCaller);
        $caio = $this->waiting('Caio Teste', '333444555', ['teams' => 'Conheço uma equipe.']);
        $davi = $this->waiting('Davi Teste', '444555666', ['teams' => 'Oriento uma equipe.']);
        $hr = $this->hr();
        $this->assertSame(['Ana Teste', 'Bia Teste', 'Caio Teste', 'Davi Teste'], $this->names($hr, 'aguarda'));
        $this->assertSame([self::BROTHER, null], [$this->listed($hr)[0]['relation']['text'], $this->listed($hr)[0]['relation']['result']]);
        $read = $this->relations($hr);

        $this->assertSame(200, $this->askToVolunteer($biaCaller, ['teams' => 'Entrei numa equipe ontem.'])->status);
        $this->assertSame(200, $this->evaluate($this->hr('colega'), $davi, ['result' => 'restrito', 'reason' => 'Orienta', 'teams' => ['Equipe Inventada']])->status);

        $answer = $this->manage($hr, 'relations/clear', ['items' => array_map(static fn(int $id): array => ['id' => $id, 'relation' => $read[$id]], [$ana, $bia, $davi])]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertSame([
            ['id' => $ana, 'marked' => true, 'problem' => null],
            ['id' => $bia, 'marked' => false, 'problem' => 'mudou a resposta'],
            ['id' => $davi, 'marked' => false, 'problem' => 'já foi avaliada: Com restrição'],
        ], $answer->body['results']);
        $this->assertSame(['Bia Teste', 'Caio Teste'], $this->names($hr, 'aguarda'));
        $this->assertSame([['Ana Teste'], ['Davi Teste'], [], []], array_map(fn(string $f): array => $this->names($hr, $f), ['sem_impedimento', 'restrito', 'nao_elegivel', 'nenhuma']));
        // Nobody was approved by this.
        $this->assertSame('em_analise', $this->state($ana));
    }

    /** One of another program among them, or somebody else's answer: nothing is marked for them. */
    public function testOnlyTheAnswerOfThatPerson(): void
    {
        [$ana, $caio] = [$this->waiting('Ana Teste', '111222333', ['teams' => self::BROTHER]), $this->waiting('Caio Teste', '333444555', ['teams' => 'Conheço uma equipe.'])];
        $hr = $this->hr();
        $read = $this->relations($hr);
        $this->assertRefused(403, 'forbidden', $this->manage($hr, 'relations/clear', ['items' => [['id' => $ana, 'relation' => $read[$ana]], ['id' => 999999999, 'relation' => 1]]]));
        // Caio's line with Ana's answer.
        $this->assertFalse($this->manage($hr, 'relations/clear', ['items' => [['id' => $caio, 'relation' => $read[$ana]]]])->body['results'][0]['marked']);
        $this->assertRefused(409, 'out_of_date', $this->manage($hr, 'registration/evaluate-relation', ['id' => $caio, 'relation' => $read[$ana], 'seen' => null, 'result' => 'nao_elegivel', 'reason' => 'Motivo']));
        foreach ([[], 'tudo', array_fill(0, 51, ['id' => $ana, 'relation' => $read[$ana]])] as $items) {
            $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'relations/clear', ['items' => $items]));
        }
        $this->assertSame(0, $this->quantas('pessoa_relacao_avaliacao'));
        // The same line beside Ana's own: hers is marked, and Caio's is not said to be.
        $both = $this->manage($hr, 'relations/clear', ['items' => [['id' => $ana, 'relation' => $read[$ana]], ['id' => $caio, 'relation' => $read[$ana]]]]);
        $this->assertSame([true, false], array_column($both->body['results'], 'marked'));
        $this->assertSame(['Caio Teste'], $this->names($hr, 'aguarda'));
    }

    /**
     * Ana may work, but not with her brother's team, nor in the project
     * presentations. Her record has her words, the result, the reason, who
     * and when. She sees her words on her page, and nothing of the rest.
     */
    public function testARestriction(): void
    {
        $project = $this->s->cadastros->salvar('atividade_catalogo', self::PROGRAM, 'zz-projeto', ['nome' => 'Projeto de teste'], null);
        $caller = $this->newcomer('Ana Teste');
        $this->askToVolunteer($caller, ['teams' => self::BROTHER]);
        $ana = $this->registrationOf($caller);
        $before = [$this->get($caller)->body, $this->get($caller, 'registration')->body, $this->get($caller, 'profile')->body];
        $hr = $this->hr();
        $activities = $this->get($hr, 'manage/volunteers/relations/activities?prog=' . self::PROGRAM)->body['activities'];
        $this->assertContains(['id' => $project, 'name' => 'Projeto de teste', 'level' => 0], $activities);

        $this->assertSame(200, $this->evaluate($hr, $ana, ['result' => 'restrito', 'reason' => 'Irmão na equipe', 'teams' => ['Equipe Inventada'], 'activities' => [$project]])->status);
        $record = $this->record($hr, $ana)->body;
        $this->assertSame([self::BROTHER, 'restrito'], [$record['relation']['text'], $record['relation']['result']]);
        $this->assertSame([
            'answered_at' => '2099-01-10T10:00:00-03:00',
            'evaluation' => ['result' => 'restrito', 'reason' => 'Irmão na equipe', 'teams' => ['Equipe Inventada'], 'activities' => ['Projeto de teste'], 'by' => $hr->username, 'at' => '2099-01-10T10:00:00-03:00'],
            'replaced' => null, 'previous' => null,
        ], $record['relation_record']);
        $this->assertNotContains('relation', $record['to_check']);
        $this->assertEquals($before, [$this->get($caller)->body, $this->get($caller, 'registration')->body, $this->get($caller, 'profile')->body], 'she learns nothing');
        $this->assertSame(self::BROTHER, array_column($before[2]['cards'], null, 'code')['teams']['data']['text']);
    }

    /** What is missing is said next to its field, and nothing is saved. */
    public function testWhatIsMissingIsSaid(): void
    {
        $ana = $this->waiting('Ana Teste', change: ['teams' => self::BROTHER]);
        $hr = $this->hr();
        foreach ([
            [['result' => 'talvez'], 'result'],
            [['result' => 'nao_elegivel', 'reason' => ' '], 'reason'],
            [['result' => 'nao_elegivel', 'reason' => str_repeat('a', 1001)], 'reason'],
            [['result' => 'restrito', 'teams' => ['Equipe Inventada']], 'reason'],
            [['result' => 'restrito', 'reason' => 'Irmão'], 'teams'],
            [['result' => 'restrito', 'reason' => 'Irmão', 'activities' => ['1']], 'activities'],
        ] as [$body, $field]) {
            $answer = $this->evaluate($hr, $ana, $body);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame([$field], array_keys($answer->body['fields']));
        }
        $this->assertSame(422, $this->evaluate($hr, $ana, ['result' => 'restrito', 'reason' => 'Irmão', 'activities' => [999999999]])->status);
        $this->assertSame(0, $this->quantas('pessoa_relacao_avaliacao'));
    }

    /**
     * Two people of HR have Ana open. The first says "not eligible". The
     * second, whose screen still says that she waits, is told, and does not
     * lift it without knowing. After looking, lifting it needs a reason.
     */
    public function testTheSecondOneIsToldThatItWasEvaluated(): void
    {
        $ana = $this->waiting('Ana Teste', change: ['teams' => self::BROTHER]);
        [$first, $second] = [$this->hr('primeira'), $this->hr('segunda')];
        $this->assertSame(200, $this->evaluate($first, $ana, ['result' => 'nao_elegivel', 'reason' => 'É da equipe'])->status);
        $late = $this->evaluate($second, $ana, ['seen' => null, 'result' => 'sem_impedimento']);
        $this->assertRefused(409, 'out_of_date', $late);
        $this->assertStringContainsString('Não elegível', $late->body['error']);
        $this->assertSame(['reason'], array_keys($this->evaluate($second, $ana, ['result' => 'sem_impedimento'])->body['fields']));
        $this->assertSame(200, $this->evaluate($second, $ana, ['result' => 'sem_impedimento', 'reason' => 'Saiu da equipe'])->status);
        $evaluation = $this->record($first, $ana)->body['relation_record']['evaluation'];
        $this->assertSame(['sem_impedimento', 'Saiu da equipe', $second->username], [$evaluation['result'], $evaluation['reason'], $evaluation['by']]);
    }

    /** Ana answers something else: it waits again, and HR still sees what was decided about the one before. */
    public function testANewAnswerWaitsAgain(): void
    {
        $caller = $this->registered('Ana Teste', ['teams' => 'Fui de uma equipe.']);
        $ana = $this->registrationOf($caller);
        $hr = $this->hr();
        $this->evaluate($hr, $ana, ['result' => 'sem_impedimento']);
        $this->assertNotContains('relation', $this->record($hr, $ana)->body['to_check']);
        $this->askToVolunteer($caller, ['teams' => self::BROTHER]);
        $record = $this->record($hr, $ana)->body;
        $this->assertContains('relation', $record['to_check']);
        $this->assertSame([self::BROTHER, null], [$record['relation']['text'], $record['relation']['result']]);
        $this->assertSame(['Fui de uma equipe.', 'sem_impedimento'], [$record['relation_record']['previous']['text'], $record['relation_record']['previous']['evaluation']['result']]);
        $this->assertSame(['Ana Teste'], $this->names($hr, 'aguarda'));
    }

    /** Most people have no tie and say so. Nobody has to read that: it waits for nothing, and has its own place in the filter. */
    public function testAPlainNoNeedsNobody(): void
    {
        $ana = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $record = $this->record($hr, $ana)->body;
        $this->assertSame([false, null, false, null], [$record['relation']['has_tie'], $record['relation']['text'], $record['relation']['is_waiting'], $record['relation']['result']]);
        $this->assertSame([], $record['to_check']);
        $this->assertSame([[], ['Ana Teste']], [$this->names($hr, 'aguarda'), $this->names($hr, 'sem_vinculo')]);
    }

    /**
     * Ana wrote about her brother and, before anybody read it, changed it to
     * "Não". If that waited for nobody, people could take back a tie by
     * themselves. So it waits, and HR sees what she had written.
     */
    public function testANoInThePlaceOfAYesWaits(): void
    {
        $caller = $this->registered('Ana Teste', ['teams' => self::BROTHER, 'cpf' => self::cpf('111222333')]);
        $ana = $this->registrationOf($caller);
        $hr = $this->hr();
        $this->assertNull($this->record($hr, $ana)->body['relation_record']['replaced']);
        $this->assertSame(200, $this->saveCard($caller, 'teams', ['has_tie' => false])->status);
        $record = $this->record($hr, $ana)->body;
        $this->assertSame([false, true, ['relation']], [$record['relation']['has_tie'], $record['relation']['is_waiting'], $record['to_check']]);
        $this->assertSame([self::BROTHER, null], [$record['relation_record']['replaced']['text'], $record['relation_record']['previous']]);
        // Once HR has decided, there is nothing to compare any more.
        $this->assertSame(200, $this->evaluate($hr, $ana, ['result' => 'sem_impedimento'])->status);
        $this->assertNull($this->record($hr, $ana)->body['relation_record']['replaced']);
    }

    /** She was on a team years ago, by the old spreadsheets. That alone is nothing to evaluate. */
    public function testAPastTieDoesNotCount(): void
    {
        $ana = $this->waiting('Ana Teste');
        $this->s->ficha->registrarVinculo($this->personOf($ana), $this->s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro'], null), self::PROGRAM, ['equipe' => 'Equipe Inventada'], 'importacao');
        $this->assertSame([], $this->record($this->hr(), $ana)->body['to_check']);
    }

    /** One by one, HR may approve somebody who still waits: the warning is there, and it is HR's decision. */
    public function testApprovingOneWhoStillWaits(): void
    {
        $ana = $this->waiting('Ana Teste', change: ['teams' => self::BROTHER]);
        $hr = $this->hr();
        $this->assertSame(['relation'], $this->record($hr, $ana)->body['to_check']);
        $this->assertSame(200, $this->manage($hr, 'registration/approve', ['id' => $ana, 'seen' => $this->seen($hr, $ana), 'rank_id' => $this->rank('assessor'), 'without_cpf' => false])->status);
        // Approved, and still on the list to evaluate.
        $this->assertSame(['Ana Teste'], $this->names($hr, 'aguarda'));
    }
}
