<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Voluntario\Formulario\Formularios;

/**
 * "Meu perfil" (BAJAAPP-135).
 *
 * The rules of each field belong to the services and are tested with them.
 * Here the question is what crosses to the page: each person's own data and
 * nobody else's, only the cards that are for them, and errors that say which
 * field of the page they are about.
 */
final class ProfileTest extends VolunteerApiTestCase
{
    private const CARDS = ['contact', 'identity', 'education', 'work', 'history', 'teams', 'preferences'];

    /**
     * Caio has an account, and is not a volunteer. He sees how to talk to him
     * and his name, and nothing that is only asked of volunteers: not even
     * that we would ask for a CPF.
     */
    public function testSomebodyWhoIsNotAVolunteerIsNotAskedForVolunteerData(): void
    {
        $profile = $this->get($caio = $this->newcomer('Caio Teste'), 'profile')->body;
        $this->assertSame(['name' => 'Caio Teste', 'call_me' => 'Caio', 'initials' => 'CT', 'roles' => []], $profile['top']);
        $this->assertSame(['contact', 'identity'], array_column($profile['cards'], 'code'));
        $this->assertSame(['name', 'nickname'], array_keys($profile['cards'][1]['fields']));
        $this->assertStringNotContainsStringIgnoringCase('voluntári', (string) json_encode($profile, JSON_UNESCAPED_UNICODE));

        foreach (array_diff(self::CARDS, ['contact', 'identity']) as $code) {
            $this->assertRefused(404, 'not_found', $this->get($caio, "profile/card?card=$code"));
            $this->assertRefused(404, 'not_found', $this->saveCard($caio, $code, [], 'any'));
        }
        // Sent by hand, without the page.
        $this->assertRefused(422, 'invalid_fields', $this->saveCard($caio, 'identity', ['cpf' => self::cpf('123456780')]));
    }

    /**
     * HR checked Bia's CPF with somebody else. The e-mail sends her to
     * /voluntarios. That page says that she has to write it again, and the
     * card in her profile has the same request beside the field. Once she
     * writes hers, both are quiet.
     */
    public function testWhoeverIsAskedForTheCpfAgainSeesItOnBothPages(): void
    {
        [$ana, $bia] = [$this->newcomer('Ana Teste'), $this->newcomer('Bia Teste')];
        foreach ([$ana, $bia] as $caller) {
            $this->askToVolunteer($caller, ['cpf' => self::cpf('123123123')]);
            $this->assertFalse($this->get($caller)->body['me']['cpf_asked_again']);
        }
        $this->s->cpf->conferirIdentidade($this->s->pessoas->porConta($ana->forumUserId), 'gov.br', $this->user('rh'));
        $this->assertSame([false, true], [$this->get($ana)->body['me']['cpf_asked_again'], $this->get($bia)->body['me']['cpf_asked_again']]);
        $this->assertSame(['cpf' => 'Confira o número no documento e escreva o seu CPF de novo.'], $this->card($bia, 'identity')['problems']);

        $this->assertSame(200, $this->saveCard($bia, 'identity', ['cpf' => self::cpf('456456456')])->status);
        $this->assertFalse($this->get($bia)->body['me']['cpf_asked_again']);
        $this->assertEmpty($this->card($bia, 'identity')['problems']);
    }

    /** Bia asked to be a volunteer. She has every card, each with what she wrote. */
    public function testAVolunteerSeesEveryCard(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $this->askToVolunteer($bia, ['teams' => 'Fui da Equipe Inventada.']);
        $cards = array_column($this->get($bia, 'profile')->body['cards'], null, 'code');
        $this->assertSame(self::CARDS, array_keys($cards));
        $this->assertSame('Fui da Equipe Inventada.', $cards['teams']['data']['text']);
        $this->assertSame(['bia@exemplo.invalid', true], [$cards['contact']['data']['emails'][0]['email'], $cards['contact']['data']['emails'][0]['is_main']]);
        $this->assertSame([['level' => 'graduacao', 'course' => null, 'school' => 'Universidade Exemplo', 'finished' => true, 'year' => 2090]], $cards['education']['data']['items']);
        $this->assertTrue($cards['work']['is_empty']);
        foreach ($cards as $code => $card) {
            $this->assertEquals($card, $this->card($bia, $code), 'one card alone is the same as in the whole page');
            foreach ($card['fields'] as $field => $asked) {
                $this->assertArrayHasKey($field, $card['data'], 'the page\'s name, not the service\'s');
                $this->assertNotSame('', $asked['why']);
            }
        }
    }

