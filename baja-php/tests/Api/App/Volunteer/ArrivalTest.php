<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Pessoa\Links;

/**
 * "Is this you?": finding out which person a forum account is.
 *
 * THE SITUATION
 *
 * Ana volunteered last year, and HR has her in the old spreadsheet, already
 * imported. Today she logs in with her forum account for the first time. If
 * we recognise her, she only confirms what we know. If we take somebody else
 * for her, that person reads and changes Ana's data. So we connect an account
 * to a record only with proof, and when there is none we say so without
 * telling anything about who is on file.
 */
final class ArrivalTest extends VolunteerApiTestCase
{
    /** Ana as the import left her: a record with an address, and no account. */
    private function anaOnFile(string $email = 'ana@exemplo.invalid'): int
    {
        $id = $this->pessoa('Ana Teste Silva');
        $this->s->pessoas->adicionarEmail($id, $email);
        return $id;
    }

    /** The secret in an e-mail to Ana, as the sending command makes it. */
    private function linkFor(int $personId, string $kind = Links::CONVITE): string
    {
        return $this->s->links->criar($personId, $this->s->pessoas->emailPrincipal($personId)['email_id'], $kind, $this->campanha)['segredo'];
    }

    /** The forum made her confirm the same address we have: she is greeted by name, and nothing is asked. */
    public function testSomebodyOnFileIsRecognisedByTheirConfirmedAddress(): void
    {
        $this->anaOnFile();
        $ana = $this->account('ana');
        $this->assertNull($this->get($ana)->body['me'], 'just looking connects nothing');

        $this->assertSame(['first_name' => 'Ana', 'connected_now' => true], $this->post($ana, 'arrive')->body);
        $this->assertSame('Ana', $this->get($ana)->body['me']['first_name']);
        $this->assertFalse($this->post($ana, 'arrive')->body['connected_now'], 'the greeting is for the first time only');
    }

    /**
     * Three people we cannot recognise: an address we do not know, one the
     * forum never confirmed, and one that two people share. Word for word the
     * same answer, or it would tell whether somebody is on file.
     */
    public function testWhenWeCannotTellTheAnswerNeverSaysWhy(): void
    {
        $this->anaOnFile();
        foreach (['Bia Teste', 'Caio Teste'] as $name) {
            $this->s->pessoas->adicionarEmail($this->pessoa($name), 'familia@exemplo.invalid');
        }
        $unknown = $this->post($this->account('desconhecida'), 'arrive');
        $this->assertSame(['first_name' => null, 'connected_now' => false], $unknown->body);
        $this->assertEquals($unknown, $this->post($this->account('nova', 'ana@exemplo.invalid', confirmed: false), 'arrive'));
        $this->assertEquals($unknown, $this->post($this->account('familia'), 'arrive'));
    }

    /** "É minha primeira vez": she exists from now on, by the name she wrote. No login of the judge area is created. */
    public function testSomebodyNew(): void
    {
        $logins = $this->quantas('user');
        $bia = $this->account('bia');
        $this->assertSame('Bia', $this->post($bia, 'start', ['name' => ' Bia Teste '])->body['first_name']);
        $this->assertNull($this->get($bia)->body['me']['registration'], 'and still has everything to fill in');
        $this->assertSame($logins, $this->quantas('user'));
    }

