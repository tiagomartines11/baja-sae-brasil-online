<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Pessoa\Gravacao;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\VoluntarioDbTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * People, what hangs from them, and who may see them (BAJAAPP-119).
 * CPFs have a test of their own, CofreCpfTest.
 */
#[Group('voluntarios')]
final class PessoasTest extends VoluntarioDbTestCase
{
    /** Creating a person never creates a login: a row in `user` would let them into the judge area. */
    public function testAPersonIsNotALogin(): void
    {
        $antes = $this->quantas('user');
        $this->pessoa('Ana Teste');
        $this->assertSame($antes, $this->quantas('user'));
    }

    /**
     * Ana corrected her phone in the system. An old spreadsheet, imported
     * later, has the old phone and an employer we did not know. The employer
     * is filled in; the phone stays as she left it, and is reported.
     */
    public function testCompletingNeverReplaces(): void
    {
        $ana = $this->s->pessoas->criar(['nome' => 'Ana Teste', 'telefone' => '11 1111-1111'], 'manual');
        $this->assertSame(
            ['preenchidos' => ['empresa'], 'diferentes' => ['telefone']],
            $this->s->pessoas->completar($ana, ['nome' => 'ANA TESTE', 'telefone' => '22 2222-2222', 'empresa' => 'Empresa Inventada', 'apelido' => ''])
        );
        $this->assertSame('11 1111-1111', $this->banco->valor('SELECT telefone FROM pessoa WHERE pessoa_id = ?', [$ana]));
    }

    /** E-mails are compared in lower case. A couple may share one: both are found, and it is for a person to tell them apart. */
    public function testFindingByEmail(): void
    {
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        $this->assertTrue($this->s->pessoas->adicionarEmail($ana, ' Casal@Exemplo.INVALID '));
        $this->assertFalse($this->s->pessoas->adicionarEmail($ana, 'casal@exemplo.invalid'));
        $this->s->pessoas->adicionarEmail($bia, 'casal@exemplo.invalid');
        $this->assertSame([$ana, $bia], $this->s->pessoas->porEmail('CASAL@exemplo.invalid'));
        $this->assertSame([], $this->s->pessoas->porEmail('isto não é um e-mail'));
    }

    /**
     * jose@ and josé@ are two different mailboxes, and so are exemplo and
     * exémplo as domains. Many databases say "equal" when only an accent
     * differs. Here an equal address connects a forum account to a person, so
     * whoever registers josé@ would take over the record of jose@. The rows
     * go straight into the table because the class accepts no address with an
     * accent today: the comparison must be exact even if that changes.
     */
    public function testAnAccentMakesAnotherAddress(): void
    {
        $enderecos = ['jose@exemplo.invalid', 'josé@exemplo.invalid', 'jose@exémplo.invalid'];
        foreach ($enderecos as $i => $endereco) {
            $ids[$i] = $this->pessoa("Pessoa $i");
            $this->banco->inserir('pessoa_email', ['pessoa_id' => $ids[$i], 'email' => $endereco, 'principal' => 1, 'criado_em' => self::NOW]);
        }
        foreach ($enderecos as $i => $endereco) {
            $this->assertEquals([$ids[$i]], $this->banco->coluna('SELECT pessoa_id FROM pessoa_email WHERE email = ? AND criado_em = ?', [$endereco, self::NOW]), $endereco);
        }
        $this->assertSame([$ids[0]], $this->s->pessoas->porEmail('JOSE@exemplo.invalid'));
        // The same person may have both: they are two addresses.
        $this->banco->inserir('pessoa_email', ['pessoa_id' => $ids[0], 'email' => $enderecos[1], 'principal' => 0, 'criado_em' => self::NOW]);
        $this->assertSame(2, $this->quantas('pessoa_email', "pessoa_id = $ids[0]"));
    }

    /** When MySQL refuses a row, it quotes the value. That must not reach an error message, which ends up in logs. */
    public function testADatabaseErrorDoesNotQuoteTheData(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $inserir = fn() => $this->banco->inserir('pessoa_email', ['pessoa_id' => $ana, 'email' => 'segredo@exemplo.invalid', 'principal' => 1, 'criado_em' => self::NOW]);
        $inserir();
        $recusa = $this->recusa(Recusado::BANCO, $inserir);
        $this->assertStringNotContainsString('segredo', (string) $recusa);
        $this->assertStringContainsString('pessoa_email', $recusa->getMessage());
        $this->assertNull($recusa->getPrevious());
    }

