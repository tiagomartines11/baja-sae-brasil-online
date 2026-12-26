<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

/**
 * "Meus dados": what the person reads about themselves, and the two things
 * they can change right there.
 */
final class MyDataTest extends VolunteerApiTestCase
{
    /** What she wrote in the registration is what she reads, with the CPF masked. */
    public function testThePersonReadsWhatWeHave(): void
    {
        $bia = $this->newcomer('Bia Teste');
        $cpf = self::cpf('123456780');
        $this->sendForm($bia, 'registration', self::doCadastro(['nome' => 'Bia Teste', 'tem-cpf' => true, 'cpf' => $cpf, 'vinculo-equipe' => 'Fui da Equipe Inventada.']));

        $person = (int) $this->s->pessoas->porConta($bia->forumUserId);
        $this->s->ficha->registrarVinculo($person, $this->s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro']), 'ZZEXEMPLO', ['equipe' => 'Equipe Inventada'], 'importacao');
        $data = $this->get($bia, 'my-data')->body;
        $this->assertSame('Fui da Equipe Inventada.', $data['team_relation']);
        $this->assertSame(['Bia Teste', '11 91111-1111'], [$data['name'], $data['phone']]);
        $this->assertSame([['email' => 'bia@exemplo.invalid', 'is_main' => true]], $data['emails']);
        $this->assertSame(['level' => 'graduacao', 'course' => null, 'school' => null, 'year' => 2090, 'finished' => true], $data['education'][0]);
        $this->assertSame('Equipe Inventada', $data['teams'][0]['team']);
        $this->assertFalse($data['identity_checked']);
        $this->assertNotNull($data['cpf']);
        $this->assertStringNotContainsString($cpf, (string) json_encode($data));
    }

    /** She stops the invitations and changes her mind. */
    public function testStoppingAndResumingInvitations(): void
    {
        $bia = $this->registered('Bia Teste');
        $this->assertTrue($this->get($bia, 'my-data')->body['receives_invitations']);
        foreach ([false, true] as $receive) {
            $this->assertSame(200, $this->ask('PUT', $bia, 'my-data/invitations', ['receive' => $receive])->status);
            $this->assertSame($receive, $this->get($bia, 'my-data')->body['receives_invitations']);
        }
        $this->assertRefused(422, 'invalid_fields', $this->ask('PUT', $bia, 'my-data/invitations', ['receive' => 'sim']));
    }

    /** The diet she asked us to keep is shown to her, and gone after "Apagar". Ana's stays. */
    public function testDeletingTheKeptDiet(): void
    {
        $this->con->exec("INSERT INTO voluntario_retencao (tipo, dias, atualizado_em) VALUES ('sigilosas_guardadas', 730, '2099-01-01 00:00:00')");
        [$ana, $bia] = [$this->registered('Ana Teste'), $this->registered('Bia Teste')];
        $item = $this->s->formularios->montar($this->s->formularios->versaoAtual($this->s->formularios->id('ZZEXEMPLO', 'alimentacao')));
        $questions = \Baja\Voluntario\Formulario\Formularios::perguntas($item);
        foreach ([$ana, $bia] as $person) {
            $this->s->guardadas->trocar((int) $this->s->pessoas->porConta($person->forumUserId), 'ZZEXEMPLO', $questions, ['restricao' => [['codigo' => 'vegana', 'rotulo' => 'Vegana']]], true);
        }
        $kept = $this->get($bia, 'my-data')->body['kept_answers'];
        $this->assertSame([['Você tem alguma restrição alimentar?', 'Vegana']], array_map(static fn(array $k) => [$k['question'], $k['answer']], $kept));

        $this->assertSame(200, $this->ask('DELETE', $bia, 'my-data/kept-answers', [])->status);
        $this->assertSame([], $this->get($bia, 'my-data')->body['kept_answers']);
        $this->assertCount(1, $this->get($ana, 'my-data')->body['kept_answers']);
    }
}
