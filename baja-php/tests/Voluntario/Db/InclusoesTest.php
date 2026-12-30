<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Inclusoes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The day before the event somebody is missing, and Duda, who never signed
 * up, can come. HR gives Duda a place, in one step (BAJAAPP-119).
 *
 * HOW IT GOES
 *
 *     procurar()   is Duda here already? By CPF, e-mail or phone.
 *     incluir()    first as an "ensaio" (a rehearsal: it answers what would
 *                  happen and saves nothing), then for real, with a reason.
 *     the e-mail   Duda gets a link, connects a forum account, reads the
 *                  notice and the rules, and sends what is missing.
 *
 * WHY IT IS DANGEROUS, and so what most tests here are about:
 *
 *     - it skips the selection, so few people may do it, and never for
 *       somebody HR refused, suspended or keeps away;
 *     - searching by CPF could tell a user about people they may not see;
 *     - nothing may be accepted in Duda's name.
 *
 * THE USER is $quem: manages the volunteers, and also has the role
 * "Inclusão de última hora". $rh and $gerente do not have that one.
 */
#[Group('voluntarios')]
final class InclusoesTest extends AlocacaoDbTestCase
{
    /** Bia's own phone: everybody else made by the helpers has the same one. */
    private const BIA = ['contato' => ['telefone' => '11 95555-5555']];

    private User $quem;
    private string $cpfDaDuda;

    /** The event has its result published, and Ana is the one person in it. It is the day before the event. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->usuarioCom('plantao', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $this->quem = $this->usuarioCom('plantao', 'volunteer_late_includer', ScopeNode::programa('ZZEXEMPLO'));
        $this->cpfDaDuda = self::cpf('123456780');
        $this->comLugar(['Ana' => null]);
        $this->clock->moveTo('2099-03-17 10:00:00');
    }

    /** What HR types about Duda. $mudar replaces a field. */
    private function duda(array $mudar = []): array
    {
        return $mudar + ['nome' => 'Duda Teste', 'telefone' => '11 92222-2222', 'email' => 'duda@exemplo.invalid', 'cpf' => $this->cpfDaDuda];
    }

    private function aqui(string $atividade = 'projeto', string $dia = self::QUA): Lugar
    {
        return Lugar::atividade($this->local($atividade), $dia);
    }

    private function ensaio(int|array $quem, ?array $equipes = ['tem_vinculo' => false], ?User $autor = null): array
    {
        return $this->s->inclusoes->incluir($this->rodada, $quem, $this->aqui(), new Mudanca($autor ?? $this->quem, ensaio: true), $equipes);
    }

    /** Saves it, saying yes to everything there is to confirm. */
    private function incluir(int|array $quem, ?array $equipes = ['tem_vinculo' => false], ?Lugar $para = null): array
    {
        return $this->s->inclusoes->incluir($this->rodada, $quem, $para ?? $this->aqui(), new Mudanca($this->quem, 'Faltou gente na prova', mesmoAssim: true), $equipes);
    }

    private function procurar(string $tipo, string $digitado, ?User $autor = null): array
    {
        return $this->s->inclusoes->procurar($this->rodada, $tipo, $digitado, $autor ?? $this->quem);
    }

    /** Somebody known only to another program, BAJA, which $quem has nothing to do with. */
    private function deOutroPrograma(string $nome, string $cpf, array $mais = []): int
    {
        $id = $this->s->pessoas->criar(['nome' => $nome] + $mais, 'manual');
        $this->s->cpf->guardar($id, $cpf, 'manual');
        $this->s->registroCadastro->criar('BAJA', $id, EstadoCadastro::APROVADO, 'rh', 'Teste', null);
        $this->assertFalse($this->s->acesso->pode($this->quem, \Baja\Rbac\Permission\Permission::VOLUNTARIO_MANAGE, $id));
        return $id;
    }

    /** The reason as it was typed. What was confirmed is written after it, in [ ]. */
    private static function semOConfirmado(string $motivo): string
    {
        return explode(' [', $motivo)[0];
    }