    /** An area that is not in the list, in her own words. What looks like HTML comes back as she typed it: the page shows it as text. */
    public function testAreasInHerOwnWords(): void
    {
        $bia = $this->registered('Bia Teste');
        $this->assertNull($this->card($bia, 'work')['data']['other_areas']);
        $saved = $this->saveCard($bia, 'work', ['other_areas' => '<b>Solda</b>, robótica']);
        $this->assertSame(200, $saved->status, (string) json_encode($saved->body));
        $this->assertSame(['<b>Solda</b>, robótica', false], [$saved->body['card']['data']['other_areas'], $saved->body['card']['is_empty']]);
        $this->assertSame(['other_areas'], array_keys((array) $this->saveCard($bia, 'work', ['other_areas' => str_repeat('a', 201)])->body['fields']));
    }

    /**
     * She saves her phone. Every other card is exactly as it was, down to
     * its version, so another card open for editing at the same time can
     * still be saved.
     */
    public function testSavingOneCardDoesNotTouchTheOthers(): void
    {
        $bia = $this->registered('Bia Teste');
        $before = array_column($this->get($bia, 'profile')->body['cards'], null, 'code');
        $saved = $this->saveCard($bia, 'contact', ['phone' => '(21) 98888-7777']);
        $this->assertSame(200, $saved->status, (string) json_encode($saved->body));
        $after = array_column($this->get($bia, 'profile')->body['cards'], null, 'code');

        $this->assertEquals($saved->body['card'], $after['contact']);
        $this->assertNotSame($before['contact']['version'], $after['contact']['version']);
        unset($before['contact'], $after['contact']);
        $this->assertEquals($before, $after);
    }

    /** The same card, on the phone and on the computer. The second to save is told, and nothing of the first is lost. */
    public function testTwoDevicesOnTheSameCard(): void
    {
        $bia = $this->registered('Bia Teste');
        $read = $this->card($bia, 'identity')['version'];
        $this->assertSame(200, $this->saveCard($bia, 'identity', ['nickname' => 'Bibi'], $read)->status);
        $this->assertRefused(409, 'out_of_date', $this->saveCard($bia, 'identity', ['nickname' => 'Bia'], $read));
        $this->assertSame('Bibi', $this->card($bia, 'identity')['data']['nickname']);
        // Another card, read before that, is not in the way.
        $this->assertSame(200, $this->saveCard($bia, 'contact', ['phone' => '11 95555-5555'])->status);
    }

    /** Two profiles, and no address that takes a number: what each one reads and changes is their own. */
    public function testNobodyReadsOrChangesAnothers(): void
    {
        [$ana, $bia] = [$this->registered('Ana Teste'), $this->registered('Bia Teste')];
        $hers = $this->get($ana, 'profile')->body;
        $this->assertStringNotContainsString('Ana Teste', (string) json_encode($this->get($bia, 'profile')->body));

        // Bia sends the version of Ana's card, and even Ana's number.
        $person = (int) $this->s->pessoas->porConta($ana->forumUserId);
        $version = $this->card($ana, 'contact')['version'];
        $this->assertRefused(409, 'out_of_date', $this->saveCard($bia, 'contact', ['phone' => '11 90000-0009'], $version));
        $this->assertRefused(400, 'unknown_parameter', $this->ask('PUT', $bia, "profile/card?card=contact&person=$person", [
            'version' => $this->card($bia, 'contact')['version'], 'privacy_id' => $hers['privacy']['id'], 'data' => ['phone' => '11 90000-0009'],
        ]));
        $this->assertEquals($hers, $this->get($ana, 'profile')->body);
        $this->assertRefused(401, 'not_logged_in', $this->get(null, 'profile'));
    }

