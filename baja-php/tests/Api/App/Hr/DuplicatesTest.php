<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Voluntario\EstadoCadastro;
use PHPUnit\Framework\Attributes\Group;

/**
 * Two records that may be the same person. What joining does is tested in
 * the tests of Duplicatas; here, what the page gets, and that a decision is
 * taken once.
 *
 * "Ana Teste" registers twice, with two forum accounts. The system notices
 * the same name and address and only asks: people do share both.
 */
#[Group('voluntarios')]
final class DuplicatesTest extends HrApiTestCase
{
    /** @return array{0: int, 1: int} the two registrations */
    private function anaTwice(array $first = [], array $second = []): array
    {
        $ids = [];
        foreach ([$first, $second] as $change) {
            $ana = $this->newcomer('Ana Teste');
            $this->assertSame(200, $this->askToVolunteer($ana, $change)->status);
            $ids[] = $this->registrationOf($ana);
        }
        return $ids;
    }

    private function pairs(Caller $hr): array
    {
        return $this->get($hr, 'manage/volunteers/duplicates?prog=ZZEXEMPLO')->body['pairs'];
    }

    private function pair(Caller $hr, int $id): Answer
    {
        return $this->get($hr, "manage/volunteers/duplicate?prog=ZZEXEMPLO&pair=$id");
    }

    private function decide(Caller $hr, int $pair, string $decision, ?string $stays = null): Answer
    {
        return $this->manage($hr, 'duplicate/decide', ['pair' => $pair, 'decision' => $decision, 'stays' => $stays]);
    }

    /** HR finds the pair, sees both side by side, with the CPF masked, and can open each. */
    public function testTheTwoSideBySide(): void
    {
        [$first, $second] = $this->anaTwice(['cpf' => self::cpf('123123123')]);
        $this->s->pessoas->definir($this->personOf($first), ['outras_areas' => 'Solda']);
        $hr = $this->hr();
        [$pair] = $this->pairs($hr);
        $this->assertSame([['Ana Teste', 'Ana Teste'], ['nome', 'email']], [$pair['names'], $pair['signs']]);
        $answer = $this->pair($hr, $pair['id']);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        [$a, $b] = $answer->body['records'];
        $this->assertSame([$first, $second], [$a['registration_id'], $b['registration_id']]);
        $this->assertSame([true, false, true], [$a['has_cpf'], $b['has_cpf'], $answer->body['may_decide']]);
        $this->assertSame(['ana'], $a['says']['forum_username']);
        $this->assertSame([['Solda'], []], [$a['says']['other_areas'], $b['says']['other_areas']]);
        $this->assertStringNotContainsString(self::cpf('123123123'), (string) json_encode($answer->body));
    }

    /** They are one person: the list has one Ana from now on, and nobody is asked again. */
    public function testTheSamePerson(): void
    {
        $this->anaTwice();
        $hr = $this->hr();
        [$pair] = $this->pairs($hr);
        [$a] = $this->pair($hr, $pair['id'])->body['records'];
        $this->assertSame(200, $this->decide($hr, $pair['id'], 'same', $a['code'])->status);
        $this->assertSame([], $this->pairs($hr));
        $this->assertCount(1, $this->listed($hr));
    }

    /** Two people with one name: both stay, and nobody is asked again. */
    public function testDifferentPeople(): void
    {
        $this->anaTwice();
        $hr = $this->hr();
        [$pair] = $this->pairs($hr);
        $this->assertSame(200, $this->decide($hr, $pair['id'], 'different')->status);
        $this->assertSame([], $this->pairs($hr));
        $this->assertCount(2, $this->listed($hr));
        // They said that they have no CPF. That they look alike is settled.
        $this->assertSame([['no_cpf'], ['no_cpf']], array_column($this->listed($hr), 'to_check'));
    }

    /**
     * Rita and Rui have the same pair open. Rita says "two people". Rui, who
     * did not see that, presses "the same person". The rules by themselves
     * would join them; the page is told that it was already decided.
     */
    public function testTheSecondOneIsToldThatItWasDecided(): void
    {
        $this->anaTwice();
        [$rita, $rui] = [$this->hr('rita'), $this->hr('rui')];
        [$pair] = $this->pairs($rui);
        [$a] = $this->pair($rui, $pair['id'])->body['records'];
        $this->decide($rita, $pair['id'], 'different');
        $late = $this->decide($rui, $pair['id'], 'same', $a['code']);
        $this->assertRefused(409, 'out_of_date', $late);
        $this->assertRefused(409, 'out_of_date', $this->pair($rui, $pair['id']));
        $this->assertCount(2, $this->listed($rui));
    }

    /**
     * Both have a CPF, and two CPFs are two people. If it is one person, a
     * number is wrong, and HR has to say which: that one is erased.
     */
    public function testTwoCpfs(): void
    {
        [$first, $second] = $this->anaTwice(['cpf' => self::cpf('123123123')], ['cpf' => self::cpf('456456456')]);
        $hr = $this->hr();
        [$pair] = $this->pairs($hr);
        $body = $this->pair($hr, $pair['id'])->body;
        $this->assertTrue($body['cpfs_differ']);
        [, $b] = $body['records'];
        $refused = $this->decide($hr, $pair['id'], 'same', $b['code']);
        $this->assertRefused(422, 'invalid_fields', $refused);
        $this->assertCount(2, $this->listed($hr), 'nothing was joined');
        $this->assertSame(200, $this->decide($hr, $pair['id'], 'same_wrong_cpf', $b['code'])->status);
        $this->assertTrue($this->s->cpf->tem($this->personOf($second)));
        $this->assertSame(1, $this->quantas('pessoa_documento'));
    }