    // ------------------------------------------------------ the whole way

    /**
     * Nobody has Duda. The rehearsal says what there is to confirm, and saves
     * nothing. The real one makes the person, the registration (still waiting
     * for HR), the sign-up and the place, all together.
     */
    public function testSomebodyNew(): void
    {
        $this->assertSame([], $this->procurar('cpf', $this->cpfDaDuda));
        $antes = [$this->quantas('pessoa'), $this->quantas('voluntario_candidatura'), $this->quantas('voluntario_email')];
        $ensaio = $this->ensaio($this->duda());
        $this->assertSame([false, true, true, []], [$ensaio['salvou'], $ensaio['nova'], $ensaio['manda_link'], $ensaio['parecidas']]);
        $this->assertSame([[null, null, 'Duda Teste']], array_map(static fn(array $p) => [$p['candidatura_id'], $p['pessoa_id'], $p['nome']], $ensaio['pessoas']));
        $this->assertNotSame([], $ensaio['confirmar']);
        $this->assertSame($antes, [$this->quantas('pessoa'), $this->quantas('voluntario_candidatura'), $this->quantas('voluntario_email')], 'the rehearsal saved nothing');

        // No reason, and then not saying yes: both are refused.
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->inclusoes->incluir($this->rodada, $this->duda(), $this->aqui(), new Mudanca($this->quem, ' ', mesmoAssim: true), ['tem_vinculo' => false]));
        $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->inclusoes->incluir($this->rodada, $this->duda(), $this->aqui(), new Mudanca($this->quem, 'Faltou gente'), ['tem_vinculo' => false]));
        $this->assertSame($antes[0], $this->quantas('pessoa'));

        $feito = $this->s->inclusoes->incluir($this->rodada, $this->duda(), $this->aqui(), new Mudanca($this->quem, 'Faltou gente na prova', mesmoAssim: true, impressao: $ensaio['impressao']), ['tem_vinculo' => false]);
        $this->assertTrue($feito['salvou']);
        ['candidatura_id' => $c, 'pessoa_id' => $id] = $feito['pessoas'][0];
        $this->assertSame(['selecionado', 'em_analise', null], [$this->estado($c), $this->cadastroDe($id)['estado'], $this->cadastroDe($id)['enviado_em']]);
        $this->assertCount(1, $this->lugares($c));
        $this->assertSame(0, $this->quantas('voluntario_aceite', "pessoa_id = $id"), 'nothing was accepted in the name of Duda');
        $this->assertSame(0, $this->quantas('voluntario_disponibilidade', "candidatura_id = $c"), 'nor any day said');
        $this->assertSame([$id], $this->s->cpf->buscar($this->cpfDaDuda));
        $this->assertSame(1, $this->quantas('voluntario_registro', "acao = 'inclusao.incluir' AND pessoa_id = $id"));

        // Twice is refused: Duda has a place now.
        $this->assertSame([['com_lugar', $c]], array_map(static fn(array $p) => [$p['estado'], $p['candidatura_id']], $this->procurar('email', 'duda@exemplo.invalid')));
        $this->assertStringContainsString('já tem lugar', $this->recusa(Recusado::ESTADO, fn() => $this->incluir($this->duda()))->getMessage());
    }

    /**
     * Duda gets one e-mail, with a link that works for 30 days. With a forum
     * account, Duda reads the notice, accepts the rules, and the mark
     * "falta completar" goes away by itself.
     */
    public function testThePersonFinishesIt(): void
    {
        ['candidatura_id' => $c, 'pessoa_id' => $id] = $this->incluir($this->duda())['pessoas'][0];
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $corpo = $this->carteiro->enviados[0]['corpo'];
        $this->assertSame(['duda'], $this->para());
        $this->assertStringContainsString('16/04/2099 10:00', $corpo);
        $this->assertStringNotContainsString('{', $corpo);
        $this->assertStringNotContainsString('Faltou gente', $corpo, 'the reason is for HR');

        $this->clock->moveTo('2099-03-17 12:00:00');
        $segredo = $this->carteiro->segredo();
        $this->assertSame('inclusao', $this->s->contas->lerLink($segredo, self::conta(41, 'duda'))['finalidade']);
        $this->assertSame($id, $this->s->contas->usarLink($segredo, self::conta(41, 'duda'), 'ZZEXEMPLO'));
        $this->assertTrue($this->s->inclusoes->daRodada($this->rodada, $this->quem)['pessoas'][0]['falta_completar'], 'signing in is not enough');

        $this->pedirParaSer($id, ['identificacao' => null, 'equipes' => null, 'contato' => null]);
        $this->assertNotNull($this->cadastroDe($id)['enviado_em']);
        $lista = $this->s->inclusoes->daRodada($this->rodada, $this->quem);
        $this->assertSame([1, 0, false, 'Faltou gente na prova'], [$lista['incluidas'], $lista['falta_completar'], $lista['pessoas'][0]['falta_completar'], self::semOConfirmado($lista['pessoas'][0]['motivo'])]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->inclusoes->reenviarLink($c, $this->quem));
    }

    /** The first e-mail had a wrong address. A new link goes to the right one, and the old link opens nothing. After somebody uses the record, only they change the address. */
    public function testAnotherLinkCancelsTheOld(): void
    {
        ['candidatura_id' => $c] = $this->incluir($this->duda(['email' => 'dudu@exemplo.invalid']))['pessoas'][0];
        $this->recusa(Recusado::ESTADO, fn() => $this->s->inclusoes->reenviarLink($c, $this->quem));
        $this->enviarFila();
        $velho = $this->carteiro->segredo();
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->inclusoes->reenviarLink($c, $this->gerente));
        $this->assertSame(['email'], array_keys($this->errosDe(fn() => $this->s->inclusoes->reenviarLink($c, $this->rh, 'duda.exemplo', 'Digitado errado'))));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->inclusoes->reenviarLink($c, $this->rh, 'duda@exemplo.invalid'), 'why?');

        $this->s->inclusoes->reenviarLink($c, $this->rh, 'duda@exemplo.invalid', 'Digitado errado');
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($velho, self::conta(42, 'dudu'), 'ZZEXEMPLO'));
        $this->esvaziarFila();
        $this->s->inclusoes->reenviarLink($c, $this->rh);
        $this->enviarFila();
        $segundo = $this->carteiro->segredo();
        $this->s->inclusoes->reenviarLink($c, $this->rh);
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($segundo, self::conta(41, 'duda'), 'ZZEXEMPLO'));
        $this->esvaziarFila();
        $this->s->inclusoes->reenviarLink($c, $this->rh);
        $this->enviarFila();
        $this->assertSame(['duda'], $this->para());
        $this->s->contas->usarLink($this->carteiro->segredo(), self::conta(41, 'duda'), 'ZZEXEMPLO');
        $this->recusa(Recusado::ESTADO, fn() => $this->s->inclusoes->reenviarLink($c, $this->rh, 'outra@exemplo.invalid', 'Outro'));
    }

    /** Bia is a volunteer already, approved, and did not sign up to this event. She gets the usual e-mail, and has nothing to complete. */
    public function testSomebodyWhoIsAVolunteerAlready(): void
    {
        $bia = $this->pronta('Bia Teste', self::BIA);
        $this->s->analiseCadastros->aprovar((int) $this->cadastroDe($bia)['cadastro_id'], $this->cargo('assessor'), $this->rh, semCpf: true);
        $this->esvaziarFila();
        [$achada] = $this->procurar('telefone', '(11) 95555-5555');
        $this->assertSame([$bia, 'pode_incluir', false, false], [$achada['pessoa_id'], $achada['estado'], $achada['pede_equipes'], $achada['falta_completar']]);

        $feito = $this->incluir($bia, null);
        $this->assertSame([false, false], [$feito['nova'], $feito['manda_link']]);
        $this->assertSame('selecionado', $this->estado($feito['pessoas'][0]['candidatura_id']));
        $this->enviarFila();
        $this->assertStringContainsString('Você foi selecionado', $this->carteiro->enviados[0]['assunto']);
        $this->assertSame([1, 0], array_slice(array_values($this->s->inclusoes->daRodada($this->rodada, $this->quem)), 0, 2));
    }

    // ------------------------------------------------------------ who, when

    /** The permission is not in HR's role, nor in the manager's. The new role alone is not enough either. */
    public function testWhoMayDoIt(): void
    {
        $so = $this->usuarioCom('so', 'volunteer_late_includer', ScopeNode::programa('ZZEXEMPLO'));
        foreach ([$this->rh, $this->gerente, $so] as $user) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->procurar('cpf', $this->cpfDaDuda, $user));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->ensaio($this->duda(), autor: $user));
        }
    }

    /** Only from the result to the last day of the event. On the last day it still works, for what is left of it. */
    public function testWhenItMayBeDone(): void
    {
        $this->clock->moveTo('2099-03-21 09:00:00');
        $this->assertTrue($this->incluir($this->duda(), para: $this->aqui('projeto', self::SAB))['salvou']);
        $this->clock->moveTo('2099-03-22 00:00:01');
        $this->recusa(Recusado::ESTADO, fn() => $this->procurar('cpf', $this->cpfDaDuda));
        $this->clock->moveTo('2099-03-17 10:00:00');
        $this->banco->executar('UPDATE voluntario_rodada SET resultado_publicado_em = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->assertStringContainsString('ainda não foi publicado', $this->recusa(Recusado::ESTADO, fn() => $this->ensaio($this->duda()))->getMessage());
    }

    /** One place is the limit, and Ana has it. The rehearsal says "passa de 1 para 2" before anything is saved, and the reason keeps it. */
    public function testOverTheLimitSaysSoFirst(): void
    {
        $this->s->ajustes->mudarLimite($this->rodada, 1, $this->rh);
        $frase = 'A rodada passa de 1 para 2 pessoas, e o limite é 1.';
        $this->assertContains($frase, $this->ensaio($this->duda())['confirmar']);
        $this->incluir($this->duda());
        $this->assertStringContainsString($frase, $this->s->inclusoes->daRodada($this->rodada, $this->quem)['pessoas'][0]['motivo']);
    }

    // ------------------------------------------------------- what never passes

    /** @return array<string, array{0: string, 1: string}> what HR did about Bia before => what the refusal says */
    public static function impedimentos(): array
    {
        return [
            'registration refused' => ['recusar', 'cadastro de voluntário desta pessoa foi recusado'],
            'suspended' => ['suspender', 'suspensa'],
            'kept away because of a team' => ['equipe', 'não elegível'],
            'signed up to another event on these days' => ['outro_evento', 'outro evento'],
        ];
    }

    /** With any reason, and saying yes to everything, these are refused. */
    #[DataProvider('impedimentos')]
    public function testWhatItNeverPasses(string $oQue, string $frase): void
    {
        $bia = $this->pronta('Bia Teste', self::BIA);
        match ($oQue) {
            'recusar' => $this->s->analiseCadastros->recusar((int) $this->cadastroDe($bia)['cadastro_id'], 'Teste', 'Teste', $this->rh),
            'suspender' => $this->s->ficha->mudarSituacao($bia, 'ZZEXEMPLO', 'suspenso', '2099-03-01', 'Teste', null),
            'equipe' => $this->s->relacoes->naoElegivel($this->s->relacoes->ler($bia, 'ZZEXEMPLO')['relacao_id'], 'Teste', $this->rh),
            'outro_evento' => $this->noOutroEvento($bia),
        };
        $antes = $this->quantas('voluntario_candidatura');
        $this->assertSame('nao_pode', $this->procurar('telefone', '11 95555-5555')[0]['estado']);
        $this->assertStringContainsString($frase, $this->recusa(Recusado::ESTADO, fn() => $this->incluir($bia, null))->getMessage());
        $this->assertSame($antes, $this->quantas('voluntario_candidatura'));
    }

    private function noOutroEvento(int $pessoaId): void
    {
        $this->clock->moveTo(self::ABERTA);
        $this->inscreverPelaPagina($pessoaId, $this->outraCampanha('outro-2099', 'todos'), null, ['preferencia' => null]);
        $this->clock->moveTo('2099-03-17 10:00:00');
    }

    /** HR refused Bia in this very event, and then Bia left it. Leaving does not undo the refusal. Caio only left, and may come back. */
    public function testRefusedInTheRoundAndThenLeft(): void
    {
        $this->clock->moveTo(self::ABERTA);
        [$bia, $caio] = [$this->aprovada('Bia Teste'), $this->aprovada('Caio Teste')];
        $this->clock->moveTo('2099-03-17 10:00:00');
        $this->s->candidaturas->mudar($bia, EstadoCandidatura::RECUSADO, 'rh', 'Teste', $this->rh->getUserId());
        foreach ([$bia, $caio] as $c) {
            $this->s->candidaturas->mudar($c, EstadoCandidatura::DESISTIU, 'pessoa');
        }
        $this->assertStringContainsString('recusou', $this->recusa(Recusado::ESTADO, fn() => $this->incluir($this->pessoaDe($bia), null))->getMessage());
        $this->assertSame($caio, $this->incluir($this->pessoaDe($caio), null)['pessoas'][0]['candidatura_id'], 'the same sign-up, and not a second one');
    }

    /** Bia is kept away from Projeto. She may be included in Final, and never in Projeto. */
    public function testKeptAwayFromOneActivity(): void
    {
        $bia = $this->pronta('Bia Teste', self::BIA);
        $this->s->relacoes->restringir($this->s->relacoes->ler($bia, 'ZZEXEMPLO')['relacao_id'], 'Teste', $this->rh, [], [$this->catalogo('projeto')]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->incluir($bia, null));
        $this->assertSame(0, $this->quantas('voluntario_inclusao'));
        $this->assertTrue($this->incluir($bia, null, $this->aqui('final'))['salvou']);
    }

    // ----------------------------------------------------------- not telling

    /**
     * Eva is in the program BAJA only. $quem may not see her, so a search
     * finds nobody. But a CPF never gets a second record: with her CPF and
     * her name, her record is the one that enters. The rehearsal says the
     * same as for somebody new, or it would tell that she is here.
     */
    public function testARecordTheUserMayNotSee(): void
    {
        $eva = $this->deOutroPrograma('Duda Teste', $this->cpfDaDuda, ['telefone' => '11 93333-3333']);
        $this->s->pessoas->adicionarEmail($eva, 'eva@exemplo.invalid');
        $this->assertSame([], $this->procurar('cpf', $this->cpfDaDuda));
        $this->assertSame([], $this->procurar('telefone', '11 93333-3333'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->incluir($eva));

        $comEla = $this->ensaio($this->duda());
        $semEla = $this->ensaio($this->duda(['cpf' => self::cpf('987654320')]));
        $this->assertSame($semEla, $comEla, 'word for word');

        $pessoas = $this->quantas('pessoa');
        $feito = $this->incluir($this->duda());
        $this->assertSame([$eva, $pessoas], [$feito['pessoas'][0]['pessoa_id'], $this->quantas('pessoa')]);
        $this->assertStringContainsString('Já havia um cadastro com este CPF', implode(' ', $feito['avisos']));
        $this->assertSame([], $this->s->pessoas->porEmail('duda@exemplo.invalid'), 'whoever reads that mailbox could take the record');
        $this->enviarFila();
        $this->assertSame(['eva'], $this->para());
    }

    /**
     * Somebody called Eva typed Duda's CPF, and nobody checked whose it is.
     * That does not stop HR from including Duda: a new person is made, and HR
     * sees the two together, to check it. When two records have the CPF and
     * the name Duda, HR has to choose one.
     */
    public function testACpfNobodyCheckedStopsNobody(): void
    {
        $eva = $this->pessoa('Eva Teste');
        $this->s->cpf->guardar($eva, $this->cpfDaDuda, 'manual');
        $duda = $this->incluir($this->duda())['pessoas'][0]['pessoa_id'];
        $this->assertNotSame($eva, $duda);
        $this->assertSame([$eva, $duda], $this->s->cpf->buscar($this->cpfDaDuda));
        $this->assertSame(1, $this->quantas('pessoa_duplicata', "pessoa_a_id = $eva AND pessoa_b_id = $duda AND sinais LIKE '%cpf%'"));

        $outraDuda = $this->pessoa('Duda Teste');
        $this->s->cpf->guardar($outraDuda, $this->cpfDaDuda, 'manual');
        $this->s->registroCadastro->criar('ZZEXEMPLO', $outraDuda, EstadoCadastro::APROVADO, 'rh', 'Teste', null);
        $this->assertStringContainsString('Mais de um', $this->recusa(Recusado::ESTADO, fn() => $this->ensaio($this->duda()))->getMessage());
    }

    /** Another name, suspended, or anything else: one answer for all, so that it does not say which. The rehearsal and the real one say the same. */
    public function testWhyIsNotSaidAboutARecordTheUserMayNotSee(): void
    {
        $this->s->cpf->conferirIdentidade($this->deOutroPrograma('Eva Teste', $this->cpfDaDuda), 'gov.br', $this->user('rh'));
        $outroNome = $this->recusa(Recusado::ESTADO, fn() => $this->ensaio($this->duda()))->getMessage();

        $cpf = self::cpf('111222333');
        $suspensa = $this->deOutroPrograma('Gil Teste', $cpf);
        $this->s->registroCadastro->criar('ZZEXEMPLO', $suspensa, EstadoCadastro::RASCUNHO, 'pessoa');
        $this->foraPorCausaDeEquipe($suspensa);
        $this->assertSame($outroNome, $this->recusa(Recusado::ESTADO, fn() => $this->ensaio($this->duda(['nome' => 'Gil Teste', 'cpf' => $cpf])))->getMessage());
        $this->assertSame($outroNome, $this->recusa(Recusado::ESTADO, fn() => $this->incluir($this->duda(['nome' => 'Gil Teste', 'cpf' => $cpf])))->getMessage());

        // When the place itself is not possible, that is what they read, as for anybody.
        $fora = Lugar::atividade($this->local('projeto'), '2099-04-01');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->incluir($this->duda(), para: $fora));
    }

    /** A team answer that keeps somebody out, on a record that HR does not reach any more: so it is written straight into the table. */
    private function foraPorCausaDeEquipe(int $pessoaId): void
    {
        $this->s->relacoes->declarar($pessoaId, 'ZZEXEMPLO', true, 'Equipe Inventada');
        $this->s->banco->inserir('pessoa_relacao_avaliacao', [
            'relacao_id' => $this->s->relacoes->ler($pessoaId, 'ZZEXEMPLO')['relacao_id'], 'resultado' => 'nao_elegivel',
            'motivo' => 'Teste', 'autor_id' => $this->rh->getUserId(), 'criado_em' => '2099-01-01 00:00:00',
        ]);
    }

    /**
     * Bia's family shares one e-mail, so it proves nothing: it warns, and does
     * not stop. Of somebody $quem may not see, the warning says nothing at
     * all, and whoever approves the registration sees both pairs.
     */
    public function testTheSameEmailOrPhoneOnlyWarns(): void
    {
        $bia = $this->pronta('Bia Teste', self::BIA);
        $this->s->pessoas->adicionarEmail($bia, 'familia@exemplo.invalid');
        $escondida = $this->deOutroPrograma('Eva Teste', self::cpf('111222333'), ['telefone' => '11 92222-2222']);

        $ensaio = $this->ensaio($this->duda(['email' => 'familia@exemplo.invalid']));
        $this->assertSame([[$bia, ['email']]], array_map(static fn(array $p) => [$p['pessoa_id'], $p['sinais']], $ensaio['parecidas']));
        $this->assertContains('Já há cadastro com o mesmo e-mail: veja se é a mesma pessoa.', $ensaio['confirmar']);
        $this->assertStringNotContainsString('telefone', implode(' ', $ensaio['confirmar']));

        $nova = $this->incluir($this->duda(['email' => 'familia@exemplo.invalid']))['pessoas'][0]['pessoa_id'];
        $pares = $this->banco->linhas('SELECT pessoa_a_id AS a, pessoa_b_id AS b, sinais FROM pessoa_duplicata WHERE ? IN (pessoa_a_id, pessoa_b_id) ORDER BY a, b', [$nova]);
        $this->assertSame([[min($bia, $escondida), $nova], [max($bia, $escondida), $nova]], array_map(static fn(array $p) => [(int) $p['a'], (int) $p['b']], $pares));
    }

    /** Searching for one CPF after another must not be a way to learn who is here: ten a minute, and each is written down without what was typed. */
    public function testSearchesAreCountedAndWrittenDown(): void
    {
        for ($i = 0; $i < Inclusoes::POR_MINUTO; $i++) {
            $this->procurar('cpf', $this->cpfDaDuda);
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->procurar('email', 'duda@exemplo.invalid'));
        $this->recusa(Recusado::ESTADO, fn() => $this->ensaio($this->duda()));
        $this->clock->moveTo('2099-03-17 10:01:01');
        $this->procurar('email', 'duda@exemplo.invalid');
        $linhas = $this->banco->linhas("SELECT * FROM voluntario_registro WHERE acao = 'inclusao.procurar'");
        $this->assertCount(Inclusoes::POR_MINUTO + 1, $linhas);
        $tudo = json_encode($linhas);
        $this->assertStringNotContainsString($this->cpfDaDuda, $tudo);
        $this->assertStringNotContainsString('duda@', $tudo);
        $this->assertSame(['cpf'], array_keys($this->errosDe(fn() => $this->procurar('cpf', '111.111.111-11'))));
    }

    /** Everything wrong in the form comes back together, each under its field. */
    public function testTheForm(): void
    {
        $this->assertSame(['nome', 'telefone', 'email', 'cpf', 'tem_vinculo'], array_keys($this->errosDe(fn() => $this->ensaio(['nome' => '', 'telefone' => '1', 'email' => 'x', 'cpf' => '123'], null))));
        $this->assertTrue($this->incluir(['sem_cpf' => true, 'cpf' => ''] + $this->duda())['salvou'], 'somebody from abroad has no CPF');
        $this->assertSame(['tem_vinculo'], array_keys($this->errosDe(fn() => $this->ensaio($this->duda(['email' => 'x@exemplo.invalid', 'telefone' => '11 94444-4444']), []))));
    }

    /** Duda has a tie with a team. That waits for HR, is said before saving, and HR may evaluate it afterwards. */
    public function testATieWithATeam(): void
    {
        $this->assertStringContainsString('equipe', implode(' ', $this->ensaio($this->duda(), ['tem_vinculo' => true, 'texto' => 'Equipe Inventada'])['confirmar']));
        $id = $this->incluir($this->duda(), ['tem_vinculo' => true, 'texto' => 'Equipe Inventada'])['pessoas'][0]['pessoa_id'];
        $this->assertNull($this->s->relacoes->ler($id, 'ZZEXEMPLO')['avaliacao']);
    }

    // ------------------------------------------------------------- it is seen

    /** The mark, with who and why, is on every list of HR. Ana signed up herself, and has none. The event has a count. */
    public function testTheListsShowIt(): void
    {
        ['candidatura_id' => $c] = $this->incluir($this->duda())['pessoas'][0];
        $marca = static fn(array $itens): array => array_map(static fn(?array $m) => $m === null ? null : [$m['falta_completar'], self::semOConfirmado($m['motivo'])], array_column($itens, 'incluida', 'nome'));
        $esperado = ['Ana Teste' => null, 'Duda Teste' => [true, 'Faltou gente na prova']];
        $this->assertSame($esperado, $marca($this->s->alocacoes->pessoas($this->rodada, [], $this->gerente)->itens));
        $this->assertSame($esperado, $marca($this->s->candidatos->daRodada($this->rodada, [], $this->gerente)->itens));
        foreach (['sim', 'falta_completar'] as $filtro) {
            $this->assertSame([$c], array_column($this->s->candidatos->daRodada($this->rodada, ['incluida' => $filtro], $this->gerente)->itens, 'candidatura_id'));
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->candidatos->daRodada($this->rodada, ['incluida' => 'x'], $this->gerente));
        $linhas = array_filter($this->s->alocacoes->quadro($this->rodada, $this->gerente)['linhas'], static fn(array $l) => $l['pessoas'] !== []);
        $this->assertSame(['Duda Teste' => [true, 'Faltou gente na prova']], $marca(current($linhas)['pessoas']));

        $evento = $this->s->inclusoes->doEvento('96ZX', $this->gerente);
        $this->assertSame([1, 1, [$this->rodada]], [$evento['incluidas'], $evento['falta_completar'], array_column($evento['rodadas'], 'rodada_id')]);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->inclusoes->doEvento('96ZX', $this->usuarioCom('juiza', 'judge', ScopeNode::prova('96ZX', 'END'))));

        // Duda leaves: still in the list of who was included, and no longer in the numbers.
        $this->s->candidaturas->mudar($c, EstadoCandidatura::DESISTIU, 'rh', 'Teste', null);
        $lista = $this->s->inclusoes->daRodada($this->rodada, $this->gerente);
        $this->assertSame([0, 0, 1], [$lista['incluidas'], $lista['falta_completar'], count($lista['pessoas'])]);
    }

    /**
     * HR includes Duda and tells Duda in the same step, with a message. Duda
     * has no number before that, so the message goes under 0. It is on Duda's
     * page and in the e-mail, and the reason of the inclusion is in neither.
     * Without telling, the message would be lost: refused, and nobody is made.
     */
    public function testAMessageToThem(): void
    {
        $this->usuarioCom('chefia', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $chefia = $this->usuarioCom('chefia', 'volunteer_late_includer', ScopeNode::programa('ZZEXEMPLO'));
        $incluir = fn(bool $avisar, array $mensagens): array => $this->s->inclusoes->incluir($this->rodada, $this->duda(), $this->aqui(), new Mudanca($chefia, 'Faltou gente na prova', mesmoAssim: true, avisar: $avisar, mensagens: $mensagens), ['tem_vinculo' => false]);
        $antes = $this->quantas('pessoa');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $incluir(false, [0 => 'Procure o Caio.']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $incluir(true, [0 => 'Procure o Caio.', 1 => 'Oi']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $incluir(true, [0 => str_repeat('a', 501)]));
        $this->assertSame($antes, $this->quantas('pessoa'));

        $this->esvaziarFila();
        [$p] = $incluir(true, [0 => 'Procure o Caio.'])['pessoas'];
        $this->assertSame([true, 'Procure o Caio.'], [$p['avisada'], $this->minha($p['candidatura_id'])['mensagem']]);
        $this->carteiro->enviados = [];
        $this->enviarFila();
        $textos = array_column($this->carteiro->enviados, 'corpo');
        $this->assertCount(2, $textos, 'the link to complete the registration, and what Duda will do');
        $this->assertCount(1, array_filter($textos, static fn(string $t) => str_contains($t, 'Procure o Caio.')));
        $this->assertStringNotContainsString('Faltou gente', json_encode([$textos, $this->minha($p['candidatura_id'])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Duda's own copy of the data says that the team did it, and the reason only when HR's notes are asked for. */
    public function testThePersonsOwnCopy(): void
    {
        $id = $this->incluir($this->duda())['pessoas'][0]['pessoa_id'];
        $admin = $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $copia = $this->s->exportacao->montar($id, $admin, 'LGPD-1');
        $this->assertSame('Nacional 2099', $copia['Quando a equipe incluiu você sem inscrição'][0]['Evento']);
        $this->assertStringNotContainsString('Faltou gente', json_encode($copia, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Faltou gente', json_encode($this->s->exportacao->montar($id, $admin, 'LGPD-1', true), JSON_UNESCAPED_UNICODE));
    }
}
