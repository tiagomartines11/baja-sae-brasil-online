<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * The photo of a volunteer: sending it, who sees it, and HR removing or
 * changing one.
 *
 * WHY IT MATTERS
 *
 * It is the easiest thing here to recognise somebody by, and these addresses
 * are the only way to one. Which rule lets somebody see it is tested in
 * Voluntario/Db/FotosTest. Here: that the address asks that rule about the
 * right person, and that its answers do not say more than they should.
 *
 * NO REAL PHOTOS. Each person sends a square of one colour, and the colour
 * says whose came back.
 */
#[Group('voluntarios')]
final class PhotoTest extends HrApiTestCase
{
    private const RED = [255, 0, 0];
    private const GREEN = [0, 255, 0];

    /** What the program asks: "obrigatoria", "opcional", or null for nothing. */
    private function askForPhoto(?string $how): void
    {
        $this->carregar(['programa' => self::PROGRAM, 'cadastro' => ['privacidade' => 'privacidade'] + ($how === null ? [] : ['foto' => $how])]);
    }

    /** @param int[] $colour */
    private function send(Caller $caller, array $colour, int $width = 300, int $height = 300): Answer
    {
        $privacy = $this->get($caller, 'registration')->body['privacy']['id'];
        return $this->ask('PUT', $caller, 'profile/photo', ['photo' => base64_encode(FotoTeste::lisa($width, $height, 'png', $colour)), 'privacy_id' => $privacy]);
    }

    /** What this caller sees at the address of the photo: its colour, or null for a 404. */
    private function colour(?Caller $caller, string $code, string $size = 'small'): ?string
    {
        $answer = $this->get($caller, "photo?code=$code&size=$size");
        if ($answer->content === null) {
            $this->assertRefused(404, 'not_found', $answer);
            return null;
        }
        $this->assertSame(['image/jpeg', 300], [$answer->content->type, $answer->content->keptFor]);
        return FotoTeste::cor($answer->content->bytes, 100, 100);
    }

    /**
     * Ana cannot register without a photo. She sends one that is no picture,
     * one too small, and then a good one. After that she can register, and
     * changing the photo makes the address of the old one say nothing.
     */
    public function testAPhotoIsNeededToRegister(): void
    {
        $this->askForPhoto('obrigatoria');
        $ana = $this->newcomer('Ana Teste');
        $refused = $this->askToVolunteer($ana);
        $this->assertRefused(422, 'invalid_fields', $refused);
        $this->assertSame(['photo.photo'], array_keys($refused->body['fields']));

        foreach (['', 'not base64!', base64_encode('not a picture')] as $wrong) {
            $answer = $this->ask('PUT', $ana, 'profile/photo', ['photo' => $wrong, 'privacy_id' => $this->get($ana, 'registration')->body['privacy']['id']]);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame(['photo'], array_keys($answer->body['fields']));
        }
        $this->assertRefused(422, 'invalid_fields', $this->send($ana, self::RED, 255, 255));

        $card = $this->send($ana, self::RED)->body['card'];
        $this->assertSame(['photo', [], false], [$card['code'], (array) $card['problems'], $card['is_empty']]);
        $this->assertTrue($card['fields']['photo']['is_required']);
        $this->assertSame(200, $this->askToVolunteer($ana)->status);

        $new = $this->send($ana, self::GREEN)->body['card']['data']['photo'];
        $this->assertSame([null, 'green', 'green'], [$this->colour($ana, $card['data']['photo']), $this->colour($ana, $new), $this->colour($ana, $new, 'large')]);
    }

    /** Whoever deletes it has none, and the card asks for another. */
    public function testDeletingIt(): void
    {
        $this->askForPhoto('opcional');
        $ana = $this->registered('Ana Teste');
        $code = $this->send($ana, self::RED)->body['card']['data']['photo'];
        $card = $this->ask('DELETE', $ana, 'profile/photo', [])->body['card'];
        $this->assertSame([null, null, true, false], [$card['data']['photo'], $card['data']['removed'], $card['is_empty'], $card['fields']['photo']['is_required']]);
        $this->assertNull($this->colour($ana, $code));
        $this->assertSame([], glob("$this->pastaDeFotos/*/*.jpg") ?: [], 'nothing is left in the folder');
    }

    /** A program that asks for none has no such card, and takes no photo. */
    public function testAProgramWithoutPhotos(): void
    {
        $this->askForPhoto(null);
        $ana = $this->newcomer('Ana Teste');
        $this->assertNotContains('photo', array_column($this->get($ana, 'registration')->body['cards'], 'code'));
        $this->assertRefused(404, 'not_found', $this->send($ana, self::RED));
        $this->assertNull($this->record($this->hr(), $this->waiting('Bia Teste'))->body['photo']);
    }

