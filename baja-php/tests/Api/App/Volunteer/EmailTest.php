<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

/**
 * Adding another e-mail address to the profile (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * An address on file connects accounts to people. So one that somebody only
 * typed counts for nothing until they open the link we send to it, and the
 * link works only for the account that asked. The rules are tested with the
 * services (EmailsPessoaTest); here, what the page gets.
 *
 * "The secret" is the random part of the link, after the "#".
 */
final class EmailTest extends VolunteerApiTestCase
{
    private const NEW = 'outro@exemplo.invalid';

    /** The addresses of a card's answer, with where each stands. @return array<string, string> */
    private static function addresses(array $card): array
    {
        return array_map(static fn(array $e): string => $e['is_waiting'] ? 'waiting' : ($e['is_main'] ? 'main' : 'confirmed'), array_column($card['data']['emails'], null, 'email'));
    }

    /** Caio is not a volunteer, and may do this too. He types another address, opens the link, and later takes it away. */
    public function testAnotherAddressFromBeginningToEnd(): void
    {
        $caio = $this->newcomer('Caio Teste');
        $asked = $this->ask('POST', $caio, 'profile/email', ['email' => self::NEW]);
        $this->assertSame(200, $asked->status, (string) json_encode($asked->body));
        $this->assertSame(['caio@exemplo.invalid' => 'main', self::NEW => 'waiting'], self::addresses($asked->body['card']));

        $this->enviarFila();
        $secret = $this->carteiro->segredo('/perfil/email');
        $this->assertSame(['confirmed' => true], $this->ask('POST', $caio, 'profile/email/confirm', ['secret' => $secret])->body);
        $this->assertSame(['confirmed' => true], $this->ask('POST', $caio, 'profile/email/confirm', ['secret' => $secret])->body, 'opened twice');
        $this->assertSame('confirmed', self::addresses($this->card($caio, 'contact'))[self::NEW]);

        $removed = $this->ask('DELETE', $caio, 'profile/email', ['email' => self::NEW]);
        $this->assertSame(['caio@exemplo.invalid' => 'main'], self::addresses($removed->body['card']));
        $this->assertRefused(404, 'not_found', $this->ask('DELETE', $caio, 'profile/email', ['email' => self::NEW]));
        $this->assertRefused(409, 'not_possible_now', $this->ask('DELETE', $caio, 'profile/email', ['email' => 'caio@exemplo.invalid']));
    }

    /** He typed it wrong, and takes it back before the link is opened. The link then does nothing. */
    public function testTakingBackOneThatStillWaits(): void
    {
        $caio = $this->newcomer('Caio Teste');
        $this->ask('POST', $caio, 'profile/email', ['email' => self::NEW]);
        $this->enviarFila();
        $removed = $this->ask('DELETE', $caio, 'profile/email', ['email' => self::NEW]);
        $this->assertSame(['caio@exemplo.invalid' => 'main'], self::addresses($removed->body['card']));
        $this->assertRefused(422, 'invalid_link', $this->ask('POST', $caio, 'profile/email/confirm', ['secret' => $this->carteiro->segredo('/perfil/email')]));
    }

    /** Bia opens Caio's link with her own account. It is refused, and becomes neither's. */
    public function testTheLinkWorksOnlyForTheAccountThatAsked(): void
    {
        [$caio, $bia] = [$this->newcomer('Caio Teste'), $this->newcomer('Bia Teste')];
        $this->ask('POST', $caio, 'profile/email', ['email' => self::NEW]);
        $this->enviarFila();
        $secret = $this->carteiro->segredo('/perfil/email');
        $this->assertRefused(422, 'invalid_link', $this->ask('POST', $bia, 'profile/email/confirm', ['secret' => $secret]));
        $this->assertRefused(422, 'invalid_link', $this->ask('POST', $bia, 'profile/email/confirm', []));
        $this->assertRefused(401, 'not_logged_in', $this->ask('POST', null, 'profile/email/confirm', ['secret' => $secret]));
        $this->assertArrayNotHasKey(self::NEW, self::addresses($this->card($bia, 'contact')));
        $this->assertSame('waiting', self::addresses($this->card($caio, 'contact'))[self::NEW]);
        // Nor can she take it off his profile.
        $this->assertRefused(404, 'not_found', $this->ask('DELETE', $bia, 'profile/email', ['email' => self::NEW]));
    }

    /** What is wrong is said beside the field. An address of somebody else is answered like any other: Caio must not find out. */
    public function testWhatIsSaidAboutAnAddress(): void
    {
        $this->newcomer('Bia Teste');
        $caio = $this->newcomer('Caio Teste');
        foreach (['', 'caio', 'caio@exemplo.invalid', null] as $wrong) {
            $answer = $this->ask('POST', $caio, 'profile/email', ['email' => $wrong]);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame(['email'], array_keys($answer->body['fields']));
        }
        $this->assertSame('waiting', self::addresses($this->ask('POST', $caio, 'profile/email', ['email' => 'bia@exemplo.invalid'])->body['card'])['bia@exemplo.invalid']);
    }
}
