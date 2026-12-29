<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Api\App\Answer;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Publico;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Asking to be a volunteer, signing up, and what the page is told afterwards.
 *
 * The rules (what is required, who may sign up) belong to the services and
 * are tested with them. Here the question is what crosses to the page: that
 * a person gets their own data and state, nobody else's, and nothing that HR
 * has not published.
 */
final class RegistrationAndSignupTest extends VolunteerApiTestCase
{
    private const SIGNUP = 'signup?event=' . self::EVENT;

    /** Bia does everything in one visit: registers, then signs up, without waiting for HR. */
    public function testANewcomerDoesBothInOneVisit(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $this->assertRefused(409, 'not_possible_now', $this->sendForm($bia, self::SIGNUP, self::respostas()));

        $sent = $this->askToVolunteer($bia);
        $this->assertSame(['em_analise', 'Em análise'], [$sent->body['state'], $sent->body['label']]);

        // One thing is asked before the first sign-up, and once: was she ever at an event?
        $screen = $this->get($bia, self::SIGNUP)->body;
        $this->assertSame([['history', 'facts', 'missing']], array_map(static fn(array $m) => [$m['card'], $m['field'], $m['reason']], $screen['missing']));
        $this->assertSame(['history'], array_column($screen['cards'], 'code'));
        $this->assertTrue($screen['history']['is_empty']);
        $this->assertRefused(409, 'not_possible_now', $this->sendForm($bia, self::SIGNUP, self::respostas()));
        $this->neverTookPart($bia);
        $this->assertSame([[], []], [$this->get($bia, self::SIGNUP)->body['missing'], $this->get($bia, self::SIGNUP)->body['cards']]);
        // Not missing any more. The page still shows it, in one line, for her to change.
        $this->assertTrue($this->get($bia, self::SIGNUP)->body['history']['data']['never_took_part']);

        $signup = $this->sendForm($bia, self::SIGNUP, self::respostas())->body['signup'];
        $this->assertSame('sent', $signup['state']);
        $this->assertSame([['presencial', 'inscrito']], array_map(static fn(array $p) => [$p['code'], $p['state']], $signup['parts']));

        $me = $this->get($bia)->body['me'];
        $this->assertSame('em_analise', $me['registration']['state']);
        $this->assertSame([$signup], $me['signups']);
    }

    /**
     * What the page asks a newcomer: only the four things that are not on
     * file, each with the reason. She has never been to an event, so it may
     * also ask why she wants to come.
     */
    public function testOnlyWhatIsMissingIsAsked(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $missing = fn(): array => array_map(static fn(array $m): string => "{$m['card']}.{$m['field']} {$m['reason']}", $this->get($bia, 'registration')->body['missing']);
        $this->assertSame(['contact.phone missing', 'identity.cpf missing', 'education.items missing', 'teams.text missing'], $missing());
        $screen = $this->get($bia, 'registration')->body;
        $this->assertSame([null, true], [$screen['status'], $screen['asks_motivation']]);
        $this->assertNotContains('', array_column($screen['missing'], 'why'));

        // She fills the phone in her profile, on another day. Then it is not asked again.
        $this->assertSame(200, $this->saveCard($bia, 'contact', ['phone' => '11 91111-1111'])->status);
        $this->assertSame(['identity.cpf missing', 'education.items missing', 'teams.text missing'], $missing());
        $this->assertSame(200, $this->askToVolunteer($bia, ['phone' => null, 'motivation' => 'Quero aprender.'])->status);
        $this->assertSame([], $missing());
    }

    /** "Enviar" with something missing or wrong: nothing is sent, nothing is saved, and each field has its own message. */
    public function testSendingWithSomethingMissingNamesTheFields(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $answer = $this->askToVolunteer($bia, ['phone' => '11 9111', 'year' => null]);
        $this->assertRefused(422, 'invalid_fields', $answer);
        $this->assertEqualsCanonicalizing(['contact.phone', 'education.items'], array_keys($answer->body['fields']));
        $answer = $this->askToVolunteer($bia, ['year' => 20]);
        $this->assertSame(['education.items.0.year'], array_keys($answer->body['fields']), 'which course of the list, and which field of it');

        $screen = $this->get($bia, 'registration')->body;
        $this->assertNull($screen['status']);
        $this->assertCount(4, $screen['missing'], 'the right ones were not saved either, or she would not know which were');
    }