    /**
     * Bia was registered twice, and the second record was joined to the
     * first. Looking for either one gives the surviving record.
     */
    public function testAMergedRecordLeadsToTheSurvivingOne(): void
    {
        [$certa, $repetida] = [$this->pessoa('Bia Teste'), $this->pessoa('Bia Teste')];
        $this->s->pessoas->adicionarEmail($repetida, 'bia@exemplo.invalid');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$certa, $repetida]);
        $this->assertSame([$certa], $this->s->pessoas->porEmail('bia@exemplo.invalid'));
        $this->assertSame([$certa], $this->s->pessoas->comNome('bia téste'));
        $this->assertSame([$certa, $repetida], $this->s->pessoas->registros($repetida));
    }

    /**
     * Standing through the year, in BAJA:
     *
     *     before 1 Feb          nobody wrote anything: regular
     *     1 Feb to 31 Mar       suspended, with an end date
     *     from 1 April          the suspension expired: regular again
     *
     * It also holds in BAJA_SU, which is under BAJA, and not in AERO.
     */
    public function testStandingHasDatesAndAReason(): void
    {
        $f = $this->s->ficha;
        $ana = $this->pessoa('Ana Teste');
        $f->mudarSituacao($ana, 'BAJA', 'suspenso', '2099-02-01', 'Motivo inventado', null, '2099-03-31');
        $this->assertSame(['regular', 'suspenso', 'suspenso', 'regular'], array_map(fn($dia) => $f->situacaoEm($ana, 'BAJA', $dia), ['2099-01-31', '2099-02-01', '2099-03-31', '2099-04-01']));
        $this->assertSame('suspenso', $f->situacaoEm($ana, 'BAJA_SU', '2099-03-01'));
        $this->assertSame('regular', $f->situacaoEm($ana, 'AERO', '2099-03-01'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $f->mudarSituacao($ana, 'BAJA', 'suspenso', '2099-02-01', '', null));
    }

    /** The reason of a standing is sensitive: only who has that permission in that program reads it, and it is written down. */
    public function testWhoReadsTheReasonOfAStanding(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $this->s->ficha->mudarSituacao($ana, 'BAJA', 'observacao', '2099-02-01', 'Motivo inventado', null);
        $id = (int) $this->banco->valor('SELECT situacao_id FROM pessoa_situacao WHERE pessoa_id = ?', [$ana]);
        foreach ([['gestora', 'volunteer_manager', 'BAJA'], ['cpf', 'volunteer_cpf_reader', 'BAJA'], ['aero', 'volunteer_sensitive_reader', 'AERO']] as [$nome, $papel, $programa]) {
            $leitor = $this->usuarioCom($nome, $papel, ScopeNode::programa($programa));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ficha->lerMotivoDaSituacao($id, $leitor, 'análise'));
        }
        $leitora = $this->usuarioCom('sensivel', 'volunteer_sensitive_reader', ScopeNode::programa('BAJA'));
        $this->assertSame('Motivo inventado', $this->s->ficha->lerMotivoDaSituacao($id, $leitora, 'análise'));
        $this->assertSame(1, $this->quantas('pessoa_acesso_restrito', "pessoa_id = $ana AND tipo = 'motivo_situacao'"));
    }

    /** Ana was promoted: the rank of a day is the newest that had started. The first rank to suggest depends on having graduated, and is the program's setting. */
    public function testRanks(): void
    {
        $cargo = fn(string $codigo, ?string $para) => $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', $codigo, ['nome' => $codigo, 'inicial_para' => $para], null);
        [$comissario, $assessor, $juiz] = [$cargo('comissario', 'estudante'), $cargo('assessor', 'formado'), $cargo('juiz', null)];
        $f = $this->s->ficha;
        $ana = $this->pessoa('Ana Teste');
        $this->assertNull($f->cargoEm($ana, 'ZZEXEMPLO', '2099-01-01'));
        $this->assertSame(Gravacao::NOVO, $f->darCargo($ana, $assessor, '2098-01-01', 'Entrada', null));
        $this->assertSame(Gravacao::NOVO, $f->darCargo($ana, $juiz, '2099-01-01', 'Promoção', null));
        $this->assertSame(Gravacao::IGUAL, $f->darCargo($ana, $juiz, '2099-01-01', 'De novo', null), 'The same thing twice is one row.');
        $this->assertSame(['assessor', 'juiz'], [$f->cargoEm($ana, 'ZZEXEMPLO', '2098-12-31')['codigo'], $f->cargoEm($ana, 'ZZEXEMPLO', '2099-01-01')['codigo']]);
        $this->assertSame([$assessor, $comissario, null], [$f->cargoSugerido('ZZEXEMPLO', true), $f->cargoSugerido('ZZEXEMPLO', false), $f->cargoSugerido('AERO', true)]);
    }

    /** A credential counts from its first day to its last, both included. */
    public function testACredentialHasDates(): void
    {
        $local = $this->s->cadastros->salvar('tipo_credencial', 'BAJA', 'zz-local', ['nome' => 'Equipe local'], null);
        $ana = $this->pessoa('Ana Teste');
        $this->s->ficha->darCredencial($ana, $local, '2099-01-01', '2099-01-31', null);
        $this->assertSame([false, true, true, false], array_map(fn($dia) => $this->s->ficha->temCredencialEm($ana, $local, $dia), ['2098-12-31', '2099-01-01', '2099-01-31', '2099-02-01']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->ficha->darCredencial($ana, $local, '2099-02-01', '2099-01-01', null));
    }

    /**
     * WHO SEES ANA, who signed up for a round of the event 96SU (program
     * BAJA_SU, under BAJA)? Every answer comes from a tie:
     *
     *   manager of BAJA_SU, of BAJA (above it), or of the event 96SU   yes
     *   manager of AERO, or of the event 96BR                          no
     *   a judge, or nobody                                             no
     *
     * And Bia, just created, with no tie to any program: only the platform
     * admin, who holds the permission everywhere.
     */
    public function testWhoSeesAPerson(): void
    {
        $campanha = $this->s->rodadas->salvarCampanha('BAJA_SU', 'zz-sul', 'Sul', null, null, null);
        $rodada = $this->s->rodadas->salvarRodada($campanha, 'presencial', ['nome' => 'Sul', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12'], null);
        $this->s->rodadas->gravarEvento($rodada, '96SU');
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        $this->s->candidaturas->importar($ana, $rodada, \Baja\Voluntario\EstadoCandidatura::INSCRITO, null);

        $ve = fn(?\Baja\Model\User $u, int $pessoa) => $this->s->acesso->pode($u, Permission::VOLUNTARIO_MANAGE, $pessoa);
        $casos = [
            ['sul', 'volunteer_manager', ScopeNode::programa('BAJA_SU'), true, false],
            ['baja', 'program_manager', ScopeNode::programa('BAJA'), true, false],
            ['eventosul', 'volunteer_manager', ScopeNode::evento('96SU'), true, false],
            ['aero', 'volunteer_manager', ScopeNode::programa('AERO'), false, false],
            ['eventobr', 'volunteer_manager', ScopeNode::evento('96BR'), false, false],
            ['juiz', 'judge', ScopeNode::prova('96SU', 'ZZA'), false, false],
            ['chefe', 'event_manager', ScopeNode::evento('96SU'), false, false],
            ['admin', 'platform_admin', ScopeNode::platform(), true, true],
        ];
        foreach ($casos as [$nome, $papel, $onde, $veAna, $veBia]) {
            $usuario = $this->usuarioCom($nome, $papel, $onde);
            $this->assertSame([$veAna, $veBia], [$ve($usuario, $ana), $ve($usuario, $bia)], $nome);
        }
        $this->assertFalse($ve(null, $ana));
    }

    /**
     * HR gave Ana the wrong rank and corrects it with the same start date:
     * the last decision counts. An old spreadsheet imported afterwards, with
     * the wrong rank, does not win over it, and says there is a difference.
     */
    public function testTheLastDecisionAboutARankCounts(): void
    {
        [$assessor, $juiz] = array_map(fn($c) => $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', $c, ['nome' => $c], null), ['assessor', 'juiz']);
        $f = $this->s->ficha;
        $ana = $this->pessoa('Ana Teste');
        foreach ([$assessor, $juiz, $assessor] as $cargo) {
            $f->darCargo($ana, $cargo, '2099-01-01', 'motivo', null);
        }
        $this->assertSame(Gravacao::DIFERENTE, $f->importarCargo($ana, $juiz, '2099-01-01', 'Importação', null));
        $this->assertSame('assessor', $f->cargoEm($ana, 'ZZEXEMPLO', '2099-06-01')['codigo']);
        $f->darCargo($ana, $assessor, '2099-01-01', 'motivo', null, '2099-03-31');
        $this->assertSame(Gravacao::NOVO, $f->darCargo($ana, $assessor, '2099-04-01', 'motivo', null));
    }

    /**
     * Ana's seat was written with no end. Later we learn when it ended:
     * writing it again fills the end in, on the same row. A third, different
     * end does not replace it, and is not silently lost: the answer says so.
     */
    public function testAnEndLearnedLaterIsFilledIn(): void
    {
        $comite = $this->s->cadastros->salvar('comite', 'BAJA', 'zz-nacional', ['nome' => 'Nacional', 'abrangencia' => 'nacional'], null);
        $membro = $this->s->cadastros->salvar('comite_funcao', null, 'zz-membro', ['nome' => 'Membro'], null);
        $ana = $this->pessoa('Ana Teste');
        $dar = fn(?string $fim) => $this->s->ficha->darAssento($ana, $comite, $membro, '2098-01-01', $fim, null);
        $this->assertSame([Gravacao::NOVO, Gravacao::IGUAL, Gravacao::COMPLETADO, Gravacao::IGUAL, Gravacao::DIFERENTE], array_map($dar, [null, null, '2098-12-31', '2098-12-31', '2099-12-31']));
        $this->assertSame(['2098-12-31'], $this->banco->coluna('SELECT fim FROM pessoa_comite WHERE pessoa_id = ?', [$ana]));
    }

    /** The first rank of a graduate was Juiz and becomes Assessor. The setting moves, there is never two of it, and an inactive rank is not suggested. */
    public function testTheFirstRankSettingMoves(): void
    {
        $salvar = fn(string $codigo, ?string $para, int $ativo = 1) => $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', $codigo, ['nome' => $codigo, 'inicial_para' => $para, 'ativo' => $ativo], null);
        $salvar('juiz', 'formado');
        $assessor = $salvar('assessor', 'formado');
        $this->assertSame($assessor, $this->s->ficha->cargoSugerido('ZZEXEMPLO', true));
        $salvar('assessor', 'formado', 0);
        $this->assertNull($this->s->ficha->cargoSugerido('ZZEXEMPLO', true));
    }

    /** Someone was suspended, and later that record was merged into another. The suspension, the rank and the credential did not go away. */
    public function testMergingDoesNotHideWhatWasOnTheOtherRecord(): void
    {
        [$certa, $repetida] = [$this->pessoa('Bia Teste'), $this->pessoa('Bia Teste')];
        $f = $this->s->ficha;
        $cargo = $this->s->cadastros->salvar('cargo', 'BAJA', 'zz-juiz', ['nome' => 'Juiz'], null);
        $local = $this->s->cadastros->salvar('tipo_credencial', 'BAJA', 'zz-local', ['nome' => 'Equipe local'], null);
        $f->mudarSituacao($repetida, 'BAJA', 'suspenso', '2099-01-01', 'Motivo inventado', null);
        $f->darCargo($repetida, $cargo, '2099-01-01', 'motivo', null);
        $f->darCredencial($repetida, $local, '2099-01-01', null, null);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$certa, $repetida]);
        $this->assertSame('suspenso', $f->situacaoEm($certa, 'BAJA', '2099-03-01'));
        $this->assertSame('zz-juiz', $f->cargoEm($certa, 'BAJA', '2099-03-01')['codigo']);
        $this->assertTrue($f->temCredencialEm($certa, $local, '2099-03-01'));
    }

    /**
     * EVERY KIND OF TIE, one at a time. Each person below has one thing only
     * in BAJA. Each time, BAJA's manager sees them and AERO's does not.
     */
    public function testEachKindOfTieIsEnough(): void
    {
        $s = $this->s;
        $campanha = $s->rodadas->salvarCampanha('BAJA', 'zz-2099', 'C', null, null, null);
        $rodada = $s->rodadas->salvarRodada($campanha, 'presencial', ['nome' => 'R', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12'], null);
        $atividade = $this->atividade('projeto');
        $naRodada = $s->rodadas->salvarAtividade($rodada, $atividade, [], null);
        $cargo = $s->cadastros->salvar('cargo', 'BAJA', 'zz-juiz', ['nome' => 'Juiz'], null);
        $local = $s->cadastros->salvar('tipo_credencial', 'BAJA', 'zz-local', ['nome' => 'Local'], null);
        $comite = $s->cadastros->salvar('comite', 'BAJA', 'zz-nacional', ['nome' => 'Nacional', 'abrangencia' => 'nacional'], null);
        $membro = $s->cadastros->salvar('comite_funcao', null, 'zz-membro', ['nome' => 'Membro'], null);
        $lacos = [
            'sign-up' => fn(int $p) => $s->candidaturas->importar($p, $rodada, \Baja\Voluntario\EstadoCandidatura::INSCRITO, null),
            'history' => fn(int $p) => $s->historico->registrar($p, ['atividade_catalogo_id' => $atividade, 'certeza' => 'declarado', 'evento_texto' => 'Nacional', 'ano' => 2098], null),
            'rank' => fn(int $p) => $s->ficha->darCargo($p, $cargo, '2099-01-01', 'motivo', null),
            'seat' => fn(int $p) => $s->ficha->darAssento($p, $comite, $membro, '2099-01-01', null, null),
            'credential' => fn(int $p) => $s->ficha->darCredencial($p, $local, '2099-01-01', null, null),
            'standing' => fn(int $p) => $s->ficha->mudarSituacao($p, 'BAJA', 'regular', '2099-01-01', 'motivo', null),
            'participations' => fn(int $p) => $s->ficha->declararParticipacoes($p, 'BAJA', 2, '2099-01-01'),
            'leader' => fn(int $p) => $s->rodadas->definirLideres($naRodada, [$p], null),
        ];
        $pessoas = [];
        foreach ($lacos as $qual => $atar) {
            $atar($pessoas[$qual] = $this->pessoa('Pessoa Teste'));
        }
        $baja = $this->usuarioCom('baja', 'volunteer_manager', ScopeNode::programa('BAJA'));
        $aero = $this->usuarioCom('aero', 'volunteer_manager', ScopeNode::programa('AERO'));
        foreach ($pessoas as $qual => $id) {
            $this->assertTrue($this->s->acesso->pode($baja, Permission::VOLUNTARIO_MANAGE, $id), $qual);
            $this->assertFalse($this->s->acesso->pode($aero, Permission::VOLUNTARIO_MANAGE, $id), $qual);
        }
    }

    /** BAJA_SU uses BAJA's catalogue. Ana worked at BAJA_SU's event 96SU, so BAJA_SU's manager and the event's see her, though the activity belongs to BAJA's list. */
    public function testWorkingAtAnEventIsATieToThatEvent(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $this->s->historico->registrar($ana, ['atividade_catalogo_id' => $this->atividade('projeto'), 'certeza' => 'alocado', 'evento_id' => '96SU', 'ano' => 2099], null);
        foreach ([['sul', ScopeNode::programa('BAJA_SU'), true], ['evento', ScopeNode::evento('96SU'), true], ['outra', ScopeNode::programa('BAJA_SE'), false]] as [$nome, $onde, $ve]) {
            $this->assertSame($ve, $this->s->acesso->pode($this->usuarioCom($nome, 'volunteer_manager', $onde), Permission::VOLUNTARIO_MANAGE, $ana), $nome);
        }
    }

    /**
     * A pair is listed for the same name. Later both type the same CPF, a
     * much stronger sign: it is added to the pair. HR had already said "two
     * people" of another pair, before anybody knew about the CPF: that one is
     * asked again. A sign HR already knew does not bring a pair back.
     */
    public function testAPairGainsNewSigns(): void
    {
        [$ana, $bia, $caio] = [$this->pessoa('Ana Teste'), $this->pessoa('Ana Teste'), $this->pessoa('Ana Teste')];
        $par = fn(int $outra) => array_values($this->banco->linha('SELECT sinais, decisao FROM pessoa_duplicata WHERE pessoa_a_id = ? AND pessoa_b_id = ?', [$ana, $outra]));
        $this->assertTrue($this->s->pessoas->apontarDuplicata($ana, $bia, ['nome']));
        $this->assertFalse($this->s->pessoas->apontarDuplicata($bia, $ana, ['nome', 'cpf']));
        $this->assertSame(['nome,cpf', null], $par($bia));

        $this->s->pessoas->apontarDuplicata($ana, $caio, ['nome']);
        $this->banco->executar("UPDATE pessoa_duplicata SET decisao = 'diferente' WHERE pessoa_b_id = ?", [$caio]);
        $this->s->pessoas->apontarDuplicata($ana, $caio, ['email']);
        $this->assertSame(['nome', 'diferente'], $par($caio));
        $this->s->pessoas->apontarDuplicata($ana, $caio, ['cpf']);
        $this->assertSame(['nome,cpf', null], $par($caio));
        $this->banco->executar("UPDATE pessoa_duplicata SET decisao = 'diferente' WHERE pessoa_b_id = ?", [$caio]);
        $this->s->pessoas->apontarDuplicata($ana, $caio, ['cpf']);
        $this->assertSame(['nome,cpf', 'diferente'], $par($caio));
    }
}
