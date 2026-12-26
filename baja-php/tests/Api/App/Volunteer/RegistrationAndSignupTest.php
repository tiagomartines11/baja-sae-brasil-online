<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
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
        $id = $this->s->cadastroVoluntario->ler('ZZEXEMPLO', (int) $this->s->pessoas->porConta($bia->forumUserId))['cadastro_id'];
        $hr = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->s->analiseCadastros->pedirInformacao($id, 'Confira o seu telefone.', $hr, 'Nota só do RH');

        $status = $this->get($bia, 'registration')->body['status'];
        $this->assertSame(['falta_informacao', 'Confira o seu telefone.'], [$status['state'], $status['message']]);
        $this->assertStringNotContainsString('Nota só do RH', (string) json_encode($this->get($bia)->body));
        $this->assertSame('em_analise', $this->askToVolunteer($bia, ['phone' => '11 94444-4444'])->body['state']);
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
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho');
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
