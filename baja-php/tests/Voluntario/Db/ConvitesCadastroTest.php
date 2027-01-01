<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\Support\Regional;
use Baja\Voluntario\EstadoCadastro;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who is invited because of their registration, and how long the link of an
 * invitation works (BAJAAPP-175). EmailsTest has the rest about invitations.
 *
 * WHY IT MATTERS. Somebody who should be invited and is not never finds out.
 * And somebody who opens the e-mail three weeks later, with the sign-up still
 * open, must not read that the link is too old.
 */
#[Group('voluntarios')]
final class ConvitesCadastroTest extends InscricaoDbTestCase
{
    use Regional;

    private User $rh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
    }

    // --- Who is invited ---

    /**
     * Somebody an old spreadsheet brought, who never worked and never signed
     * up: there is an address and a registration, and nothing else.
     */
    private function soCadastro(string $nome, EstadoCadastro $estado): int
    {
        $pessoaId = $this->pessoa("$nome Teste");
        $this->s->pessoas->adicionarEmail($pessoaId, mb_strtolower($nome) . '@exemplo.invalid');
        $this->s->registroCadastro->criar('ZZEXEMPLO', $pessoaId, $estado, 'importacao');
        return $pessoaId;
    }

    /** Runs the invitations, and says who got one. @return string[] in alphabetical order */
    private function convidadas(?int $campanhaId = null): array
    {
        $campanhaId ??= $this->campanha;
        $contados = $this->s->convites->convidar($campanhaId, false)['convidar'];
        $this->s->convites->convidar($campanhaId, true);
        $this->esvaziarOutros();
        $this->enviarFila();
        $para = $this->para();
        sort($para);
        $this->assertCount($contados, $para, 'the simulation said how many');
        return $para;
    }

    /** Leaves only the invitations in the queue. */
    private function esvaziarOutros(): void
    {
        $this->banco->executar("DELETE FROM voluntario_email WHERE chave NOT LIKE 'convite:%'");
    }

    /**
     *     aprovado           approved                            invited
     *     em_analise         sent, and HR did not decide yet     invited
     *     falta_informacao   HR asked for something              invited
     *     rascunho           began, and never sent it            no
     *     recusado           HR refused                          no
     */
    public function testWhoHasOnlyARegistration(): void
    {
        $this->soCadastro('Aprovada', EstadoCadastro::APROVADO);
        $this->soCadastro('Espera', EstadoCadastro::EM_ANALISE);
        $this->soCadastro('Falta', EstadoCadastro::FALTA_INFORMACAO);
        $this->soCadastro('Rascunho', EstadoCadastro::RASCUNHO);
        $this->soCadastro('Recusada', EstadoCadastro::RECUSADO);
        $this->assertSame(['aprovada', 'espera', 'falta'], $this->convidadas());
        $this->assertSame(0, $this->s->convites->convidar($this->campanha, true)['convidar'], 'nobody twice');
    }

    /** All of these have a registration that counts. Each has one of the reasons for not being invited that there were before, and they still hold. */
    public function testTheOtherReasonsStillHold(): void
    {
        $this->soCadastro('Ana', EstadoCadastro::APROVADO);
        $this->s->convites->pararDe($this->soCadastro('Parou', EstadoCadastro::APROVADO));
        $this->s->ficha->mudarSituacao($this->soCadastro('Suspensa', EstadoCadastro::APROVADO), 'ZZEXEMPLO', 'suspenso', '2099-01-01', 'Motivo inventado', null);
        $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ?', [$this->soCadastro('Sem', EstadoCadastro::APROVADO)]);
        $this->inscrever($this->novata('Inscrita Teste'));

        $conta = $this->s->convites->convidar($this->campanha, false);
        $this->assertSame([1, 1, 1, 1, 1], [$conta['convidar'], $conta['pediram_para_parar'], $conta['suspensas'], $conta['sem_email'], $conta['ja_inscritas']]);
        $this->assertSame(['ana'], $this->convidadas());
    }

    /**
     * Ana has two records, which HR joined. She is one person, and gets one
     * invitation. Bia has two as well, and one of her registrations was
     * refused: of the two, that is the one that counts, so she gets none.
     */
    public function testJoinedRecords(): void
    {
        foreach ([['Ana', EstadoCadastro::APROVADO, EstadoCadastro::EM_ANALISE], ['Bia', EstadoCadastro::EM_ANALISE, EstadoCadastro::RECUSADO]] as [$nome, $um, $outro]) {
            $fica = $this->soCadastro($nome, $um);
            $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$fica, $this->soCadastro("Outra$nome", $outro)]);
        }
        $this->novaRequisicao();
        $this->assertSame(['ana'], $this->convidadas());
    }

    /**
     * A regional keeps no registrations: the national program has one for
     * each person, and it counts for both. So the regional's campaign invites
     * them too.
     */
    public function testTheCampaignOfARegional(): void
    {
        $this->criarRegional();
        $this->banco->executar("UPDATE voluntario_campanha SET estado = 'aberta', abre_em = '2099-01-08 09:00:00', fecha_em = '2099-01-20 23:59:59' WHERE campanha_id = ?", [$this->doRegional]);
        $this->soCadastro('Ana', EstadoCadastro::APROVADO);
        $this->assertSame(1, $this->s->convites->convidar($this->doRegional, false)['convidar']);
    }

    // --- How long the link works ---

    /** Invites Ana on 10 January. @return string the secret part of her link, as in the e-mail */
    private function link(string $fecha): string
    {
        $this->fecharEm($fecha);
        $this->soCadastro('Ana', EstadoCadastro::APROVADO);
        $this->s->convites->convidar($this->campanha, true);
        $this->enviarFila();
        return $this->carteiro->segredo();
    }

    /** João writes another closing date. */
    private function fecharEm(string $quando): void
    {
        $this->banco->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [$quando, $this->campanha]);
    }

    /** Does the link open at this moment? It looks, and does not use it. */
    private function abre(string $segredo, string $quando): bool
    {
        $this->clock->moveTo($quando);
        return $this->s->contas->lerLink($segredo, self::conta(31, 'ana')) !== null;
    }

    /** The sign-up is open until 31 March. Ana opens the e-mail on the last evening, 80 days later, and gets in. A second later it is closed. */
    public function testItWorksUntilTheSignUpCloses(): void
    {
        $link = $this->link('2099-03-31 23:59:59');
        $this->assertSame([true, true, false], [$this->abre($link, '2099-02-20 10:00:00'), $this->abre($link, '2099-03-31 23:59:00'), $this->abre($link, '2099-04-01 00:00:00')]);

        $this->clock->moveTo('2099-03-31 23:59:00');
        $this->assertGreaterThan(0, $this->s->contas->usarLink($link, self::conta(31, 'ana'), 'ZZEXEMPLO'), 'and it finds her record');
    }

    /** The sign-up closes in 10 days. The link still works for 30, until 9 February: it also finds her old record. */
    public function testNeverLessThanThirtyDays(): void
    {
        $link = $this->link('2099-01-20 23:59:59');
        $this->assertSame([true, true, false], [$this->abre($link, '2099-01-25 10:00:00'), $this->abre($link, '2099-02-09 09:59:00'), $this->abre($link, '2099-02-09 10:00:01')]);
    }

    /**
     * The e-mail went when the closing date was 15 February. Then João moves
     * that date, and the link already sent follows it:
     *
     *     later, to 10 March      works until 10 March
     *     back, to 20 February    works until 20 February
     *     back, to 15 January     works for its 30 days, until 9 February
     */
    public function testMovingTheClosingDate(): void
    {
        $link = $this->link('2099-02-15 23:59:59');
        $this->assertFalse($this->abre($link, '2099-02-16 00:00:00'));

        $this->fecharEm('2099-03-10 23:59:59');
        $this->assertSame([true, true, false], [$this->abre($link, '2099-02-16 00:00:00'), $this->abre($link, '2099-03-10 23:59:00'), $this->abre($link, '2099-03-11 00:00:00')]);

        $this->fecharEm('2099-02-20 23:59:59');
        $this->assertSame([true, false], [$this->abre($link, '2099-02-20 12:00:00'), $this->abre($link, '2099-02-21 00:00:00')]);

        $this->fecharEm('2099-01-15 23:59:59');
        $this->assertSame([true, false], [$this->abre($link, '2099-02-09 09:00:00'), $this->abre($link, '2099-02-10 00:00:00')]);
    }

    /** A link that was used or cancelled does not come back because the sign-up is still open. */
    public function testUsedAndCancelledStayRefused(): void
    {
        $link = $this->link('2099-03-31 23:59:59');
        $this->banco->executar("UPDATE pessoa_link SET cancelado_em = '2099-01-11 10:00:00'");
        $this->assertFalse($this->abre($link, '2099-02-20 10:00:00'));
        $this->banco->executar("UPDATE pessoa_link SET cancelado_em = NULL, usado_em = '2099-01-11 10:00:00', usado_por_conta = 77");
        $this->assertFalse($this->abre($link, '2099-02-20 10:00:00'), 'another account used it');
    }

    /** The other two kinds of link keep their own time, whatever the closing date is: two days for "Já fui voluntário", and 30 for somebody HR included later. */
    public function testTheOtherLinksStayAsTheyWere(): void
    {
        $link = $this->link('2099-06-30 23:59:59');
        foreach (['conta' => '2099-01-12 10:00:00', 'inclusao' => '2099-02-09 10:00:00'] as $finalidade => $fim) {
            $this->banco->executar('UPDATE pessoa_link SET finalidade = ?, expira_em = ?', [$finalidade, $fim]);
            $linha = fn(): array => $this->s->links->ler($link);
            $this->clock->moveTo('2099-01-12 09:00:00');
            $this->assertTrue($this->s->links->vale($linha()), $finalidade);
            $this->clock->moveTo('2099-02-09 10:00:01');
            $this->assertFalse($this->s->links->vale($linha()), $finalidade);
        }
    }

    /**
     * SAE says that the record of e-mails, and the old links with it, goes
     * after 90 days. An invitation whose sign-up is still open stays: somebody
     * may open it today. It goes on the first night after the sign-up closed.
     */
    public function testTheDailyCleanUpLeavesALinkThatWorks(): void
    {
        $link = $this->link('2099-06-30 23:59:59');
        $this->s->retencao->definir('mensagens', 90, null);
        $limpar = function (string $dia): int {
            $this->clock->moveTo("$dia 03:30:00");
            $this->s->retencao->aplicar(true);
            return $this->quantas('pessoa_link');
        };
        $this->assertSame([1, true], [$limpar('2099-06-01'), $this->abre($link, '2099-06-01 12:00:00')]);
        $this->assertSame(0, $limpar('2099-07-01'));
    }
}