    /** She typed the same number on both: nothing is wrong with it, and they are joined like any other two. */
    public function testTheSameCpfOnBoth(): void
    {
        $this->anaTwice(['cpf' => self::cpf('123123123')], ['cpf' => self::cpf('123123123')]);
        $hr = $this->hr();
        [$pair] = $this->pairs($hr);
        $body = $this->pair($hr, $pair['id'])->body;
        $this->assertSame([true, true, false, true], [$body['records'][0]['has_cpf'], $body['records'][1]['has_cpf'], $body['cpfs_differ'], $body['cpf_not_checked']]);
        $this->assertSame(200, $this->decide($hr, $pair['id'], 'same', $body['records'][0]['code'])->status);
    }

    /**
     * Ana is also in an old spreadsheet, with an address she no longer uses.
     * Her account never had that record, so "the same person" sends a link
     * there and waits. The page says so before HR presses, and after.
     */
    public function testThePersonConfirmsIt(): void
    {
        $ana = $this->newcomer('Ana Teste');
        $this->assertSame(200, $this->askToVolunteer($ana)->status);
        $old = $this->s->pessoas->criar(['nome' => 'Ana Teste'], 'importacao');
        $this->s->pessoas->adicionarEmail($old, 'antigo@exemplo.invalid');
        $this->s->registroCadastro->criar('ZZEXEMPLO', $old, EstadoCadastro::APROVADO, 'importacao');
        $this->s->pessoas->apontarDuplicata($this->personOf($this->registrationOf($ana)), $old, ['nome']);
        $hr = $this->hr();
        [['id' => $id, 'waiting_since' => $since]] = $this->pairs($hr);
        $this->assertNull($since);
        $body = $this->pair($hr, $id)->body;
        $this->assertSame([null, false], [$body['waiting'], $body['cpf_not_checked']]);
        // Whichever stays, the link goes to the old address.
        $this->assertSame([['email' => 'antigo@exemplo.invalid'], ['email' => 'antigo@exemplo.invalid']], array_column($body['records'], 'asks_person'));

        $stays = $body['records'][0]['code'];
        $this->assertSame(['decision' => 'same', 'waits_for_person' => true, 'kept_answers_deleted' => false], $this->decide($hr, $id, 'same', $stays)->body);
        $this->assertNotNull($this->pairs($hr)[0]['waiting_since']);
        $waiting = $this->pair($hr, $id)->body['waiting'];
        $this->assertSame([$stays, 'antigo@exemplo.invalid', 'queued', false], [$waiting['stays'], $waiting['email'], $waiting['state'], $waiting['both_have_accounts']]);
        $this->assertCount(2, $this->listed($hr), 'still two');
        $this->assertRefused(409, 'not_possible_now', $this->decide($hr, $id, 'same', $stays));

        $ask = fn(string $what, array $more = []): Answer => $this->manage($hr, "duplicate/$what", ['pair' => $id] + $more);
        $this->assertSame(['waits_for_person' => true, 'kept_answers_deleted' => false], $ask('send-again')->body);
        $this->assertRefused(422, 'invalid_fields', $ask('correct-email', ['email' => 'isto não é', 'reason' => 'Ligou']));
        $this->assertRefused(422, 'invalid_fields', $ask('correct-email', ['email' => 'de-hoje@exemplo.invalid', 'reason' => '']));
        $this->assertSame(200, $ask('correct-email', ['email' => 'de-hoje@exemplo.invalid', 'reason' => 'Ligou para o RH'])->status);
        $this->assertSame('de-hoje@exemplo.invalid', $this->pair($hr, $id)->body['waiting']['email']);

        $this->assertSame(['given_up' => true], $ask('give-up')->body);
        $this->assertNull($this->pair($hr, $id)->body['waiting']);
        foreach (['send-again', 'give-up'] as $what) {
            $this->assertRefused(409, 'not_possible_now', $ask($what));
        }
    }

    /** Bia types the CPF that Ana has. It is a sign, and the page says that nobody checked it. */
    public function testACpfThatWasOnlyTyped(): void
    {
        $this->anaTwice(['cpf' => self::cpf('123123123')], ['cpf' => self::cpf('123123123')]);
        $hr = $this->hr();
        [$pair] = $this->pairs($hr);
        $this->assertContains('cpf', $pair['signs']);
        $this->assertTrue($this->pair($hr, $pair['id'])->body['cpf_not_checked']);
    }

    /** voluntario.manage sees the pair and has no buttons: may_decide says so, and the API refuses. */
    public function testAManagerSeesButDoesNotDecide(): void
    {
        $this->anaTwice();
        $manager = $this->with('volunteer_manager');
        [$pair] = $this->pairs($manager);
        $this->assertFalse($this->pair($manager, $pair['id'])->body['may_decide']);
        $this->assertRefused(403, 'forbidden', $this->decide($manager, $pair['id'], 'different'));
        $this->assertCount(1, $this->pairs($manager));
    }

    /** Somebody who manages only AERO is told that there is a pair, and not who. */
    public function testAPairOfAnotherProgramIsOnlyCounted(): void
    {
        $this->anaTwice();
        $answer = $this->get($this->with('volunteer_hr', 'AERO', 'fora'), 'manage/volunteers/duplicates?prog=AERO')->body;
        $this->assertSame([[], 1], [$answer['pairs'], $answer['hidden']]);
    }
}
