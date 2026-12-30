<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Model\User;
use Baja\Pessoa\ConfirmacaoUniao;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\Links;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\InscricaoDbTestCase;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\EstadoCadastro;
use PHPUnit\Framework\Attributes\Group;

/**
 * Joining two records asks the person first, when a forum account would see a
 * record that it did not have (BAJAAPP-162).
 *
 * THE STORY OF EVERY TEST
 *
 *     the OLD record   "Ana Teste", from an old spreadsheet. Her address there
 *                      is antigo@exemplo.invalid. No forum account
 *     the NEW record   "Ana Teste", who arrived with a forum account and the
 *                      address ana@exemplo.invalid, and said "I am new"
 *
 * HR says that they are one person. The account of the new record would then
 * read the old one too, so a link goes to antigo@exemplo.invalid. Whoever
 * opens it, logged in with that account, shows that both are theirs.
 *
 * "The queue" is where e-mails wait. enviarFila() sends them to an invented
 * postman, $this->carteiro, who keeps them for the test to read.
 */
#[Group('voluntarios')]
final class ConfirmacaoUniaoTest extends InscricaoDbTestCase
{
    private User $rh;
    private int $velha;
    private int $nova;
    /** The number of the forum account of the new record. */
    private int $conta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->velha = $this->antiga('antigo@exemplo.invalid');
        $this->nova = $this->novata('Ana Teste'); // The same name: the system lists the pair by itself.
        $this->conta = (int) $this->s->pessoas->contaForum($this->nova);
        $this->esvaziarFila();
        $this->clock->moveTo('2099-01-11 10:00:00'); // Another day, so that "since then" means something.
    }

    private function antiga(?string $email): int
    {
        $id = $this->s->pessoas->criar(['nome' => 'Ana Teste'], 'importacao');
        $email === null || $this->s->pessoas->adicionarEmail($id, $email);
        $this->s->registroCadastro->criar('ZZEXEMPLO', $id, EstadoCadastro::APROVADO, 'importacao');
        return $id;
    }

    private function codigo(int $pessoaId): string
    {
        return (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$pessoaId]);
    }

    private function par(?int $a = null, ?int $b = null): int
    {
        return $this->s->pessoas->paresEntre([$a ?? $this->velha], [$b ?? $this->nova])[0];
    }

    /** HR presses "É a mesma pessoa". The old record stays, unless the test says another one. */
    private function mesma(?int $fica = null, ?int $par = null): array
    {
        return $this->s->duplicatas->decidir([['par' => $par ?? $this->par(), 'decisao' => Duplicatas::MESMA, 'fica' => $this->codigo($fica ?? $this->velha)]], $this->rh, true)[0];
    }

    /** What HR reads while the pair waits; null when it does not. */
    private function espera(): ?array
    {
        return $this->s->duplicatas->confirmacao($this->par())['espera'];
    }

    /** The person opens this link, logged in with this account, and presses "Sou eu". */
    private function abrir(string $segredo, ?int $conta = null): ?int
    {
        return $this->s->duplicatas->usarLink($segredo, self::conta($conta ?? $this->conta, 'ana'), 'ZZEXEMPLO');
    }

    private function estaoJuntas(): bool
    {
        return $this->s->pessoas->sobrevivente($this->nova) === $this->s->pessoas->sobrevivente($this->velha);
    }

    /** HR decided, and the e-mail went. @return string the secret part of the link */
    private function mandado(): string
    {
        $r = $this->mesma();
        $this->assertSame([true, true], [$r['feito'], $r['espera']], $r['texto']);
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        return $this->carteiro->segredo();
    }

    // ------------------------------------------------------------------ the usual way

    /**
     * From the beginning to the end. While the pair waits nothing is joined:
     * the account has only its own record. After she opens the link there is
     * one Ana, decided by the person of HR who pressed the button.
     */
    public function testTheAccountSeesTheOtherRecordOnlyAfterThePersonConfirms(): void
    {
        $segredo = $this->mandado();
        $this->assertSame('antigo@exemplo.invalid', $this->carteiro->enviados[0]['para'], 'to the record that is new to the account');
        $this->assertFalse($this->estaoJuntas());
        $this->assertSame([$this->nova], $this->s->pessoas->registros((int) $this->s->pessoas->porConta($this->conta)));
        $espera = $this->espera();
        $this->assertSame(
            [ConfirmacaoUniao::ENVIADO, 'antigo@exemplo.invalid', '2099-01-11 10:00:00', $this->velha, 'zzrbac_admin'],
            [$espera['estado'], $espera['email'], $espera['desde'], $espera['pessoa'], $espera['por']]
        );
        // It is still on HR's list, which says since when.
        $this->assertSame([['2099-01-11 10:00:00']], [array_column($this->s->duplicatas->pendentes($this->rh)['pares'], 'espera_desde')]);

        // The page tells her that this is about joining, before she presses anything.
        $lido = $this->s->contas->lerLink($segredo, self::conta($this->conta, 'ana'));
        $this->assertSame([false, true], [$lido['ja_conectada'], $lido['tem_cadastro']]);
        $this->assertFalse($this->estaoJuntas(), 'reading a link does nothing');

        $this->assertSame($this->velha, $this->abrir($segredo));
        $this->assertTrue($this->estaoJuntas());
        $this->assertSame($this->conta, $this->s->pessoas->contaForum($this->velha));
        $this->assertSame(['mesma', $this->rh->getUserId(), null], array_values($this->banco->linha('SELECT decisao, decidido_por, espera_conta FROM pessoa_duplicata')));
        $this->assertSame($this->velha, $this->abrir($segredo), 'pressed twice');
    }

    /** It does not matter which record HR keeps: the account is new to the old one, so the link goes to the old address. */
    public function testWhicheverRecordStays(): void
    {
        $this->assertTrue($this->mesma($this->nova)['espera']);
        $this->enviarFila();
        $this->assertSame(['antigo'], $this->para());
        $this->assertSame($this->nova, $this->abrir($this->carteiro->segredo()));
        $this->assertSame([$this->nova, $this->velha], $this->s->pessoas->registros($this->velha));
    }

    /** Neither has a forum account, so nobody would see anything new: joined at once, and no e-mail goes. */
    public function testTwoRecordsWithoutAnAccountAreJoinedAtOnce(): void
    {
        $outra = $this->antiga('outra@exemplo.invalid');
        $this->s->pessoas->apontarDuplicata($this->velha, $outra, ['nome']);
        $r = $this->mesma($this->velha, $this->par($this->velha, $outra));
        $this->assertSame([true, false], [$r['feito'], $r['espera']], $r['texto']);
        $this->assertSame([$this->velha, $outra], $this->s->pessoas->registros($outra));
        $this->assertSame([], $this->enviarFila());
    }

    /**
     * Both have an account, and the one of the record that stays goes on. It
     * is that one that has to open the link. Opened with the account of the
     * record that goes, it proves nothing: that one had the record already.
     */
    public function testWithTwoAccountsTheOneThatStaysHasToOpenIt(): void
    {
        $segunda = $this->s->contas->criar(self::conta(900800, 'ana2'), 'Ana Teste', 'ZZEXEMPLO');
        $this->esvaziarFila();
        $r = $this->mesma($this->nova, $this->par($this->nova, $segunda));
        $this->assertTrue($r['espera'], $r['texto']);
        $this->assertTrue($this->s->duplicatas->confirmacao($this->par($this->nova, $segunda))['espera']['duas_contas']);
        $this->enviarFila();
        $this->assertSame(['ana2'], $this->para());
        $this->assertSame($segunda, $this->abrir($this->carteiro->segredo(), 900800), 'their own record, as before');
        $this->assertNotSame($this->nova, $this->s->pessoas->sobrevivente($segunda));
        $this->assertSame($this->nova, $this->abrir($this->carteiro->segredo()));
        $this->assertSame([$this->nova, $segunda], $this->s->pessoas->registros($segunda));
        $this->assertNull($this->s->pessoas->porConta(900800), 'one person has one account');
    }

    // ------------------------------------------------------------------ already proved

    /**
     * She found an old link first: her account opened it, and only then HR
     * looks at the pair. By itself this joins nothing. When HR says "the same
     * person" there is nothing left to ask.
     */
    public function testWhenThePersonProvesFirstHrDecidesLater(): void
    {
        $this->s->contas->pedirLink('antigo@exemplo.invalid', 'ZZEXEMPLO');
        $this->enviarFila();
        $segredo = $this->carteiro->segredo();
        $this->assertNull($this->abrir($segredo), 'null: HR has to decide');
        $this->assertFalse($this->estaoJuntas());
        $this->assertNull($this->abrir($segredo), 'the same answer when she presses again');

        $r = $this->mesma();
        $this->assertSame([true, false], [$r['feito'], $r['espera']], $r['texto']);
        $this->assertTrue($this->estaoJuntas());
    }

    /** The old record has the very address that the forum confirmed for her account. That is the proof, and no link goes. */
    public function testTheSameAddressConfirmedByTheForumIsEnough(): void
    {
        $this->s->pessoas->adicionarEmail($this->velha, 'ana@exemplo.invalid');
        $this->assertFalse($this->mesma()['espera']);
        $this->assertTrue($this->estaoJuntas());
        $this->assertSame([], $this->enviarFila());
    }

    /** The same address, and the forum never confirmed it: anybody may write any address there, so the link goes. */
    public function testTheSameAddressNotConfirmedIsNotEnough(): void
    {
        $this->banco->executar('UPDATE pessoa_email SET confirmado_em = NULL WHERE pessoa_id = ?', [$this->nova]);
        $this->s->pessoas->adicionarEmail($this->velha, 'ana@exemplo.invalid');
        $this->assertTrue($this->mesma()['espera']);
    }

    /**
     * The proof is about one account and one address. After HR gave the old
     * record another address, or after another account took the place of the
     * first one, a link opened before counts for nothing.
     */
    public function testAProofStopsCountingWhenTheAddressOrTheAccountChanges(): void
    {
        $this->s->contas->pedirLink('antigo@exemplo.invalid', 'ZZEXEMPLO');
        $this->enviarFila();
        $this->abrir($this->carteiro->segredo());
        $provou = fn(int $conta): bool => $this->s->duplicatas->confirmacao($this->par())['pergunta'][$this->velha] === null;
        $this->assertTrue($provou($this->conta));

        // Another account.
        $this->banco->executar('UPDATE pessoa SET forum_user_id = 900801 WHERE pessoa_id = ?', [$this->nova]);
        $this->assertFalse($provou(900801));
        $this->banco->executar('UPDATE pessoa SET forum_user_id = ? WHERE pessoa_id = ?', [$this->conta, $this->nova]);
        $this->assertTrue($provou($this->conta));

        // Another address, also when the one she proved stays on the record.
        $this->clock->moveTo('2099-01-12 10:00:00');
        $this->s->pessoas->adicionarEmail($this->velha, 'mais-um@exemplo.invalid');
        $this->assertFalse($provou($this->conta));
    }

    /** Joined and separated again: what she proved before is forgotten, so a second join asks again. */
    public function testSeparatingForgetsTheProof(): void
    {
        $this->abrir($this->mandado());
        $this->assertTrue($this->estaoJuntas());
        $this->s->duplicatas->separar($this->codigo($this->nova), $this->rh);
        $this->banco->executar('UPDATE pessoa_duplicata SET decisao = NULL'); // As when both turn out to use one CPF.
        $this->assertTrue($this->mesma()['espera']);
    }

    // ------------------------------------------------------------------ where the link goes

    /** An address that the account itself brought to the old record proves nothing about that record: the link goes to the other one. */
    public function testNeverToAnAddressThatTheAccountBrought(): void
    {
        $this->s->pessoas->adicionarEmail($this->velha, 'ana@exemplo.invalid', $this->conta);
        $this->s->pessoas->tornarPrincipal($this->velha, 'ana@exemplo.invalid');
        $this->mandado();
        $this->assertSame(['antigo'], $this->para());
    }

    /** No address at all: the pair waits for HR to write one, and the link goes there. */
    public function testARecordWithoutAnAddress(): void
    {
        $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ?', [$this->velha]);
        $r = $this->mesma();
        $this->assertTrue($r['espera'], $r['texto']);
        $this->assertStringContainsString('não tem e-mail', $r['texto']);
        $this->assertSame([ConfirmacaoUniao::SEM_ENDERECO, null], [$this->espera()['estado'], $this->espera()['email']]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->duplicatas->reenviar($this->par(), $this->rh));

        $this->assertTrue($this->s->duplicatas->corrigirEmail($this->par(), 'de-hoje@exemplo.invalid', 'Ligou para o RH', $this->rh, 'ZZEXEMPLO')['espera']);
        $this->enviarFila();
        $this->assertSame(['de-hoje'], $this->para());
        $this->assertSame($this->velha, $this->abrir($this->carteiro->segredo()));
    }

    /**
     * The address is old. HR writes the one of today, with the rules of
     * "Corrigir o e-mail": the old one is told, and the link sent there stops
     * working. When she proved the new address before, the two are joined
     * right away.
     */
    public function testCorrectingTheAddressWhileThePairWaits(): void
    {
        $antes = $this->mandado();
        $this->carteiro->enviados = [];
        $this->s->duplicatas->corrigirEmail($this->par(), 'de-hoje@exemplo.invalid', 'Ligou para o RH', $this->rh, 'ZZEXEMPLO');
        $this->enviarFila();
        $para = $this->para();
        sort($para);
        $this->assertSame(['antigo', 'de-hoje'], $para);
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->abrir($antes));

        $r = $this->s->duplicatas->corrigirEmail($this->par(), 'ana@exemplo.invalid', 'Usa o mesmo do fórum', $this->rh, 'ZZEXEMPLO');
        $this->assertFalse($r['espera'], $r['texto']);
        $this->assertTrue($this->estaoJuntas());
    }

    // ------------------------------------------------------------------ while it waits

    /** Two days later the link is too old, and the pair says so. HR sends another one: at most three to one address in a day. */
    public function testAnExpiredLinkAndAnotherOne(): void
    {
        $velho = $this->mandado();
        $this->clock->moveTo('2099-01-14 10:00:00');
        $this->assertSame(ConfirmacaoUniao::VENCIDO, $this->espera()['estado']);
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->abrir($velho));
        for ($i = 0; $i < 3; $i++) {
            $this->s->duplicatas->reenviar($this->par(), $this->rh);
            $this->assertSame(ConfirmacaoUniao::NA_FILA, $this->espera()['estado']);
            $this->assertSame(['enviado' => 1], $this->enviarFila());
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->s->duplicatas->reenviar($this->par(), $this->rh));
        $this->assertSame([ConfirmacaoUniao::ENVIADO, '2099-01-16 10:00:00'], [$this->espera()['estado'], $this->espera()['vale_ate']]);
        $this->assertSame($this->velha, $this->abrir($this->carteiro->segredo()));
    }

    /** HR gives up. The link that went stops working, one still in the queue does not go, and the pair is to be decided again. */
    public function testGivingUp(): void
    {
        $segredo = $this->mandado();
        $this->s->duplicatas->reenviar($this->par(), $this->rh);
        $this->s->duplicatas->desistir($this->par(), $this->rh);
        $this->assertNull($this->espera());
        $this->assertSame([null], array_column($this->s->duplicatas->pendentes($this->rh)['pares'], 'espera_desde'));
        $this->assertSame(['cancelado' => 1], $this->enviarFila());
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->abrir($segredo));
        $this->assertFalse($this->estaoJuntas());
        $this->recusa(Recusado::ESTADO, fn() => $this->s->duplicatas->desistir($this->par(), $this->rh));

        // "Two people" also ends the waiting, by itself.
        $this->carteiro->enviados = [];
        $segredo = $this->mandado();
        $this->s->duplicatas->decidir([['par' => $this->par(), 'decisao' => Duplicatas::DIFERENTE, 'fica' => '']], $this->rh, true);
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->abrir($segredo));
    }

    /** A second "the same person" is refused while the first one waits, so nobody sends a pile of e-mails by loading a file twice. */
    public function testDecidingTwiceSendsOneLink(): void
    {
        $this->mandado();
        $r = $this->mesma($this->nova);
        $this->assertFalse($r['feito']);
        $this->assertStringContainsString('já espera', $r['texto']);
        $this->assertSame([], $this->enviarFila());
    }

    /**
     * The link is opened by an account that has no record: the old record is
     * theirs, as with any link of ours. What HR had decided was about
     * somebody else, so the pair is on the list again.
     */
    public function testOpenedByAnAccountWithoutARecord(): void
    {
        $segredo = $this->mandado();
        $this->assertSame($this->velha, $this->abrir($segredo, 900802));
        $this->assertSame(900802, $this->s->pessoas->contaForum($this->velha));
        $this->assertFalse($this->estaoJuntas());
        $this->assertNull($this->espera());
        $this->assertCount(1, $this->s->duplicatas->pendentes($this->rh)['pares']);
    }

    // ------------------------------------------------------------------ what HR chose is still checked

    /**
     * Two CPFs are two people. That is said when HR presses the button, before
     * anything goes to the person.
     */
    public function testWhatWouldBeRefusedIsRefusedBeforeTheLink(): void
    {
        $this->s->cpf->guardar($this->velha, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($this->nova, self::cpf('321321321'), 'manual');
        $this->assertFalse($this->mesma()['feito']);
        $this->assertNull($this->espera());
        $this->assertSame([], $this->enviarFila());

        // HR checked with her that one number is wrong. It is deleted only when she confirms.
        $r = $this->s->duplicatas->decidir([['par' => $this->par(), 'decisao' => Duplicatas::MESMA_CPF_ERRADO, 'fica' => $this->codigo($this->velha)]], $this->rh, true)[0];
        $this->assertTrue($r['espera'], $r['texto']);
        $this->assertSame([$this->nova], $this->s->cpf->buscar(self::cpf('321321321')));
        $this->enviarFila();
        $this->abrir($this->carteiro->segredo());
        $this->assertSame([], $this->s->cpf->buscar(self::cpf('321321321')));
    }

    /**
     * Between the button and the link, something changed: a second CPF, or the
     * person of HR lost their role. Then nobody guesses. She did confirm, and
     * that is kept, but the pair goes back to HR.
     */
    public function testIfItIsNotPossibleAnyMoreThePairGoesBackToHr(): void
    {
        $segredo = $this->mandado();
        $this->s->cpf->guardar($this->velha, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($this->nova, self::cpf('321321321'), 'manual');
        $this->assertNull($this->abrir($segredo));
        $this->assertSame([false, null], [$this->estaoJuntas(), $this->espera()]);
        $this->s->cpf->apagar($this->nova);
        $this->assertFalse($this->mesma()['espera'], 'she confirmed it already');
        $this->assertTrue($this->estaoJuntas());
    }

    public function testWhoeverDecidedMustStillBeAllowedTo(): void
    {
        $admin = $this->rh;
        $this->s->registroCadastro->criar('ZZEXEMPLO', $this->nova, EstadoCadastro::EM_ANALISE, 'pessoa');
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $segredo = $this->mandado();
        $papel = (int) $this->banco->valor('SELECT grant_id FROM user_role WHERE user_id = ? AND revoked_at IS NULL', [$this->rh->getUserId()]);
        Authorization::services()->granting->revoke((int) $admin->getUserId(), $papel);
        $this->assertNull($this->abrir($segredo));
        $this->assertSame([false, null], [$this->estaoJuntas(), $this->espera()]);
    }

    /** An administrator took this account off the old record for good. Joining the two would give it back. */
    public function testAnAccountTakenOffForGoodDoesNotComeBackByJoining(): void
    {
        $this->banco->inserir('pessoa_conta_mudanca', ['pessoa_id' => $this->velha, 'acao' => 'separada', 'meio' => 'rh', 'forum_user_id' => $this->conta, 'motivo' => 'Teste', 'criado_em' => '2099-01-10 09:00:00']);
        $r = $this->mesma();
        $this->assertSame([false, false], [$r['feito'], $r['espera']]);
        $this->assertSame([], $this->enviarFila());
    }

    /** HR did not write the text of the link's e-mail yet: they read which one to write, and nothing waits for a message that cannot go. */
    public function testWithoutTheTextOfTheEmail(): void
    {
        $this->banco->executar('DELETE FROM voluntario_email WHERE modelo_id IN (SELECT modelo_id FROM voluntario_email_modelo WHERE codigo = ?)', [Modelos::LINK_CONTA]);
        $this->banco->executar('DELETE FROM voluntario_email_modelo WHERE codigo = ?', [Modelos::LINK_CONTA]);
        $r = $this->mesma();
        $this->assertFalse($r['feito']);
        $this->assertStringContainsString('Link para entrar', $r['texto']);
        $this->assertNull($this->espera());
    }

    // ------------------------------------------------------------------ what was kept for the next event

    /**
     * "Guardar para o próximo evento" keeps what somebody cannot eat. After a
     * join it is deleted from both records, and HR reads that: she is asked
     * again. While the pair waits, nothing is deleted.
     */
    public function testWhatWasKeptForTheNextEventIsDeleted(): void
    {
        $texto = (int) $this->banco->valor('SELECT MIN(texto_id) FROM voluntario_texto');
        foreach ([$this->velha, $this->nova] as $id) {
            $this->banco->inserir('voluntario_sigilosa_guardada', ['pessoa_id' => $id, 'programa_id' => 'ZZEXEMPLO', 'pergunta_codigo' => 'dieta', 'texto_id' => $texto, 'valor_cifrado' => 'x', 'criado_em' => '2099-01-10 09:00:00']);
        }
        $segredo = $this->mandado();
        $this->assertSame(2, $this->quantas('voluntario_sigilosa_guardada'));
        $this->abrir($segredo);
        $this->assertSame(0, $this->quantas('voluntario_sigilosa_guardada'));

        // The same when they are joined at once: the answer says so.
        [$um, $dois] = [$this->antiga('um@exemplo.invalid'), $this->antiga('dois@exemplo.invalid')];
        $this->s->pessoas->apontarDuplicata($um, $dois, ['nome']);
        $this->banco->inserir('voluntario_sigilosa_guardada', ['pessoa_id' => $dois, 'programa_id' => 'ZZEXEMPLO', 'pergunta_codigo' => 'dieta', 'texto_id' => $texto, 'valor_cifrado' => 'x', 'criado_em' => '2099-01-10 09:00:00']);
        $r = $this->mesma($um, $this->par($um, $dois));
        $this->assertTrue($r['guardadas']);
        $this->assertStringContainsString('próximo evento', $r['texto']);
        $this->assertSame(0, $this->quantas('voluntario_sigilosa_guardada'));
    }

    /** Any link of ours shows that she reads that mailbox: an invitation to an event does as well. */
    public function testAnInvitationIsAProofToo(): void
    {
        $this->mandado();
        $emailId = (int) $this->s->pessoas->emailPrincipal($this->velha)['email_id'];
        $convite = $this->s->links->criar($this->velha, $emailId, Links::CONVITE, $this->campanha)['segredo'];
        $this->assertSame($this->velha, $this->abrir($convite));
        $this->assertTrue($this->estaoJuntas());
    }
}
