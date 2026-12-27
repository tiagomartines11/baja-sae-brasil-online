<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use PHPUnit\Framework\Attributes\Group;

/**
 * HR decides about registrations. The rules are tested in
 * AnaliseCadastrosTest; here, what the page gets and sends, and above all
 * what happens when two people of HR work at the same time.
 */
#[Group('voluntarios')]
final class DecidingTest extends HrApiTestCase
{
    /** @param array<string, mixed> $more */
    private function approve(\Baja\Api\App\Caller $hr, int $id, array $seen, array $more = []): \Baja\Api\App\Answer
    {
        return $this->manage($hr, 'registration/approve', $more + ['id' => $id, 'seen' => $seen, 'rank_id' => $this->rank('assessor'), 'without_cpf' => false]);
    }

    /** Ana graduated, so the page suggests Assessor Técnico. HR agrees, and Ana reads "Aprovado" on her own page. */
    public function testApprovingWithTheSuggestedRank(): void
    {
        $ana = $this->newcomer('Ana Teste');
        $this->askToVolunteer($ana, ['cpf' => self::cpf('123123123')]);
        $id = $this->registrationOf($ana);
        $hr = $this->hr();
        [$line] = $this->listed($hr, ['state' => 'em_analise']);
        $this->assertSame(['Ana Teste', 'informado', true, null, 'assessor', []], [$line['name'], $line['cpf'], $line['graduated'], $line['rank'], $line['suggested_rank']['code'], $line['to_check']]);

        $answer = $this->approve($hr, $id, $this->seen($hr, $id), ['rank_id' => $line['suggested_rank']['id'], 'note' => 'Só para o RH']);
        $this->assertSame([200, 'aprovado'], [$answer->status, $answer->body['state']]);
        $record = $this->record($hr, $id)->body;
        $this->assertSame('assessor', $record['rank']['code']);
        $this->assertSame(['em_analise', 'aprovado', 'Só para o RH', $hr->username], [$record['changes'][1]['from'], $record['changes'][1]['to'], $record['changes'][1]['note'], $record['changes'][1]['by']]);

        $hers = $this->get($ana)->body;
        $this->assertSame('aprovado', $hers['me']['registration']['state']);
        $this->assertStringNotContainsString('Só para o RH', (string) json_encode($hers));
    }

    /**
     * Two people of HR have Ana open. Rita refuses. Then Rui, whose screen
     * still says "Em análise", presses "Aprovar". Nothing happens, and he is
     * told where it stands now.
     */
    public function testTheSecondOneIsToldThatItWasDecided(): void
    {
        $id = $this->waiting('Ana Teste');
        [$rita, $rui] = [$this->hr('rita'), $this->hr('rui')];
        [$seenByRita, $seenByRui] = [$this->seen($rita, $id), $this->seen($rui, $id)];
        $this->assertSame(200, $this->manage($rita, 'registration/refuse', ['id' => $id, 'seen' => $seenByRita, 'message' => 'Não foi possível.', 'note' => 'Motivo'])->status);

        $late = $this->approve($rui, $id, $seenByRui);
        $this->assertRefused(409, 'out_of_date', $late);
        $this->assertStringContainsString('Não aprovado', $late->body['error']);
        $this->assertSame('recusado', $this->state($id));
        $this->assertCount(2, $this->record($rui, $id)->body['changes']);
    }

    /**
     * The same when the rules would allow it: Rita asked Ana for something,
     * and approving from there is possible. But Rui does not know that she
     * asked, so he is told, and decides again with that on the screen.
     */
    public function testAlsoWhenTheRulesWouldAllowIt(): void
    {
        $id = $this->waiting('Ana Teste');
        [$rita, $rui] = [$this->hr('rita'), $this->hr('rui')];
        $seen = $this->seen($rui, $id);
        $this->manage($rita, 'registration/ask', ['id' => $id, 'seen' => $seen, 'message' => 'Em que ano você se formou?']);
        $this->assertRefused(409, 'out_of_date', $this->approve($rui, $id, $seen));
        $this->assertSame('falta_informacao', $this->state($id));
        $this->assertSame(200, $this->approve($rui, $id, $this->seen($rui, $id))->status);
    }