    /** The page is open on two devices. She changed her phone on one, and sends from the other: it is refused, and the page shows her both. */
    public function testAnOldScreenDoesNotUndoANewerOne(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $old = $this->get($bia, 'registration')->body;
        $version = array_column($old['cards'], 'version', 'code')['contact'];
        $this->saveCard($bia, 'contact', ['phone' => '11 90000-0002']);
        $answer = $this->post($bia, 'registration', ['privacy_id' => $old['privacy']['id'], 'cards' => ['contact' => ['version' => $version, 'data' => ['phone' => '11 90000-0003']]], 'motivation' => null]);
        $this->assertRefused(409, 'out_of_date', $answer);
        $this->assertSame('(11) 90000-0002', $this->card($bia, 'contact')['data']['phone_shown']);
    }

    /** What is not a card, or not a field of it, is refused. The page never sends these; somebody trying things might. */
    public function testWhatIsNotACardIsRefused(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $send = fn(mixed $cards): \Baja\Api\App\Answer => $this->post($bia, 'registration', ['privacy_id' => $this->get($bia, 'registration')->body['privacy']['id'], 'cards' => $cards, 'motivation' => null]);
        $this->assertRefused(404, 'not_found', $send(['contato' => ['version' => 'x', 'data' => ['phone' => '11 91111-1111']]]));
        foreach (['tudo', ['contact' => 'tudo'], ['contact' => ['version' => 'x', 'data' => ['telefone' => '11 91111-1111']]]] as $cards) {
            $this->assertRefused(422, 'invalid_fields', $send($cards));
        }
        $this->assertNull($this->get($bia, 'registration')->body['status']);
    }

    /** The CPF never goes back to the page whole. It is shown masked, and is not asked again. */
    public function testTheCpfComesBackMasked(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $cpf = self::cpf('123456780');
        $this->askToVolunteer($bia, ['cpf' => $cpf]);

        foreach (['registration', 'profile'] as $address) {
            $answer = $this->get($bia, $address)->body;
            $this->assertNotNull(array_column($answer['cards'], null, 'code')['identity']['data']['cpf']);
            $this->assertStringNotContainsString($cpf, (string) json_encode($answer));
        }
        $this->assertSame(200, $this->askToVolunteer($bia, ['phone' => '11 93333-3333'])->status);
    }

    /**
     * Bia types a CPF that is already on Ana's record. She could be trying to
     * learn whether Ana is a volunteer, so she reads exactly what anybody
     * else reads.
     */
    public function testACpfThatIsOnAnotherRecordIsNotMentioned(): void
    {
        $cpf = self::cpf('123456780');
        $first = $this->askToVolunteer($this->newcomer('Ana Teste'), ['cpf' => $cpf]);
        $second = $this->askToVolunteer($bia = $this->newcomer('Bia Teste'), ['cpf' => $cpf]);
        $this->assertSame(200, $second->status);
        $this->assertEquals($first->body, $second->body);
        // Nor later, on her profile.
        $this->assertSame([], $this->card($bia, 'identity')['problems']);
    }

    /**
     * THE RESULT MUST NOT ESCAPE BEFORE HR PUBLISHES IT. Inside, one person
     * is already selected, another is on the waitlist and another refused.
     * To each of them the page says what it said before: "Inscrito". The
     * whole answer is compared, so a hidden field that differed, which
     * anybody can read with the browser's tools, would fail too.
     *
     * @param EstadoCandidatura[] $inside
     */
    #[DataProvider('decisions')]
    public function testBeforePublishingTheAnswerDoesNotGiveTheResultAway(array $inside): void
    {
        $bia = $this->signedUp('Bia Teste');
        $before = [$this->get($bia), $this->get($bia, self::SIGNUP)];
        $this->decideInside($bia, ...$inside);
        $this->assertEquals($before, [$this->get($bia), $this->get($bia, self::SIGNUP)]);
        $this->assertSame('Inscrito', $before[0]->body['me']['signups'][0]['parts'][0]['label']);
        $this->assertStringNotContainsString('Motivo interno', (string) json_encode($before));
    }