    /** Each error is beside its field, with the page's names, also for the second course of a list. */
    public function testTheErrorsHaveThePagesNames(): void
    {
        $bia = $this->registered('Bia Teste');
        $wrong = fn(string $card, array $data): array => $this->saveCard($bia, $card, $data)->body['fields'];
        $this->assertSame(['phone'], array_keys($wrong('contact', ['phone' => '11 9111'])));
        $this->assertSame(['cpf'], array_keys($wrong('identity', ['cpf' => '123.456.789-00'])));
        $course = ['level' => 'graduacao', 'course' => null, 'school' => 'Universidade Exemplo', 'finished' => true, 'year' => 2090];
        $this->assertSame(['items.1.year'], array_keys($wrong('education', ['items' => [$course, ['year' => 20] + $course]])));
        $this->assertSame(['items.0.school'], array_keys($wrong('education', ['items' => [['school' => null] + $course]])));
        $this->assertSame(['text'], array_keys($wrong('teams', ['has_tie' => true, 'text' => ''])));
        $this->assertSame(['has_tie'], array_keys($wrong('teams', ['has_tie' => null, 'text' => null])));
        $this->assertSame(['telefone'], array_keys($wrong('contact', ['telefone' => '11 91111-1111'])), 'one that is not a field is refused, not ignored');
        $this->assertStringNotContainsString('123.456.789-00', (string) json_encode($this->saveCard($bia, 'identity', ['cpf' => '123.456.789-00'])->body), 'what was typed does not come back in the error');
    }

    /** "Não" is an answer by itself. With "Sim" come the words, and going back to "Não" takes them away. */
    public function testATieWithATeamIsYesOrNo(): void
    {
        $bia = $this->registered('Bia Teste');
        $data = fn(): array => array_intersect_key($this->card($bia, 'teams')['data'], ['has_tie' => 0, 'text' => 0]);
        $this->assertSame(['has_tie' => false, 'text' => null], $data());
        $this->assertSame(200, $this->saveCard($bia, 'teams', ['has_tie' => true, 'text' => 'Oriento a Equipe Inventada.'])->status);
        $this->assertSame(['has_tie' => true, 'text' => 'Oriento a Equipe Inventada.'], $data());
        $this->assertSame(200, $this->saveCard($bia, 'teams', ['has_tie' => false])->status);
        $this->assertSame(['has_tie' => false, 'text' => null], $data());
    }

    /** While Bia writes "mecanica", the page offers courses with that word, with the right accents. What she writes can also be in no list. */
    public function testSuggestionsForCourseAndSchool(): void
    {
        $this->s->cadastros->salvar('curso', 'ZZEXEMPLO', 'eng-mecanica', ['nome' => 'Engenharia Mecânica'], null);
        $bia = $this->registered('Bia Teste');
        $ask = fn(array $body): \Baja\Api\App\Answer => $this->post($bia, 'profile/suggestions', $body);
        $this->assertSame(['names' => ['Engenharia Mecânica']], $ask(['field' => 'course', 'text' => 'mecanica'])->body);
        $this->assertSame([], $ask(['field' => 'course', 'text' => 'm'])->body['names'], 'one letter is too little');
        $this->assertSame([], $ask(['field' => 'school', 'text' => 'Escola que Ninguém Conhece'])->body['names']);
        foreach ([['field' => 'curso', 'text' => 'mecanica'], ['field' => 'course', 'text' => 7], ['field' => 'course']] as $wrong) {
            $this->assertRefused(422, 'invalid_fields', $ask($wrong));
        }
        // A name may have up to 200 letters, and nobody types more than 100 to find one in a list.
        $this->assertSame([], $ask(['field' => 'school', 'text' => str_repeat('é', 100)])->body['names']);
        foreach (['course', 'school'] as $field) {
            $long = $ask(['field' => $field, 'text' => str_repeat('a ', 50) . 'b']);
            $this->assertRefused(422, 'invalid_fields', $long);
            $this->assertSame(['text'], array_keys($long->body['fields']));
        }
        $this->assertRefused(401, 'not_logged_in', $this->post(null, 'profile/suggestions', ['field' => 'course', 'text' => 'mecanica']));
        $this->assertSame(200, $this->saveCard($bia, 'education', ['items' => [['level' => 'graduacao', 'course' => 'Curso Inventado', 'school' => 'Escola Inventada', 'finished' => true, 'year' => 2090]]])->status);
        // "Ensino médio" is not offered any more.
        $this->assertNotContains('medio', array_column($this->card($bia, 'education')['data']['levels'], 'code'));
    }

    /** The old spreadsheets have phones that were never right. Bia reads what is there, with what is wrong; her nickname can still be saved. */
    public function testAWrongPhoneFromAnOldSpreadsheetIsShownAndBlocksNothing(): void
    {
        $bia = $this->registered('Bia Teste');
        $this->banco->executar("UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = ?", [$this->s->pessoas->porConta($bia->forumUserId)]);
        $card = $this->card($bia, 'contact');
        $this->assertSame('9111-11', $card['data']['phone']);
        $this->assertSame(['phone'], array_keys($card['problems']));
        $this->assertSame(200, $this->saveCard($bia, 'identity', ['nickname' => 'Bibi'])->status);
        $this->assertSame('9111-11', $this->card($bia, 'contact')['data']['phone'], 'and nobody deleted it');
        $this->assertSame([], $this->ask('PUT', $bia, 'profile/card?card=contact', [
            'version' => $card['version'], 'privacy_id' => $this->get($bia, 'profile')->body['privacy']['id'], 'data' => ['phone' => '11 91111-1111'],
        ])->body['card']['problems']);
    }

