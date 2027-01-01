<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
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
        $id = $this->waiting('Ana Teste', '123123123', ['teams' => 'Fui da Equipe Inventada até 2080.']);
        $person = $this->personOf($id);
        $activity = $this->s->cadastros->salvar('atividade_catalogo', self::PROGRAM, 'zz-projeto', ['nome' => 'Projeto de teste'], null);
        $this->s->historico->registrar($person, ['atividade_catalogo_id' => $activity, 'certeza' => 'confirmado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        // A tie from the old spreadsheets, which is only history.
        $this->s->ficha->registrarVinculo($person, $this->s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro'], null), self::PROGRAM, ['equipe' => 'Equipe Inventada'], 'importacao');
        $this->assertNull($this->record($this->hr(), $id)->body['other_areas']);
        $this->s->pessoas->definir($person, ['outras_areas' => 'Solda, robótica']);
        $record = $this->record($this->hr(), $id)->body;
        $this->assertSame([[], 'Solda, robótica'], [$record['areas'], $record['other_areas']], 'What she wrote is apart from the list.');
        $this->assertSame('Equipe Inventada', $record['teams'][0]['team']);
        $this->assertSame(['Fui da Equipe Inventada até 2080.', null], [$record['relation']['text'], $record['relation']['result']]);
        $this->assertSame([2098, 'Nacional 2098', 'Projeto de teste'], [$record['history'][0]['year'], $record['history'][0]['event'], $record['history'][0]['activity']]);
        $this->assertSame(['connected', 'ana'], array_values($record['account']));
        $this->assertSame(['state' => 'regular', 'since' => null, 'until' => null, 'has_reason' => false], $record['standing']);
        $this->assertSame('assessor', $record['suggested_rank']['code']);
        $this->assertStringEndsWith(substr(self::cpf('123123123'), -3), $record['cpf_masked']);
        $this->assertStringNotContainsString(self::cpf('123123123'), (string) json_encode($record));
        $this->assertSame('(11) 91111-1111', $record['phone']);
    }

    /** She typed a CPF that HR checked with somebody else. HR sees it, with whom, and she does not. */
    public function testACpfInConflict(): void
    {
        $other = $this->pessoa('Alguém Antiga');
        $this->s->cpf->guardar($other, self::cpf('123123123'), 'importacao');
        $this->s->cpf->conferirIdentidade($other, 'gov.br', $this->user('rh'));
        $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $other, 'programa_id' => self::PROGRAM, 'estado' => 'aprovado', 'origem' => 'importacao', 'criado_em' => '2099-01-01 00:00:00']);
        $id = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $record = $this->record($hr, $id)->body;
        $this->assertSame(['em_conflito', ['cpf_in_conflict', 'duplicates']], [$record['cpf'], $record['to_check']]);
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
     * Ana and Bia said at the sign-up what they cannot eat, and Ana gets a
     * place. Only hers can be read, and only once the result is out. Before
     * she confirms it for the event the page says so; after it, the answer is
     * read from where she confirmed it. Each reading is written down.
     */
    public function testWhatSomebodyWithAPlaceCannotEat(): void
    {
        $data = self::exemplo('inscricao.json');
        $forms = array_column($data['formularios'], null, 'codigo');
        $forms['inscricao']['secoes'][] = $forms['alimentacao']['secoes'][0]; // The same questions, with the same codes.
        $this->carregar(['formularios' => array_values($forms)] + $data);
        [$ana, $bia] = [$this->registered('Ana Teste'), $this->registered('Bia Teste')];
        $gluten = ['restricao' => ['valor' => ['gluten'], 'consentimento' => true]];
        foreach ([$ana, $bia] as $caller) {
            $this->assertSame(200, $this->sendForm($caller, 'signup?event=' . self::EVENT, $gluten + self::respostas())->status);
        }
        $candidacy = $this->decideInside($ana, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
        $this->decideInside($bia, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::LISTA_DE_ESPERA);
        [$hr, $reader] = [$this->hr(), $this->sensitiveReader()];
        $read = function (Caller $volunteer) use ($hr, $reader): Answer {
            $id = $this->registrationOf($volunteer);
            // Who may not read the answers is not even told that there are some: whoever has no restriction has none.
            $this->assertFalse($this->record($hr, $id)->body['signups'][0]['has_sensitive_answers']);
            [$signup] = $this->record($reader, $id)->body['signups'];
            $answer = $this->manage($reader, 'registration/read-answers', ['id' => $id, 'signup' => $signup['id'], 'purpose' => 'Cozinha']);
            $this->assertSame($signup['has_sensitive_answers'], $answer->status === 200, 'The page shows the button only when there is something to read.');
            return $answer;
        };
        $this->assertRefused(403, 'forbidden', $read($ana));

        $this->publicar();
        [$first] = $read($ana)->body['answers'];
        $this->assertStringContainsStringIgnoringCase('glúten', (string) $first['answer']);
        $this->assertFalse($first['is_confirmed']);
        $this->assertRefused(403, 'forbidden', $read($bia));

        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $candidacy, $this->s->itens->formulario($item, $candidacy)['versao_id'], $gluten);
        $this->assertSame([$first['answer'], true], array_values(array_slice($read($ana)->body['answers'][0], 1)));
        $this->assertSame(2, $this->quantas('pessoa_acesso_restrito', "tipo = 'resposta_sigilosa'"));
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
     * Ana and Bia typed the same CPF. Bia is approved all the same: that does
     * not wait. The page tells HR, in both records, that somebody else typed
     * it. Then Ana shows her document: the number is hers, Bia's record has
     * none, and Bia's profile asks for hers again.
     */
    public function testTheSameCpfTypedByTwo(): void
    {
        [$ana, $bia] = [$this->waiting('Ana Teste', '111222333'), $this->waiting('Bia Teste', '111222333')];
        $hr = $this->hr();
        foreach ([$ana, $bia] as $id) {
            $record = $this->record($hr, $id)->body;
            $this->assertSame(['informado', true], [$record['cpf'], $record['cpf_typed_by_others']]);
        }
        $this->assertSame(200, $this->manage($hr, 'registration/approve', ['id' => $bia, 'seen' => $this->seen($hr, $bia), 'rank_id' => $this->rank('assessor'), 'without_cpf' => false])->status);

        $checked = $this->manage($hr, 'registration/check-identity', ['id' => $ana, 'means' => 'gov.br', 'cpf' => self::cpf('111222333')]);
        $this->assertSame(1, $checked->body['others_asked_again']);
        $after = $this->record($hr, $ana)->body;
        $this->assertSame(['informado', false, 'gov.br'], [$after['cpf'], $after['cpf_typed_by_others'], $after['identity']['means']]);
        $after = $this->record($hr, $bia)->body;
        $this->assertSame(['de_novo', null, 'aprovado'], [$after['cpf'], $after['cpf_masked'], $after['state']]);
    }

    /**
     * Ana's record has an address she does not use any more, and no forum
     * account. HR writes the new one, and the page shows it. HR itself
     * connects no account: Ana does, with the link. While she has one, the
     * address is the forum's, and it is refused.
     */
    public function testCorrectingAnOldAddress(): void
    {
        $id = $this->waiting('Ana Teste');
        $hr = $this->hr();
        $call = fn(array $body) => $this->manage($hr, 'registration/correct-email', ['id' => $id] + $body);
        $this->assertRefused(409, 'not_possible_now', $call(['email' => 'nova@exemplo.invalid', 'reason' => 'Não usa mais']));

        $this->banco->executar('UPDATE pessoa SET forum_user_id = NULL WHERE pessoa_id = ?', [$this->personOf($id)]);
        $this->assertSame(['email'], array_keys($call(['email' => 'nova@', 'reason' => 'Não usa mais'])->body['fields']));
        $this->assertSame(['reason'], array_keys($call(['email' => 'nova@exemplo.invalid', 'reason' => ' '])->body['fields']));
        $this->assertSame(['corrected' => true], $call(['email' => 'nova@exemplo.invalid', 'reason' => 'Não usa mais'])->body);
        $this->assertSame('nova@exemplo.invalid', $this->record($hr, $id)->body['emails'][0]);

        $this->assertSame('none', $this->record($hr, $id)->body['account']['state']);
    }

    /**
     * Ana's phone, from an old spreadsheet, was never right, and nobody
     * confirmed her courses. HR reads what is wrong and what is missing, with
     * the same words she does, and finds her with the filter.
     */
    public function testWhatIsMissingOrWrongInTheProfile(): void
    {
        $id = $this->waiting('Ana Teste', change: ['motivation' => 'Quero ajudar as equipes.']);
        $this->waiting('Bia Teste', '222333444');
        $hr = $this->hr();
        $this->assertSame([[], [], 'Quero ajudar as equipes.'], [$this->record($hr, $id)->body['missing'], $this->record($hr, $id)->body['wrong'], $this->record($hr, $id)->body['motivation']]);
        $this->assertSame([], $this->listed($hr, ['attention' => 'phone']));

        $this->banco->executar("UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = ?", [$this->personOf($id)]);
        $this->banco->executar('UPDATE pessoa_formacao SET confirmada_em = NULL WHERE pessoa_id = ?', [$this->personOf($id)]);
        $record = $this->record($hr, $id)->body;
        $this->assertContains('contact.phone', array_column($record['wrong'], 'field'));
        $this->assertSame(['phone' => 'wrong', 'items' => 'confirm'], array_intersect_key(array_column($record['missing'], 'reason', 'field'), ['phone' => 0, 'items' => 0]));
        $this->assertSame(['Ana Teste'], array_column($this->listed($hr, ['attention' => 'phone']), 'name'));
        $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'registrations', ['filters' => ['attention' => 'cpf'], 'page' => 1]));
    }

    /**
     * HR checked Ana's document, and then she changed her name. The check
     * stays until HR looks at the two names. She changes it once more while
     * HR has the page open: HR has to look again. Then HR asks for a new check.
     */
    public function testANameThatChangedAfterTheIdentityWasChecked(): void
    {
        $id = $this->waiting('Ana Teste');
        $ana = new Caller($this->s->pessoas->contaForum($this->personOf($id)), 'ana', null);
        $hr = $this->hr();
        $this->manage($hr, 'registration/check-identity', ['id' => $id, 'means' => 'gov.br', 'cpf' => self::cpf('123123123')]);
        $decide = fn(string $name, bool $keeps) => $this->manage($hr, 'registration/check-name', ['id' => $id, 'name' => $name, 'keeps_check' => $keeps]);
        $this->assertRefused(409, 'not_possible_now', $decide('Ana Teste', true));

        $this->saveCard($ana, 'identity', ['name' => 'Ana Teste da Silva']);
        $record = $this->record($hr, $id)->body;
        $this->assertSame(['Ana Teste', 'Ana Teste da Silva', true], [$record['name_change']['before'], $record['name_change']['after'], $record['identity_checked']]);
        $this->assertContains('name_changed', $record['to_check']);
        $this->assertSame([$id], array_column($this->listed($hr, ['attention' => 'name']), 'id'));

        $this->saveCard($ana, 'identity', ['name' => 'Ana da Silva']);
        $this->assertRefused(409, 'out_of_date', $decide('Ana Teste da Silva', true));
        $this->assertTrue($this->record($hr, $id)->body['identity_checked']);
        $this->assertSame(200, $decide('Ana da Silva', false)->status);
        $record = $this->record($hr, $id)->body;
        $this->assertSame([null, false], [$record['name_change'], $record['identity_checked']]);
    }

    /** Ana says that something we recorded is wrong. HR checks, and it is right: she reads that somebody looked. */
    public function testAMistakePointedOutInTheHistory(): void
    {
        [$id, $bia] = [$this->waiting('Ana Teste'), $this->waiting('Bia Teste', '222333444')];
        $person = $this->personOf($id);
        $ana = new Caller($this->s->pessoas->contaForum($person), 'ana', null);
        $fact = $this->s->historico->registrar($person, ['atividade_catalogo_id' => $this->s->cadastros->idDoCodigo('atividade_catalogo', self::PROGRAM, 'projeto'), 'certeza' => 'confirmado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        $this->assertSame(200, $this->ask('POST', $ana, 'profile/history/mistake', ['id' => $fact, 'text' => 'Fui em outra atividade.'])->status);

        $hr = $this->with('volunteer_manager');
        [$line] = $this->listed($hr, ['attention' => 'history']);
        $this->assertSame([$id, 1], [$line['id'], $line['mistakes']]);
        $mistake = $this->record($hr, $id)->body['history'][0]['mistake'];
        $this->assertSame('Fui em outra atividade.', $mistake['text']);
        $this->assertRefused(409, 'out_of_date', $this->manage($hr, 'registration/mistake-is-right', ['id' => $bia, 'mistake' => $mistake['id']]));
        $this->assertSame(200, $this->manage($hr, 'registration/mistake-is-right', ['id' => $id, 'mistake' => $mistake['id']])->status);
        $this->assertRefused(409, 'out_of_date', $this->manage($hr, 'registration/mistake-is-right', ['id' => $id, 'mistake' => $mistake['id']]));
        $this->assertNull($this->record($hr, $id)->body['history'][0]['mistake']);
        $seen = $this->card($ana, 'history')['data']['facts'][0];
        $this->assertSame([false, true], [$seen['is_disputed'], $seen['is_settled']]);
    }

    /**
     * Ana says that she was not in "Projeto" that year, but in the finals. HR
     * corrects only the activity, and says why. The rest of the line stays,
     * her warning is answered, and she reads the right thing.
     *
     * A colleague still has the old line on the screen: told, and nothing changes.
     */
    public function testHrCorrectsALineOfTheHistory(): void
    {
        [$id, $bia] = [$this->waiting('Ana Teste'), $this->waiting('Bia Teste', '222333444')];
        $person = $this->personOf($id);
        $activity = fn(string $code): int => (int) $this->s->cadastros->idDoCodigo('atividade_catalogo', self::PROGRAM, $code);
        $fact = $this->s->historico->registrar($person, ['atividade_catalogo_id' => $activity('projeto'), 'certeza' => 'alocado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        $ana = new Caller($this->s->pessoas->contaForum($person), 'ana', null);
        $this->ask('POST', $ana, 'profile/history/mistake', ['id' => $fact, 'text' => 'Fui na final.']);

        $hr = $this->with('volunteer_manager');
        $options = $this->get($hr, 'manage/volunteers/history-options?prog=' . self::PROGRAM)->body;
        $this->assertContains($activity('final'), array_column($options['activities'], 'id'));
        $this->assertContains(['code' => 'confirmado', 'label' => 'Registrado no evento'], $options['certainties']);

        $correct = fn(int $registration, array $change, string $reason = 'Conferido na escala.'): Answer => $this->manage($hr, 'registration/correct-history', ['id' => $registration, 'fact' => $fact, 'change' => $change, 'reason' => $reason]);
        $change = ['activity' => $activity('final')];
        foreach ([[$change, ' ', 'reason'], [['activity' => 999999999], 'x', 'activity'], [['day' => '2098-02-31'], 'x', 'day'], [['event' => null, 'event_text' => 'Nacional', 'year' => 1800], 'x', 'year'], [['made_up' => 1], 'x', 'change']] as [$wrong, $reason, $field]) {
            $answer = $correct($id, $wrong, $reason);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame([$field], array_keys($answer->body['fields']));
        }
        $this->assertRefused(409, 'out_of_date', $correct($bia, $change));

        $this->assertSame(200, $correct($id, $change)->status);
        [$line] = $this->record($hr, $id)->body['history'];
        $this->assertSame([$activity('final'), 'Nacional 2098', 2098, 'alocado', null], [$line['activity_id'], $line['event'], $line['year'], $line['certainty'], $line['mistake']]);
        $this->assertSame($activity('final'), $this->card($ana, 'history')['data']['facts'][0]['activity_id']);
        $this->assertRefused(409, 'out_of_date', $correct($id, $change));
    }

    /** What never happened goes away. What Ana wrote herself is hers: HR cannot touch it, not even that way. */
    public function testHrTakesALineAwayAndNeverOneOfTheirs(): void
    {
        $id = $this->waiting('Ana Teste');
        $person = $this->personOf($id);
        $ours = $this->s->historico->registrar($person, ['atividade_catalogo_id' => $this->s->cadastros->idDoCodigo('atividade_catalogo', self::PROGRAM, 'projeto'), 'certeza' => 'alocado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        $hers = $this->s->historicoProprio->adicionar($person, self::PROGRAM, ['evento_texto' => 'Regional', 'ano' => 2097, 'atividades' => [$this->s->cadastros->idDoCodigo('atividade_catalogo', self::PROGRAM, 'final')]])[0];
        $hr = $this->with('volunteer_manager');
        $annul = fn(int $fact): Answer => $this->manage($hr, 'registration/annul-history', ['id' => $id, 'fact' => $fact, 'reason' => 'Não esteve lá.']);
        $this->assertSame(200, $annul($ours)->status);
        $this->assertRefused(409, 'out_of_date', $annul($ours));
        $this->assertRefused(409, 'not_possible_now', $annul($hers));
        $this->assertSame([$hers], array_column($this->record($hr, $id)->body['history'], 'id'));
    }
}