    /**
     * Ana, Bia and Caio signed up; Ana and Bia have a place. Once the result
     * is out those two see each other. Caio, who has none, sees neither, and
     * reads the same as about a photo that does not exist. HR of another
     * program does not see them either, and a visitor has to log in.
     */
    public function testWhoSeesIt(): void
    {
        $this->askForPhoto('opcional');
        [$ana, $bia, $caio] = [$this->signedUp('Ana Teste'), $this->signedUp('Bia Teste'), $this->signedUp('Caio Teste')];
        $code = $this->send($ana, self::RED)->body['card']['data']['photo'];
        foreach ([$ana, $bia] as $chosen) {
            $this->decideInside($chosen, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
        }
        $this->decideInside($caio, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::LISTA_DE_ESPERA);
        $this->assertSame(['red', null, 'red'], [$this->colour($ana, $code), $this->colour($bia, $code), $this->colour($this->hr(), $code)]);

        $this->publicar();
        $this->assertSame(['red', null], [$this->colour($bia, $code), $this->colour($caio, $code)]);
        $this->assertEquals($this->get($caio, 'photo?size=small&code=' . str_repeat('0', 32)), $this->get($caio, "photo?size=small&code=$code"));
        $this->assertNull($this->colour($this->with('volunteer_hr', 'AERO', 'outra'), $code));
        $this->assertRefused(401, 'not_logged_in', $this->get(null, "photo?size=small&code=$code"));
    }

    /**
     * HR removes Ana's photo and says why. She reads it on both of her pages
     * until she sends another. Her approval and her sign-up do not change.
     * A colleague who still has the old photo on the screen removes nothing.
     */
    public function testHrRemovesOne(): void
    {
        $this->askForPhoto('obrigatoria');
        $ana = $this->newcomer('Ana Teste');
        $old = $this->send($ana, self::RED)->body['card']['data']['photo'];
        $this->assertSame(200, $this->askToVolunteer($ana)->status);
        [$hr, $id] = [$this->hr(), $this->registrationOf($ana)];
        $remove = fn(?string $code, string $reason = 'Não dá para ver o rosto.'): Answer => $this->manage($hr, 'registration/remove-photo', ['id' => $id, 'photo' => $code, 'reason' => $reason]);
        $this->assertSame($old, $this->record($hr, $id)->body['photo']['photo']);
        $this->assertSame(['reason'], array_keys($remove($old, ' ')->body['fields']));

        $after = $remove($old);
        $this->assertSame([200, null, 'Não dá para ver o rosto.'], [$after->status, $after->body['photo']['photo'], $after->body['photo']['removed']['reason']]);
        $this->assertNull($this->colour($ana, $old));
        $this->assertSame('em_analise', $this->state($id));
        $this->assertSame('Não dá para ver o rosto.', $this->get($ana)->body['me']['photo_removed']);
        $this->assertSame('Não dá para ver o rosto.', $this->card($ana, 'photo')['data']['removed']['reason']);
        $this->assertRefused(409, 'out_of_date', $remove($old));

        $new = $this->send($ana, self::GREEN)->body['card']['data'];
        $this->assertSame([null, null], [$new['removed'], $this->get($ana)->body['me']['photo_removed']]);
        $this->assertRefused(409, 'out_of_date', $remove($old));
        $this->assertSame('green', $this->colour($hr, $new['photo']));
    }

    /**
     * HR puts a green photo in the place of Ana's red one, and says why. She
     * reads it on both of her pages, beside the new photo, until she sends
     * another. Her registration does not change. A colleague who still has the
     * red one on the screen changes nothing.
     */
    public function testHrChangesOne(): void
    {
        $this->askForPhoto('obrigatoria');
        $ana = $this->newcomer('Ana Teste');
        $old = $this->send($ana, self::RED)->body['card']['data']['photo'];
        $this->assertSame(200, $this->askToVolunteer($ana)->status);
        [$hr, $id] = [$this->hr(), $this->registrationOf($ana)];
        $change = fn(?string $seen, ?string $picture = null, string $reason = 'Estava muito escura.'): Answer => $this->manage($hr, 'registration/change-photo', [
            'id' => $id, 'photo' => $seen, 'picture' => $picture ?? base64_encode(FotoTeste::lisa(300, 300, 'png', self::GREEN)), 'reason' => $reason,
        ]);

        // No reason; and four that are not a picture, or are too small.
        $this->assertSame(['reason'], array_keys($change($old, reason: ' ')->body['fields']));
        foreach (['', 'not base64!', base64_encode('not a picture'), base64_encode(FotoTeste::lisa(255, 255))] as $wrong) {
            $answer = $change($old, $wrong);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame(['picture'], array_keys($answer->body['fields']));
        }
        $this->assertSame('red', $this->colour($ana, $old), 'nothing was changed by these');

        $after = $change($old);
        $this->assertSame(200, $after->status, (string) json_encode($after->body));
        $new = $after->body['photo'];
        $this->assertSame(['Estava muito escura.', null, 'green', null], [$new['changed']['reason'], $new['removed'], $this->colour($ana, $new['photo']), $this->colour($ana, $old)]);
        $this->assertSame('em_analise', $this->state($id));
        $me = $this->get($ana)->body['me'];
        $this->assertSame(['Estava muito escura.', null], [$me['photo_changed'], $me['photo_removed']]);
        $this->assertSame('Estava muito escura.', $this->card($ana, 'photo')['data']['changed']['reason']);

        $this->assertRefused(409, 'out_of_date', $change($old));
        $this->assertSame($new, $this->record($hr, $id)->body['photo'], 'and the page loads the one of now');

        $this->assertNull($this->send($ana, self::RED)->body['card']['data']['changed']);
        $this->assertNull($this->get($ana)->body['me']['photo_changed']);
    }

    /** Bia never sent a photo: HR puts one. Where the program does not ask for photos, HR puts none either. */
    public function testHrGivesAPhotoToSomebodyWithoutOne(): void
    {
        $this->askForPhoto('opcional');
        [$hr, $id] = [$this->hr(), $this->waiting('Bia Teste')];
        $change = fn(): Answer => $this->manage($hr, 'registration/change-photo', ['id' => $id, 'photo' => null, 'picture' => base64_encode(FotoTeste::lisa(300, 300, 'png', self::GREEN)), 'reason' => 'Mandou por WhatsApp.']);
        $this->assertSame('green', $this->colour($hr, $change()->body['photo']['photo']));
        $this->assertRefused(409, 'out_of_date', $change());

        $this->askForPhoto(null);
        $this->assertRefused(404, 'not_found', $change());
    }
}
