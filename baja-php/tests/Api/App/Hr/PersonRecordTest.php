<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Caller;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/** A person's record, and what HR does on it besides deciding. */
#[Group('voluntarios')]
final class PersonRecordTest extends HrApiTestCase
{
    /** Everything that helps to decide is there. The full CPF is not: only that there is one, masked. */
    public function testWhatTheRecordHas(): void
    {
        $id = $this->waiting('Ana Teste', '123123123', ['vinculo-equipe' => 'Fui da Equipe Inventada até 2080.']);
        $person = $this->personOf($id);
        $activity = $this->s->cadastros->salvar('atividade_catalogo', self::PROGRAM, 'zz-projeto', ['nome' => 'Projeto de teste']);
        $this->s->historico->registrar($person, ['atividade_catalogo_id' => $activity, 'certeza' => 'confirmado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        // A tie from the old spreadsheets, which is only history.
        $this->s->ficha->registrarVinculo($person, $this->s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro']), self::PROGRAM, ['equipe' => 'Equipe Inventada'], 'importacao');
        $record = $this->record($this->hr(), $id)->body;
        $this->assertSame('Equipe Inventada', $record['teams'][0]['team']);
        $this->assertSame(['Fui da Equipe Inventada até 2080.', null], [$record['relation']['text'], $record['relation']['result']]);
        $this->assertSame([2098, 'Nacional 2098', 'Projeto de teste'], [$record['history'][0]['year'], $record['history'][0]['event'], $record['history'][0]['activity']]);
        $this->assertSame(['connected', 'ana'], array_values($record['account']));
        $this->assertSame(['state' => 'regular', 'since' => null, 'until' => null, 'has_reason' => false], $record['standing']);
        $this->assertSame('assessor', $record['suggested_rank']['code']);
        $this->assertStringEndsWith(substr(self::cpf('123123123'), -3), $record['cpf_masked']);
        $this->assertStringNotContainsString(self::cpf('123123123'), (string) json_encode($record));
        // What she answered, with the questions as they were asked.
        $this->assertContains('Você tem algum vínculo com alguma equipe de baja', array_column($record['answers'], 'text'));
    }

    /** She typed a CPF that is on somebody else's record. HR sees it, with whom, and she does not. */
    public function testACpfInConflict(): void
    {
        $other = $this->pessoa('Alguém Antiga');
        $this->s->cpf->guardar($other, self::cpf('123123123'), 'importacao');
        $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $other, 'programa_id' => self::PROGRAM, 'estado' => 'aprovado', 'origem' => 'importacao', 'criado_em' => '2099-01-01 00:00:00']);
        $id = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $record = $this->record($hr, $id)->body;
        $this->assertSame(['em_conflito', ['cpf_in_conflict', 'duplicates', 'relation']], [$record['cpf'], $record['to_check']]);
        [$pair] = $record['duplicates']['pairs'];
        $this->assertSame(['Alguém Antiga', ['cpf']], [$pair['name'], $pair['signs']]);
        $refused = $this->manage($hr, 'registration/approve', ['id' => $id, 'seen' => $this->seen($hr, $id), 'rank_id' => $this->rank('assessor'), 'without_cpf' => true]);
        $this->assertRefused(409, 'not_possible_now', $refused);
        $this->assertSame('em_analise', $this->state($id));
    }

    /** The same, but this user may not see the other person: how many there are, and not who. */
    public function testADuplicateThisUserMayNotSee(): void
    {
        $stranger = $this->pessoa('Ana Teste');
        $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $stranger, 'programa_id' => 'AERO', 'estado' => 'aprovado', 'origem' => 'importacao', 'criado_em' => '2099-01-01 00:00:00']);
        $record = $this->record($this->hr(), $this->waiting('Ana Teste'))->body;
        $this->assertSame(['pairs' => [], 'hidden' => 1], $record['duplicates']);
        $this->assertContains('duplicates', $record['to_check']);
    }

    /** Reading a CPF needs the role and a purpose, and it is written down who read it and why. */
    public function testReadingTheCpf(): void
    {
        $id = $this->waiting('Ana Teste');
        $reader = $this->with('volunteer_cpf_reader');
        $this->assertRefused(422, 'invalid_fields', $this->manage($reader, 'registration/read-cpf', ['id' => $id, 'purpose' => '  ']));
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito'));
        $answer = $this->manage($reader, 'registration/read-cpf', ['id' => $id, 'purpose' => 'Emitir o certificado']);
        $this->assertSame(self::cpf('123123123'), $answer->body['cpf']);
        $this->assertSame([['cpf', 'Emitir o certificado', $reader->user?->getUserId()]], array_map('array_values', $this->banco->linhas('SELECT tipo, finalidade, autor_id FROM pessoa_acesso_restrito')));
    }

    /** Reading them is done on the person's page, so it needs both roles. */
    private function sensitiveReader(): Caller
    {
        $this->with('volunteer_manager', name: 'leitora');
        return $this->with('volunteer_sensitive_reader', name: 'leitora');
    }

    /** Why somebody was put under observation is sensitive too. The record says only that there is a reason. */
    public function testReadingWhyTheStandingChanged(): void
    {
        $id = $this->waiting('Ana Teste');
        $this->s->ficha->mudarSituacao($this->personOf($id), self::PROGRAM, 'observacao', '2099-01-05', 'Motivo delicado', null);
        $record = $this->record($this->hr(), $id)->body;
        $this->assertSame(['observacao', '2099-01-05', true], [$record['standing']['state'], $record['standing']['since'], $record['standing']['has_reason']]);
        $this->assertStringNotContainsString('delicado', (string) json_encode($record));
        $reader = $this->sensitiveReader();
        $this->assertSame('Motivo delicado', $this->manage($reader, 'registration/read-standing-reason', ['id' => $id, 'purpose' => 'Reunião do comitê'])->body['reason']);
        $this->assertSame(1, $this->quantas('pessoa_acesso_restrito', "tipo = 'motivo_situacao'"));
        // Somebody nobody ever wrote about.
        $this->assertRefused(403, 'forbidden', $this->manage($reader, 'registration/read-standing-reason', ['id' => $this->waiting('Bia Teste', '222333444'), 'purpose' => 'Reunião']));
    }

    /** HR sees the state inside, which the person does not. The page for HR has to say it is not published. */
    public function testTheSignupsHaveTheInternalState(): void
    {
        $ana = $this->signedUp('Ana Teste');
        $this->decideInside($ana, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
        [$signup] = $this->record($this->hr(), $this->registrationOf($ana))->body['signups'];
        $this->assertSame(['enviada', false, 'selecionado'], [$signup['state'], $signup['has_sensitive_answers'], $signup['parts'][0]['state']]);
        $this->assertStringNotContainsString('selecionado', (string) json_encode($this->get($ana)->body));
        // A sign-up that is not hers, or has nothing sensitive to read.
        $reader = $this->sensitiveReader();
        $this->assertRefused(403, 'forbidden', $this->manage($reader, 'registration/read-answers', ['id' => $this->registrationOf($ana), 'signup' => 999999999, 'purpose' => 'Cozinha']));
    }

    /**
     * Ana shows her driving licence. HR types the CPF printed on it. The
     * check only counts when it is the CPF on her record; what is wrong is
     * said next to the field, and never whose the other number is.
     */
    public function testCheckingTheIdentity(): void
    {
        [$ana, $bia] = [$this->waiting('Ana Teste', '111222333'), $this->waiting('Bia Teste', '222333444')];
        $noCpf = $this->registrationOf($this->registered('Caio Teste'));
        $manager = $this->with('volunteer_manager');
        $check = fn(int $id, string $cpf, string $means = 'presencial') => $this->manage($manager, 'registration/check-identity', ['id' => $id, 'means' => $means, 'cpf' => $cpf]);
        foreach ([[$ana, '123', 'presencial', 'cpf'], [$ana, self::cpf('222333444'), 'presencial', 'cpf'], [$ana, self::cpf('999888777'), 'presencial', 'cpf'], [$noCpf, self::cpf('999888777'), 'presencial', 'cpf'], [$ana, self::cpf('111222333'), 'olhando', 'means']] as [$id, $cpf, $means, $field]) {
            $answer = $check($id, $cpf, $means);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame([$field], array_keys($answer->body['fields']));
            $this->assertStringNotContainsString('Bia', (string) json_encode($answer->body));
        }
        $this->assertNull($this->record($manager, $ana)->body['identity']);
        $this->assertSame(200, $check($ana, self::cpf('111222333'))->status);
        $identity = $this->record($manager, $ana)->body['identity'];
        $this->assertSame(['presencial', '2099-01-10T10:00:00-03:00', $manager->username], [$identity['means'], $identity['at'], $identity['by']]);
        $this->assertNull($this->record($manager, $bia)->body['identity']);
    }

    /**
     * Ana lost the password of her old forum account and made another one.
     * HR takes the old account off her record and puts the new one there. The
     * page first shows which account it found, so that nobody connects the
     * wrong one, and never its e-mail.
     */
    public function testChangingTheForumAccount(): void
    {
        $id = $this->waiting('Ana Teste');
        $this->account('ana.nova', 'ana.nova@exemplo.invalid');
        $this->waiting('Bia Teste', '222333444');
        $hr = $this->hr();
        $call = fn(string $path, array $body) => $this->manage($hr, "registration/$path", ['id' => $id] + $body);

        $found = $call('find-account', ['username' => 'ana.nova'])->body;
        $this->assertSame(['username' => 'ana.nova', 'created_on' => '2099-01-02', 'has_known_email' => false, 'is_taken' => false], $found);
        $this->assertTrue($call('find-account', ['username' => 'bia'])->body['is_taken']);
        $this->assertTrue($call('find-account', ['username' => 'ana'])->body['has_known_email']);
        $this->assertRefused(422, 'invalid_fields', $call('find-account', ['username' => 'ninguem']));

        $this->assertRefused(409, 'account_in_use', $call('connect-account', ['username' => 'ana.nova', 'reason' => 'Perdeu a senha']));
        $this->assertRefused(422, 'invalid_fields', $call('disconnect-account', ['reason' => '']));
        $this->assertSame(200, $call('disconnect-account', ['reason' => 'Perdeu a senha'])->status);
        $this->assertSame('none', $this->record($hr, $id)->body['account']['state']);
        $this->assertRefused(409, 'account_in_use', $call('connect-account', ['username' => 'bia', 'reason' => 'Engano']));
        $this->assertSame('ana.nova', $call('connect-account', ['username' => 'ana.nova', 'reason' => 'Perdeu a senha'])->body['username']);
        $this->assertSame(['connected', 'ana.nova'], array_values($this->record($hr, $id)->body['account']));
        // No forum account ever becomes a row of the judge area.
        $this->assertSame(0, $this->quantas('user', "username LIKE 'ana%'"));
    }
}