    /**
     * Before HR has prepared the program, nobody may register, and the page
     * has to know it before anybody types: "registration_open" is false.
     *
     * Bia looks as a visitor, then logged in, and finally goes around the page
     * and sends her name anyway. She is refused, and no person was created.
     * Ana registered in time. Her pages have nothing to show either: every
     * profile is shown with the program's privacy notice, and there is none.
     *
     * Then HR finishes, and the same request of Bia's works.
     */
    public function testNobodyRegistersBeforeTheProgramIsReady(): void
    {
        [$bia, $ana] = [$this->account('bia'), $this->newcomer('Ana Teste')];
        $ready = $this->banco->linha("SELECT * FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $this->banco->executar("DELETE FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $people = $this->quantas('pessoa');

        foreach ([null, $bia, $ana] as $who) {
            $page = $this->get($who)->body;
            $this->assertSame([false, null], [$page['registration_open'], $page['me']]);
        }
        $this->assertRefused(409, 'registration_closed', $this->post($bia, 'start', ['name' => 'Bia Teste']));
        foreach ([$bia, $ana] as $who) {
            $this->assertRefused(409, 'registration_closed', $this->ask('GET', $who, 'profile', null));
            $this->assertRefused(409, 'registration_closed', $this->get($who, 'registration'));
        }
        $this->assertSame($people, $this->quantas('pessoa'), 'nobody was created');

        $this->banco->inserir('voluntario_programa', $ready);
        $this->assertTrue($this->get(null)->body['registration_open']);
        $this->assertSame('Bia', $this->post($bia, 'start', ['name' => 'Bia Teste'])->body['first_name']);
        $this->assertSame($people + 1, $this->quantas('pessoa'));
        $this->assertSame('Ana', $this->get($ana)->body['me']['first_name'], 'and Ana is where she was');
        $this->assertSame(200, $this->ask('GET', $ana, 'profile', null)->status);
    }

    /** Without a name there is nothing to register. The page marks the field. */
    public function testTheNameIsNeeded(): void
    {
        $answer = $this->post($this->account('bia'), 'start', ['name' => '  ']);
        $this->assertRefused(422, 'invalid_fields', $answer);
        $this->assertArrayHasKey('name', $answer->body['fields']);
    }

    /**
     * "Já fui voluntário": the link goes to an address on file, and to no
     * other. The person asking reads the same either way.
     */
    public function testAskingForALinkSaysTheSameForKnownAndUnknownAddresses(): void
    {
        $this->anaOnFile('antigo@exemplo.invalid');
        $someone = $this->account('alguem');
        $known = $this->post($someone, 'ask-link', ['email' => 'antigo@exemplo.invalid']);
        $unknown = $this->post($someone, 'ask-link', ['email' => 'ninguem@exemplo.invalid']);
        $this->assertSame(['asked' => true], $known->body);
        $this->assertEquals($known, $unknown);

        $this->enviarFila();
        $this->assertCount(1, $this->carteiro->enviados, 'only the known address gets an e-mail');

        // Copied from a message with a space in the middle: it is still an address. "ana" is not.
        $this->assertEquals($known, $this->post($someone, 'ask-link', ['email' => ' outra @exemplo.invalid ']));
        $wrong = $this->post($someone, 'ask-link', ['email' => 'ana']);
        $this->assertRefused(422, 'invalid_fields', $wrong);
        $this->assertSame(['email'], array_keys($wrong->body['fields']));
    }

    /** An invitation connects the account, whatever its own address is. */
    public function testAnInvitationConnects(): void
    {
        $secret = $this->linkFor($this->anaOnFile());
        $ana = $this->account('ana-nova', 'outro@exemplo.invalid');
        $this->assertSame(['first_name' => 'Ana', 'waits_for_hr' => false], $this->post($ana, 'use-link', ['secret' => $secret])->body);
        $this->assertSame('Ana', $this->get($ana)->body['me']['first_name']);
    }

    /**
     * Ana forwards her invitation to Bia, who opens it. Without a question
     * in between, Bia's account would be tied to Ana's record. So the page
     * first asks what the link is, and shows "Este convite foi enviado para
     * Ana". Asking uses nothing up and connects nothing, and tells the first
     * name only.
     */
    public function testAForwardedInvitationSaysWhoItWasFor(): void
    {
        $secret = $this->linkFor($this->anaOnFile());
        $bia = $this->account('bia');
        $answer = $this->post($bia, 'read-link', ['secret' => $secret]);
        $this->assertSame(['first_name' => 'Ana', 'already_connected' => false, 'has_record' => false, 'event_name' => 'Nacional 2099'], $answer->body);
        $this->assertNull($this->get($bia)->body['me'], 'Bia is still nobody\'s');
        $this->assertRefused(401, 'not_logged_in', $this->post(null, 'read-link', ['secret' => $secret]));

        // The real Ana can still use it, and asking again finds nothing left to ask.
        $ana = $this->account('ana-nova', 'outro@exemplo.invalid');
        $this->assertSame(200, $this->post($ana, 'use-link', ['secret' => $secret])->status);
        $this->assertTrue($this->post($ana, 'read-link', ['secret' => $secret])->body['already_connected']);
        $this->assertRefused(422, 'invalid_link', $this->post($bia, 'read-link', ['secret' => $secret]));
    }

    /** Used by another account, expired, or invented: the same words, so a link found somewhere tells nothing. */
    public function testALinkThatIsNoLongerGood(): void
    {
        $used = $this->linkFor($this->anaOnFile());
        $this->post($this->account('ana-nova', 'outro@exemplo.invalid'), 'use-link', ['secret' => $used]);
        $other = $this->account('outra', 'outra@exemplo.invalid');
        $answer = $this->post($other, 'use-link', ['secret' => $used]);
        $this->assertRefused(422, 'invalid_link', $answer);
        $this->assertEquals($answer, $this->post($other, 'use-link', ['secret' => str_repeat('x', 43)]));

        $old = $this->linkFor($this->anaOnFile('segunda@exemplo.invalid'), Links::CONTA);
        $this->clock->moveTo('2099-01-13 10:00:00'); // It lasts two days.
        $this->assertEquals($answer, $this->post($other, 'use-link', ['secret' => $old]));
    }

    /**
     * Ana said "É minha primeira vez", and remembers only later that she was
     * here before. She opens the link sent to her old address: "it is me" is
     * kept, and HR decides. Until then her page has only what it had, and the
     * name in the answer is the one of her own record.
     */
    public function testSomebodyWithARecordConfirmsAnotherOne(): void
    {
        $ana = $this->account('aninha', 'nova@exemplo.invalid');
        $this->assertSame(200, $this->post($ana, 'start', ['name' => 'Aninha Teste'])->status);
        $before = $this->get($ana)->body;
        $secret = $this->linkFor($this->anaOnFile(), Links::CONTA);
        $this->assertSame([false, true], array_values(array_intersect_key($this->post($ana, 'read-link', ['secret' => $secret])->body, ['already_connected' => 0, 'has_record' => 0])));
        foreach (['once', 'and again'] as $_) {
            $this->assertSame(['first_name' => 'Aninha', 'waits_for_hr' => true], $this->post($ana, 'use-link', ['secret' => $secret])->body);
        }
        $this->assertSame($before, $this->get($ana)->body);
        $this->assertSame(0, $this->quantas('pessoa', 'unida_a_id IS NOT NULL'));
        // Nobody else can use it any more.
        $this->assertRefused(422, 'invalid_link', $this->post($this->account('bia'), 'use-link', ['secret' => $secret]));
    }

    /** "Parar de receber convites", pressed by somebody who is not logged in. */
    public function testStoppingInvitationsWithoutLogin(): void
    {
        $ana = $this->anaOnFile();
        $this->assertSame(['stopped' => true], $this->post(null, 'stop', ['secret' => $this->linkFor($ana)])->body);
        $this->assertSame(1, $this->quantas('pessoa', "pessoa_id = $ana AND sem_convites_em IS NOT NULL"));
        $this->assertRefused(422, 'invalid_link', $this->post(null, 'stop', ['secret' => str_repeat('x', 43)]));
        $this->assertRefused(422, 'invalid_link', $this->post(null, 'stop', []));
    }

    /** Everything else needs a login. */
    public function testAVisitorCanOnlyLookAndStop(): void
    {
        $this->assertSame(200, $this->get(null)->status);
        foreach (['arrive', 'start', 'ask-link', 'use-link', 'registration', 'signup?event=' . self::EVENT] as $address) {
            $this->assertRefused(401, 'not_logged_in', $this->post(null, $address));
        }
        $this->assertRefused(401, 'not_logged_in', $this->get(null, 'registration'));
    }
}