    /** @return array<string, array{EstadoCandidatura[]}> */
    public static function decisions(): array
    {
        return [
            'selected' => [[EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO]],
            'waitlist' => [[EstadoCandidatura::ELEGIVEL, EstadoCandidatura::LISTA_DE_ESPERA]],
            'refused' => [[EstadoCandidatura::RECUSADO]],
            'not eligible' => [[EstadoCandidatura::NAO_ELEGIVEL]],
        ];
    }

    /** After publishing, each one reads their own. Whoever was refused reads who to write to, and not why. */
    public function testAfterPublishingEachOneReadsTheirResult(): void
    {
        [$ana, $bia, $caio] = [$this->signedUp('Ana Teste'), $this->signedUp('Bia Teste'), $this->signedUp('Caio Teste')];
        $this->decideInside($ana, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
        $this->decideInside($caio, EstadoCandidatura::RECUSADO);
        $this->publicar();
        $part = fn($caller): array => $this->get($caller)->body['me']['signups'][0]['parts'][0];
        $this->assertSame('Selecionado', $part($ana)['label']);
        $this->assertSame('Lista de espera', $part($bia)['label']);
        $this->assertSame(['Recusado', 'voluntarios@exemplo.invalid'], [$part($caio)['label'], $part($caio)['contact']]);
        $this->assertStringNotContainsString('Motivo interno', (string) json_encode([$this->get($caio)->body, $this->get($caio, self::SIGNUP)->body]));
    }

    /** HR asks for something: the person reads the message for them, sends again, and it goes back to HR. */
    public function testHrAsksForSomething(): void
    {
        $bia = $this->registered('Bia Teste');
        $id = (int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE programa_id = ? AND pessoa_id = ?', ['ZZEXEMPLO', $this->s->pessoas->porConta($bia->forumUserId)]);
        $hr = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->s->analiseCadastros->pedirInformacao($id, 'Confira o seu telefone.', $hr, 'Nota só do RH');

        $status = $this->get($bia, 'registration')->body['status'];
        $this->assertSame(['falta_informacao', 'Confira o seu telefone.'], [$status['state'], $status['message']]);
        $this->assertStringNotContainsString('Nota só do RH', (string) json_encode($this->get($bia)->body));
        $this->assertSame('em_analise', $this->askToVolunteer($bia, ['phone' => '11 94444-4444'])->body['state']);
    }

    /** Her answer about teams comes with the sign-up: the same, or new words. Nothing said is not "the same". */
    public function testTheAnswerAboutTeams(): void
    {
        $bia = $this->registered('Bia Teste', ['teams' => 'Fui da Equipe Inventada.']);
        $this->assertSame('Fui da Equipe Inventada.', $this->get($bia, self::SIGNUP)->body['teams']['text']);

        $empty = $this->sendForm($bia, self::SIGNUP, self::respostas(['compromisso' => null]), ' ');
        $this->assertRefused(422, 'invalid_fields', $empty);
        $this->assertSame(['teams', 'compromisso'], array_keys($empty->body['fields']), 'both at once');
        $screen = $this->get($bia, self::SIGNUP)->body;
        $this->assertRefused(422, 'invalid_fields', $this->post($bia, self::SIGNUP, ['version_id' => $screen['form']['version_id'], 'privacy_id' => $screen['privacy']['id'], 'answers' => self::respostas()]));

        $this->assertSame(200, $this->sendForm($bia, self::SIGNUP, self::respostas(), 'Agora oriento a Equipe Inventada.')->status);
        $this->assertSame('Agora oriento a Equipe Inventada.', $this->card($bia, 'teams')['data']['text']);
    }

    /**
     * The rules for volunteers come from the program's JSON file. Bia ticks
     * them once, when she registers. Then a new version comes: her next
     * sign-up says that they changed and needs the tick again, and meanwhile
     * nothing happens to her registration.
     */
    public function testTheRulesOfTheProgramAreAcceptedOnceForEachVersion(): void
    {
        $caio = $this->newcomer('Caio Teste');
        $rules = $this->get($caio, 'registration')->body['rules'];
        $this->assertSame(['Regras para voluntários', 'https://exemplo.invalid/regras', false, false], [$rules['title'], $rules['url'], $rules['is_accepted'], $rules['have_changed']]);
        $this->assertStringContainsString('Leia as regras', $rules['body']);
        $empty = ['privacy_id' => $this->get($caio, 'registration')->body['privacy']['id'], 'cards' => new \stdClass(), 'motivation' => null];
        $this->assertContains('rules', array_keys($this->post($caio, 'registration', $empty + ['rules_id' => null])->body['fields']));

        $bia = $this->registered('Bia Teste');
        $this->neverTookPart($bia);
        $screen = $this->get($bia, self::SIGNUP)->body;
        $this->assertSame([true, false], [$screen['rules']['is_accepted'], $screen['rules']['have_changed']]);
        $send = fn(?int $ticked): Answer => $this->post($bia, self::SIGNUP, ['version_id' => $screen['form']['version_id'], 'privacy_id' => $screen['privacy']['id'], 'answers' => self::respostas(), 'teams' => null, 'rules_id' => $ticked]);
        $this->assertSame(200, $send(null)->status, 'she agreed when she registered');

        $old = $screen['rules']['id'];
        $new = $this->banco->inserir('voluntario_texto', ['versao' => '2'] + array_diff_key($this->banco->linha('SELECT * FROM voluntario_texto WHERE texto_id = ?', [$old]), ['texto_id' => 0]));
        $this->banco->executar('UPDATE voluntario_programa SET regras_texto_id = ? WHERE regras_texto_id = ?', [$new, $old]);
        $rules = $this->get($bia, self::SIGNUP)->body['rules'];
        $this->assertSame([$new, '2', false, true], [$rules['id'], $rules['version'], $rules['is_accepted'], $rules['have_changed']]);
        $this->assertSame('em_analise', $this->get($bia, 'registration')->body['status']['state']);
        $this->assertSame(['rules'], array_keys($send(null)->body['fields']));
        $this->assertRefused(409, 'not_possible_now', $send($old));
        $this->assertSame(200, $send($new)->status);
        $this->assertTrue($this->get($bia, self::SIGNUP)->body['rules']['is_accepted']);

        $this->banco->executar('UPDATE voluntario_programa SET regras_texto_id = NULL WHERE regras_texto_id = ?', [$new]);
        $this->assertSame([null, 200], [$this->get($bia, self::SIGNUP)->body['rules'], $send(null)->status], 'a program without rules asks nothing');
    }

    /**
     * The same event has two sign-ups, one for people without a finished
     * degree and one for people with one. Each person sees theirs, on the first
     * page and by the address, which somebody may have sent them.
     */
    public function testEachAudienceSeesItsOwn(): void
    {
        $this->s->campanhas->gravarPublico($this->campanha, Publico::FORMADOS, null);
        $this->outraCampanha('exemplo-n', 'nao_formados');
        $codes = fn($caller): array => array_column($this->get($caller)->body['open_events'], 'code');
        $graduate = $this->registered('Ana Teste');
        $student = $this->registered('Bia Teste', ['finished' => false, 'year' => 2101]);

        $this->assertSame([self::EVENT], $codes($graduate));
        $this->assertSame(['exemplo-n'], $codes($student));
        // Davi finished school and stopped there: no degree, and not studying. He is with the students.
        // Nobody can choose that level any more, so his is from before.
        $davi = $this->registered('Davi Teste');
        $this->banco->executar("UPDATE pessoa_formacao SET nivel = 'medio', curso = NULL, escola = NULL WHERE pessoa_id = (SELECT pessoa_id FROM pessoa WHERE nome = 'Davi Teste')");
        $this->assertSame(['exemplo-n'], $codes($davi));
        $this->assertCount(2, $codes(null), 'a visitor sees both...');
        $this->assertCount(2, $codes($this->newcomer('Caio Teste')), '...and so does somebody who has not told us their education');
        $this->assertSame('Quem ainda não é formado', $this->get($student)->body['open_events'][0]['audience']);

        $screen = $this->get($student, self::SIGNUP)->body;
        $this->assertNull($screen['form']);
        $this->assertStringContainsString('quem já é formado', $screen['not_for_them']);
        $this->assertSame(200, $this->sendForm($student, 'signup?event=exemplo-n', self::respostas())->status);
        // Whoever goes around the page is refused by the service.
        $form = $this->get($graduate, self::SIGNUP)->body;
        $this->assertRefused(409, 'not_possible_now', $this->post($student, self::SIGNUP, ['version_id' => $form['form']['version_id'], 'privacy_id' => $form['privacy']['id'], 'answers' => self::respostas(), 'teams' => null]));
    }

    /**
     * Ana came from an old spreadsheet, approved, and her education is
     * unknown. The first page asks for it, instead of guessing, and then
     * shows the sign-up that is hers.
     */
    public function testAnUnknownEducationIsAsked(): void
    {
        $this->s->campanhas->gravarPublico($this->campanha, Publico::FORMADOS, null);
        $this->outraCampanha('exemplo-n', 'nao_formados');
        $ana = $this->registered('Ana Teste');
        $this->banco->executar('DELETE FROM pessoa_formacao');
        $this->banco->executar("UPDATE voluntario_cadastro SET estado = 'aprovado', enviado_em = NULL");

        $first = $this->get($ana)->body;
        $this->assertSame([[], 'education'], [$first['open_events'], $first['me']['education']['card']['code']]);
        $this->assertSame(200, $this->saveCard($ana, 'education', ['items' => [['level' => 'graduacao', 'course' => null, 'school' => 'Universidade Exemplo', 'finished' => false, 'year' => 2101]]])->status);
        $then = $this->get($ana)->body;
        $this->assertSame([['exemplo-n'], null], [array_column($then['open_events'], 'code'), $then['me']['education']]);
        // Approved long ago, she does not ask to be a volunteer again.
        $this->assertSame(200, $this->sendForm($ana, 'signup?event=exemplo-n', self::respostas())->status);
        $this->assertSame('aprovado', $this->get($ana)->body['me']['registration']['state']);
    }

    /** Two events on the same days: the second is refused, and the page gets words that say which one to leave. */
    public function testTwoEventsOnTheSameDays(): void
    {
        $bia = $this->signedUp('Bia Teste');
        $this->outraCampanha('exemplo-b', 'todos');
        $refused = $this->sendForm($bia, 'signup?event=exemplo-b', self::respostas());
        $this->assertRefused(409, 'not_possible_now', $refused);
        $this->assertStringContainsString('"Nacional 2099"', $refused->body['error']);
        $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => null]);
        $this->assertSame(200, $this->sendForm($bia, 'signup?event=exemplo-b', self::respostas())->status);
    }