    /**
     * And when it was Ana who changed something. HR has the first version
     * open; she answers what was asked and sends the form again. The state
     * is "Em análise" both times: what tells them apart is when it was sent.
     */
    public function testAlsoWhenThePersonSentItAgain(): void
    {
        $ana = $this->newcomer('Ana Teste');
        $this->askToVolunteer($ana);
        $id = $this->registrationOf($ana);
        $hr = $this->hr();
        $first = $this->seen($hr, $id);
        $this->manage($hr, 'registration/ask', ['id' => $id, 'seen' => $first, 'message' => 'Em que ano você se formou?']);
        $this->clock->moveTo('2099-01-11 09:00:00');
        $this->askToVolunteer($ana, ['year' => 2091]);
        $this->assertSame('em_analise', $this->state($id));

        $this->assertRefused(409, 'out_of_date', $this->manage($hr, 'registration/refuse', ['id' => $id, 'seen' => $first, 'message' => 'Não.', 'note' => 'Motivo']));
        $this->assertSame('em_analise', $this->state($id));
    }

    /** What is missing is said next to its field, and nothing is saved. */
    public function testWhatIsMissingIsSaid(): void
    {
        $id = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $seen = $this->seen($hr, $id);
        foreach ([['ask', [], 'message'], ['refuse', ['message' => 'Texto'], 'note'], ['refuse', ['note' => 'Texto'], 'message'], ['reopen', ['note' => ' '], 'note'], ['ask', ['message' => str_repeat('a', 1001)], 'message']] as [$path, $texts, $field]) {
            $answer = $this->manage($hr, "registration/$path", ['id' => $id, 'seen' => $seen] + $texts);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame([$field], array_keys($answer->body['fields']));
        }
        $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'registration/ask', ['id' => $id, 'message' => 'Texto']));
        $this->assertSame('em_analise', $this->state($id));
    }

    /** She says she has no CPF. HR has to say that it knows, or the approval is refused with the reason. */
    public function testApprovingWithoutACpf(): void
    {
        $id = $this->registrationOf($this->registered('Ana Teste'));
        $hr = $this->hr();
        $this->assertSame(['no_cpf'], $this->record($hr, $id)->body['to_check']);
        $refused = $this->approve($hr, $id, $this->seen($hr, $id));
        $this->assertRefused(422, 'not_possible_now', $refused);
        $this->assertStringContainsString('CPF', $refused->body['error']);
        $this->assertSame(200, $this->approve($hr, $id, $this->seen($hr, $id), ['without_cpf' => true])->status);
    }

    /** A refusal was a mistake: open it again, with a reason, and decide again. */
    public function testReopening(): void
    {
        $id = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $this->manage($hr, 'registration/refuse', ['id' => $id, 'seen' => $this->seen($hr, $id), 'message' => 'Não.', 'note' => 'Motivo']);
        $answer = $this->manage($hr, 'registration/reopen', ['id' => $id, 'seen' => $this->seen($hr, $id), 'note' => 'Engano']);
        $this->assertSame([200, 'em_analise'], [$answer->status, $answer->body['state']]);
    }

    /**
     * Five people wait. Ana and Bia have nothing to look at. Caio has no CPF,
     * Davi has the name of somebody already here, and nobody read what Eva
     * wrote about teams. HR marks all five, as an old screen could: only Ana and Bia are approved, each with the rank
     * suggested for them, and the answer says why the others were not.
     */
    public function testApprovingSeveralAtOnce(): void
    {
        $ana = $this->waiting('Ana Teste', '111222333');
        $bia = $this->waiting('Bia Teste', '222333444', ['finished' => false, 'year' => 2100]);
        $caio = $this->registrationOf($this->registered('Caio Teste'));
        $this->pessoa('Davi Teste');
        $davi = $this->waiting('Davi Teste', '333444555');
        $eva = $this->waiting('Eva Teste', '444555666', ['teams' => 'Oriento uma equipe.']);
        $hr = $this->hr();
        $lines = $this->listed($hr);
        $this->assertSame([$ana => [], $bia => [], $caio => ['no_cpf'], $davi => ['duplicates'], $eva => ['relation']], array_column($lines, 'to_check', 'id'));

        $answer = $this->manage($hr, 'registrations/approve', ['items' => array_map(static fn(array $l): array => ['id' => $l['id'], 'sent_at' => $l['sent_at']], $lines)]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertSame([$ana => true, $bia => true, $caio => false, $davi => false, $eva => false], array_column($answer->body['results'], 'approved', 'id'));
        $this->assertStringContainsString('conferir', $answer->body['results'][2]['problem']);
        $this->assertSame([$ana => 'assessor', $bia => 'comissario'], array_column(array_map(static fn(array $l): array => ['id' => $l['id'], 'rank' => $l['rank']['code']], $this->listed($hr, ['state' => 'aprovado'])), 'rank', 'id'));

        // The same screen again, a second later: already decided.
        $again = $this->manage($hr, 'registrations/approve', ['items' => [['id' => $ana, 'sent_at' => $lines[0]['sent_at']]]]);
        $this->assertStringContainsString('mudou', $again->body['results'][0]['problem']);
    }

    /** One number of another program among them, and nobody is approved: the page never sends such a thing. */
    public function testAStrangerAmongThemRefusesAll(): void
    {
        $ana = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $this->assertRefused(403, 'forbidden', $this->manage($hr, 'registrations/approve', ['items' => [['id' => $ana, 'sent_at' => $this->seen($hr, $ana)['sent_at']], ['id' => 999999999, 'sent_at' => null]]]));
        $this->assertSame('em_analise', $this->state($ana));
        $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'registrations/approve', ['items' => []]));
    }

    /** The filters. A name is searched in the body of the request, so that it is in no address and in no log. */
    public function testSearching(): void
    {
        $this->waiting('Ana Teste', '111222333');
        $this->registered('Bia Teste');
        $hr = $this->hr();
        foreach ([[['text' => 'bía'], ['Bia Teste']], [['cpf' => 'nao_tem'], ['Bia Teste']], [['rank' => 'sem', 'text' => ''], ['Ana Teste', 'Bia Teste']], [['identity' => 'conferida'], []], [['state' => 'aprovado'], []]] as [$filters, $expected]) {
            $this->assertSame($expected, array_column($this->listed($hr, $filters), 'name'), (string) json_encode($filters));
        }
        $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'registrations', ['filters' => ['idade' => '30'], 'page' => 1]));
        $this->assertRefused(400, 'unknown_parameter', $this->ask('POST', $hr, 'manage/volunteers/registrations?prog=ZZEXEMPLO&text=Bia', ['filters' => new \stdClass(), 'page' => 1]));
    }

    /** A press on the header of a column. Everybody is on one page here; on several, sorting in the browser would mix only what it has. */
    public function testSortingByAColumn(): void
    {
        $ids = [];
        foreach (['Caio Teste' => '111222333', 'Ana Teste' => '222333444', 'Bia Teste' => '333444555'] as $name => $digits) {
            // Each an hour after the one before. Only Ana has nothing for HR to look at.
            $this->clock->moveTo(sprintf('2099-01-10 1%d:00:00', count($ids)));
            $ids[] = $this->waiting($name, $digits, $name === 'Ana Teste' ? [] : ['teams' => 'Oriento uma equipe.']);
        }
        [$caio, $ana, $bia] = $ids;
        $hr = $this->hr();
        $names = fn(array $sort): array => array_column($this->manage($hr, 'registrations', ['filters' => new \stdClass(), 'page' => 1] + $sort)->body['items'], 'id');
        // Without it, who has waited longest comes first.
        $this->assertSame([$caio, $ana, $bia], $names([]));
        $this->assertSame([$ana, $bia, $caio], $names(['sort' => 'name']));
        $this->assertSame([$caio, $bia, $ana], $names(['sort' => '-name']));
        $this->assertSame($ana, $names(['sort' => 'check'])[0]);
        foreach (['idade', '--name', '-', 'nome', 7, ['name']] as $unknown) {
            $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'registrations', ['filters' => new \stdClass(), 'page' => 1, 'sort' => $unknown]));
        }
    }
}