    /** The notice about privacy changed while the page was open: she would be agreeing with words she did not see. */
    public function testAnotherPrivacyNoticeIsRefused(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $this->assertFalse($this->get($bia, 'profile')->body['privacy']['was_seen']);
        $card = $this->card($bia, 'contact');
        $body = ['version' => $card['version'], 'privacy_id' => 999999999, 'data' => ['phone' => '11 91111-1111']];
        $this->assertRefused(409, 'not_possible_now', $this->ask('PUT', $bia, 'profile/card?card=contact', $body));
        $this->assertNull($this->card($bia, 'contact')['data']['phone']);
        $this->assertSame(200, $this->saveCard($bia, 'contact', ['phone' => '11 91111-1111'])->status);
        $this->assertTrue($this->get($bia, 'profile')->body['privacy']['was_seen']);
    }

    /** She stops the invitations and changes her mind. */
    public function testStoppingAndResumingInvitations(): void
    {
        $bia = $this->registered('Bia Teste');
        $this->assertTrue($this->card($bia, 'preferences')['data']['receives_invitations']);
        foreach ([false, true] as $receive) {
            $this->assertSame(200, $this->saveCard($bia, 'preferences', ['receives_invitations' => $receive])->status);
            $this->assertSame($receive, $this->card($bia, 'preferences')['data']['receives_invitations']);
        }
        $this->assertRefused(422, 'invalid_fields', $this->saveCard($bia, 'preferences', ['receives_invitations' => 'sim']));
    }

    /** The diet she asked us to keep is shown to her, and gone after "Apagar". Ana's stays. */
    public function testDeletingTheKeptDiet(): void
    {
        $this->con->exec("INSERT INTO voluntario_retencao (tipo, dias, atualizado_em) VALUES ('sigilosas_guardadas', 730, '2099-01-01 00:00:00')");
        [$ana, $bia] = [$this->registered('Ana Teste'), $this->registered('Bia Teste')];
        $questions = Formularios::perguntas($this->s->formularios->montar($this->s->formularios->versaoAtual($this->s->formularios->id('ZZEXEMPLO', 'alimentacao'))));
        foreach ([$ana, $bia] as $person) {
            $this->s->guardadas->trocar((int) $this->s->pessoas->porConta($person->forumUserId), 'ZZEXEMPLO', $questions, ['restricao' => [['codigo' => 'vegana', 'rotulo' => 'Vegana']]], true);
        }
        $kept = fn($caller): array => $this->card($caller, 'preferences')['data']['kept_answers'];
        $this->assertSame([['Você tem alguma restrição alimentar?', 'Vegana']], array_map(static fn(array $k) => [$k['question'], $k['answer']], $kept($bia)));

        $this->assertEquals($this->ask('DELETE', $bia, 'profile/kept-answers', [])->body['card'], $this->card($bia, 'preferences'));
        $this->assertSame([], $kept($bia));
        $this->assertCount(1, $kept($ana));
    }

    /** What HR concluded about her answer, and whether HR checked who she is: she reads that it was checked, and none of the notes. */
    public function testWhatIsOnlyForHrIsNotHere(): void
    {
        $bia = $this->registered('Bia Teste');
        $person = (int) $this->s->pessoas->porConta($bia->forumUserId);
        $this->s->ficha->registrarVinculo($person, $this->s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro'], null), 'ZZEXEMPLO', ['equipe' => 'Equipe Que Só o RH Sabe'], 'importacao');
        $this->assertStringNotContainsString('Equipe Que Só o RH Sabe', (string) json_encode($this->get($bia, 'profile')->body, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($this->card($bia, 'identity')['data']['is_checked']);
    }

    /** An account that never said who it is: the page sends it to "Is this you?". */
    public function testAnUnknownAccountHasNoProfileYet(): void
    {
        $this->assertRefused(409, 'unknown_person', $this->get($this->account('nova'), 'profile'));
    }
}