    /** She changes her days and leaves it halfway. What she had sent still counts, and the page says there is something unsent. */
    public function testChangingAfterSending(): void
    {
        $bia = $this->signedUp('Bia Teste');
        $this->saveDraft($bia, self::SIGNUP, self::respostas(['observacoes' => 'Chego de ônibus']));
        $screen = $this->get($bia, self::SIGNUP)->body;
        $this->assertTrue($screen['signup']['has_unsent_changes']);
        $this->assertSame('sent', $screen['signup']['state']);
        $this->assertSame('Chego de ônibus', $screen['answers']['observacoes']);
        $this->assertStringNotContainsString('ônibus', (string) json_encode($screen['sent_answers'], JSON_UNESCAPED_UNICODE), 'the sent one is unchanged');

        $this->sendForm($bia, self::SIGNUP, self::respostas(['observacoes' => 'Chego de ônibus']));
        $this->assertFalse($this->get($bia, self::SIGNUP)->body['signup']['has_unsent_changes']);
    }

    /** She leaves, and may come back while sign-up is open. */
    public function testWithdrawingAndComingBack(): void
    {
        $bia = $this->signedUp('Bia Teste');
        $this->assertSame('desistiu', $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial'])->body['signup']['parts'][0]['state']);
        $this->assertSame('inscrito', $this->sendForm($bia, self::SIGNUP, self::respostas())->body['signup']['parts'][0]['state']);
        $this->assertSame('withdrawn', $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => null])->body['signup']['state']);
    }

    /** Sign-up closed yesterday: no form and no changes, but she still reads what she sent, and can still leave. */
    public function testAfterItCloses(): void
    {
        $bia = $this->signedUp('Bia Teste');
        $late = $this->registered('Caio Teste');
        $this->clock->moveTo('2099-01-21 10:00:00');

        $screen = $this->get($bia, self::SIGNUP)->body;
        $this->assertNull($screen['form']);
        $this->assertSame('Do que você quer participar?', $screen['sent_answers'][0]['text']);
        $this->assertSame(['Competição'], $screen['sent_answers'][0]['value'], 'names, not codes');
        $answer = $this->saveDraft($late, self::SIGNUP, self::respostas());
        $this->assertRefused(409, 'closed', $answer);
        $this->assertStringNotContainsStringIgnoringCase('campanha', $answer->body['error'], 'our word, not theirs');
        $this->assertSame(200, $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial'])->status);
    }

    /**
     * Sign-up closed. Her sign-up is still on the first page, before and
     * after the result, and she can leave in both. The day after the event it
     * is gone. Somebody who never signed up sees nothing of that event.
     */
    public function testAfterItClosesItIsStillOnTheFirstPage(): void
    {
        [$bia, $caio, $late] = [$this->signedUp('Bia Teste'), $this->signedUp('Caio Teste'), $this->registered('Davi Teste')];
        $mine = fn($caller): array => $this->get($caller)->body['me']['signups'];
        $this->assertSame([self::EVENT, true], [$mine($bia)[0]['event']['code'], $mine($bia)[0]['is_open']]);
        $this->clock->moveTo('2099-01-21 10:00:00');

        $this->assertSame([], $this->get($bia)->body['open_events']);
        $this->assertSame([], $mine($late));
        [$before] = $mine($bia);
        $this->assertSame([self::EVENT, false, 'Inscrito'], [$before['event']['code'], $before['is_open'], $before['parts'][0]['label']]);
        $this->decideInside($bia, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
        $this->assertEquals([$before], $mine($bia), 'decided inside, and not published');
        $this->assertSame(200, $this->post($caio, 'signup/withdraw?event=' . self::EVENT, ['part' => null])->status);
        $this->assertSame('withdrawn', $mine($caio)[0]['state']);

        $this->publicar();
        $this->assertSame('Selecionado', $mine($bia)[0]['parts'][0]['label']);
        $this->assertSame(200, $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial'])->status);
        $this->assertSame('desistiu', $mine($bia)[0]['parts'][0]['state']);

        $this->clock->moveTo('2099-04-30 10:00:00');
        $this->assertSame([], $mine($bia));
    }

    /** She also signed up for an event of another program. That one is on the other program's site. */
    public function testAnEventOfAnotherSiteIsNotHere(): void
    {
        $bia = $this->signedUp('Bia Teste');
        $this->banco->executar("UPDATE voluntario_campanha SET programa_id = 'AERO' WHERE campanha_id = ?", [$this->campanha]);
        $this->assertSame([], $this->get($bia)->body['me']['signups']);
    }

    /** A part that is not hers and one that does not exist: the same answer. Nothing changes for the other person. */
    public function testNobodyCanTouchSomebodyElses(): void
    {
        $ana = $this->signedUp('Ana Teste');
        $bia = $this->registered('Bia Teste');
        $notHers = $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial']);
        $this->assertRefused(404, 'not_found', $notHers);
        $this->assertEquals($notHers, $this->post($bia, 'signup/withdraw?event=' . self::EVENT, ['part' => 'nao-existe']));
        $this->assertSame('inscrito', $this->get($ana)->body['me']['signups'][0]['parts'][0]['state']);
    }

    /** An event HR is still preparing answers like one that does not exist, so nobody learns the plans from its code. */
    public function testAnEventStillBeingPreparedDoesNotExistYet(): void
    {
        $bia = $this->registered('Bia Teste');
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $answer = $this->get($bia, self::SIGNUP);
        $this->assertRefused(404, 'not_found', $answer);
        $this->assertEquals($answer, $this->get($bia, 'signup?event=nao-existe'));
        $this->assertSame([], $this->get(null)->body['open_events']);
    }

    /** Before saying who they are, an account has no form to fill in. The page sends it to "Is this you?". */
    public function testAnUnknownAccountIsSentToSayWhoItIs(): void
    {
        $this->assertRefused(409, 'unknown_person', $this->get($this->account('nova'), 'registration'));
        $this->assertRefused(409, 'unknown_person', $this->get($this->account('nova2'), self::SIGNUP));
    }
}
