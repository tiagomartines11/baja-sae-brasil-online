<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Model\User;
use Baja\Pessoa\Links;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\InscricaoDbTestCase;
use Baja\Voluntario\SigilosasGuardadas;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which forum account is which person (BAJAAPP-119).
 *
 * BACKGROUND
 *
 * The old spreadsheets brought hundreds of people into the system. When one
 * of them signs in with a forum account, the system should find their record.
 * Getting it wrong shows one person's data to another, so it only happens by
 * itself when the forum made the account prove the address, and exactly one
 * person has it. Otherwise a one-time link is sent to the address on file.
 */
#[Group('voluntarios')]
final class ContasTest extends InscricaoDbTestCase
{
    /** Somebody from the old spreadsheets: a record, an address, no account. */
    private function antiga(string $nome, string $email): int
    {
        $id = $this->pessoa($nome);
        $this->s->pessoas->adicionarEmail($id, $email);
        return $id;
    }

    /** Somebody of HR who decides about everybody, also about a record with no tie to a program yet. */
    private function rh(): User
    {
        return $this->usuarioCom('rh', 'platform_admin', ScopeNode::platform());
    }

    /** Asks for the link and reads it in the e-mail. */
    private function link(string $email): string
    {
        $this->s->contas->pedirLink($email, 'ZZEXEMPLO');
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        return $this->carteiro->segredo();
    }

    /**
     * Bia forwards her invitation to Caio. Signed in, he sees that it was
     * sent to "Bia", first name only, and nothing is connected by looking.
     * When it is used, cancelled, too old or invented, the answer is the same
     * for him: nothing. Bia, who used it, is told that it is already hers.
     */
    public function testReadingALinkDoesNotUseIt(): void
    {
        $bia = $this->s->pessoas->criar(['nome' => 'Bia Sobrenome Teste', 'telefone' => '11 95555-5555'], 'importacao');
        $this->s->pessoas->adicionarEmail($bia, 'bia@exemplo.invalid');
        $segredo = $this->link('bia@exemplo.invalid');
        [$caio, $daBia] = [self::conta(21, 'caio'), self::conta(20, 'bia', email: 'outro@exemplo.invalid')];
        $this->assertSame(['finalidade' => 'conta', 'ja_conectada' => false, 'campanha' => null, 'primeiro_nome' => 'Bia'], $this->s->contas->lerLink($segredo, $caio));
        $this->assertNull($this->s->pessoas->contaForum($bia));
        $this->assertNull($this->s->contas->lerLink(str_repeat('x', 43), $caio));

        $this->assertSame($bia, $this->s->contas->usarLink($segredo, $daBia, 'ZZEXEMPLO'));
        $this->assertNull($this->s->contas->lerLink($segredo, $caio));
        $this->assertTrue($this->s->contas->lerLink($segredo, $daBia)['ja_conectada']);

        $this->s->contas->desconectar($bia, 'Teste', $this->rh());
        $this->esvaziarFila();
        $this->clock->moveTo('2099-01-10 11:00:00');
        $novo = $this->link('bia@exemplo.invalid');
        $this->clock->moveTo('2099-01-12 11:00:00');
        $this->assertNull($this->s->contas->lerLink($novo, $caio), 'two days later it has expired');
    }

    /**
     * Bia is in the spreadsheets as bia@. The forum confirmed that account 7
     * owns bia@. She signs in: connected, told by e-mail, and logged. The
     * second time nothing new happens. No judge-area login is created.
     */
    public function testAConfirmedAddressConnectsByItself(): void
    {
        $logins = $this->quantas('user');
        $bia = $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $conta = self::conta(7, 'bia');

        $this->assertSame(['pessoa_id' => $bia, 'conectada_agora' => true], $this->s->contas->entrar($conta, 'ZZEXEMPLO'));
        $this->assertSame(['pessoa_id' => $bia, 'conectada_agora' => false], $this->s->contas->entrar($conta, 'ZZEXEMPLO'));

        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertStringContainsString('ligada ao seu cadastro', $this->carteiro->enviados[0]['assunto']);
        $this->assertSame([['conectada', 'email', 7]], array_map('array_values', $this->banco->linhas('SELECT acao, meio, forum_user_id FROM pessoa_conta_mudanca WHERE pessoa_id = ?', [$bia])));
        $this->assertSame($logins, $this->quantas('user'));
    }

    /**
     * Four doubts, one answer: null, "we cannot tell who you are". The page
     * says the same in all of them, so nobody learns whether an address is on
     * file.
     */
    public function testAnyDoubtConnectsNobody(): void
    {
        $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $this->antiga('Caio Teste', 'casal@exemplo.invalid');
        $this->antiga('Duda Teste', 'casal@exemplo.invalid');
        $ja = $this->antiga('Eva Teste', 'eva@exemplo.invalid');
        $this->s->contas->entrar(self::conta(8, 'eva'), 'ZZEXEMPLO');

        $this->assertNull($this->s->contas->entrar(self::conta(20, 'zeca'), 'ZZEXEMPLO'), 'nobody has this address');
        $this->assertNull($this->s->contas->entrar(self::conta(21, 'bia', confirmada: false), 'ZZEXEMPLO'), 'the forum never checked it');
        $this->assertNull($this->s->contas->entrar(self::conta(22, 'casal'), 'ZZEXEMPLO'), 'two people have it');
        $this->assertNull($this->s->contas->entrar(self::conta(23, 'outra', email: 'eva@exemplo.invalid'), 'ZZEXEMPLO'), 'Eva already has an account');
        $this->assertSame(8, $this->s->pessoas->contaForum($ja));
        $this->assertSame(1, $this->quantas('pessoa', 'forum_user_id IS NOT NULL'));
    }

    /**
     * The forum did not always make people confirm their address. The example
     * says "since 17 March 2017": an account made the day before, or whose
     * day is not known, connects by the link only, and its address is not
     * marked as confirmed. With no date set, no account connects by itself.
     */
    public function testAnAccountFromBeforeTheForumAsked(): void
    {
        $bia = $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $this->assertNull($this->s->contas->entrar(self::conta(7, 'bia', criadaEm: '2017-03-16'), 'ZZEXEMPLO'));
        $this->assertNull($this->s->contas->entrar(new \Baja\Pessoa\ContaForum(7, 'bia', 'bia@exemplo.invalid', true), 'ZZEXEMPLO'));
        $this->s->contas->usarLink($this->link('bia@exemplo.invalid'), self::conta(7, 'bia', email: 'nova@exemplo.invalid', criadaEm: '2017-03-16'), 'ZZEXEMPLO');
        $this->assertNull($this->banco->valor("SELECT confirmado_em FROM pessoa_email WHERE pessoa_id = ? AND email = 'nova@exemplo.invalid'", [$bia]));

        $caio = $this->antiga('Caio Teste', 'caio@exemplo.invalid');
        $this->banco->executar("UPDATE voluntario_programa SET contas_confirmadas_desde = NULL WHERE programa_id = 'ZZEXEMPLO'");
        $this->assertNull($this->s->contas->entrar(self::conta(8, 'caio'), 'ZZEXEMPLO'));
        $this->banco->executar("UPDATE voluntario_programa SET contas_confirmadas_desde = '2017-03-17' WHERE programa_id = 'ZZEXEMPLO'");
        $this->assertSame($caio, $this->s->contas->entrar(self::conta(8, 'caio', criadaEm: '2017-03-17'), 'ZZEXEMPLO')['pessoa_id']);
    }

    /** jose@ is on file, and somebody registers josé@ in the forum: another mailbox, another person. */
    public function testAnAccentIsNotTheSameAddress(): void
    {
        $this->antiga('José Teste', 'jose@exemplo.invalid');
        $this->assertNull($this->s->contas->entrar(self::conta(9, 'jose', email: 'josé@exemplo.invalid'), 'ZZEXEMPLO'));
    }

    /**
     * The forum does not confirm addresses. Bia asks for a link, which goes to
     * the address on file, and opens it signed in. Opening it again with the
     * same account is harmless. With another account it is refused, with the
     * same words as a link that never existed.
     */
    public function testTheLinkConnects(): void
    {
        $bia = $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $segredo = $this->link('BIA@exemplo.invalid');
        $this->assertSame('bia@exemplo.invalid', $this->carteiro->enviados[0]['para']);
        $this->assertStringNotContainsString('Bia Teste', $this->carteiro->enviados[0]['corpo'], 'whoever asked may not be her');
        $this->assertSame(0, $this->quantas('pessoa_link', "token_hash = '$segredo'"), 'the secret itself is not stored');

        $conta = self::conta(10, 'biaforum', confirmada: false);
        $this->assertSame($bia, $this->s->contas->usarLink($segredo, $conta, 'ZZEXEMPLO'));
        $this->assertSame($bia, $this->s->contas->usarLink($segredo, $conta, 'ZZEXEMPLO'));

        $usado = $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($segredo, self::conta(11, 'intrusa'), 'ZZEXEMPLO'));
        $inventado = $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink(str_repeat('x', 43), self::conta(11, 'intrusa'), 'ZZEXEMPLO'));
        $this->assertSame($inventado->getMessage(), $usado->getMessage());
        $this->assertSame(10, $this->s->pessoas->contaForum($bia));
        // The address the link went to is proved; the forum's own is not.
        $this->assertSame(['bia@exemplo.invalid'], $this->banco->coluna('SELECT email FROM pessoa_email WHERE pessoa_id = ? AND confirmado_em IS NOT NULL', [$bia]));
    }

    /** A link lasts two days, and can be cancelled. Then it is refused like any other bad one. */
    public function testAnExpiredOrCancelledLink(): void
    {
        $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $segredo = $this->link('bia@exemplo.invalid');
        $this->clock->moveTo('2099-01-12 10:00:01');
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($segredo, self::conta(10, 'bia'), 'ZZEXEMPLO'));

        $segredo = $this->link('bia@exemplo.invalid');
        $this->s->links->cancelar((int) $this->s->links->ler($segredo)['link_id']);
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($segredo, self::conta(10, 'bia'), 'ZZEXEMPLO'));
        $this->assertSame(0, $this->quantas('pessoa', 'forum_user_id IS NOT NULL'));
    }

    /**
     * Asking for an unknown address, for one two people share, or for one that
     * already has an account sends nothing and says nothing. Asking ten times
     * for a known one sends one e-mail.
     */
    public function testAskingForALinkGivesNothingAway(): void
    {
        foreach (['Caio', 'Duda'] as $nome) {
            $this->antiga("$nome Teste", 'casal@exemplo.invalid');
        }
        $this->antiga('Eva Teste', 'eva@exemplo.invalid');
        $this->s->contas->entrar(self::conta(8, 'eva'), 'ZZEXEMPLO');
        $this->esvaziarFila();
        foreach (['ninguem@exemplo.invalid', 'casal@exemplo.invalid', 'eva@exemplo.invalid'] as $email) {
            $this->s->contas->pedirLink($email, 'ZZEXEMPLO');
        }
        $this->assertSame([], $this->enviarFila());

        $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        for ($i = 0; $i < 10; $i++) {
            $this->s->contas->pedirLink('bia@exemplo.invalid', 'ZZEXEMPLO');
        }
        $this->assertSame(['enviado' => 1], $this->enviarFila());
    }

    /**
     * People type with a phone, and it adds spaces. "Já fui voluntário" reads
     * the address as the profile does, so the same one works in both. What is
     * not an address gets an answer, which says nothing about who is on file.
     */
    public function testTheAddressIsReadAsInTheProfile(): void
    {
        $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $this->s->contas->pedirLink(' Bia@ Exemplo.invalid ', 'ZZEXEMPLO');
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame('bia@exemplo.invalid', $this->carteiro->enviados[0]['para']);
        foreach (['isto não é um e-mail', 'bia@', ''] as $ruim) {
            $this->assertSame(['email'], array_keys($this->errosDe(fn() => $this->s->contas->pedirLink($ruim, 'ZZEXEMPLO'))));
        }
    }

    /**
     * Ana signed up as new, forgetting that she is in the spreadsheets. Later
     * she opens a link sent to her old address. Her account already has a
     * person, so nothing is joined by itself: it is refused, and the pair goes
     * to HR's list of possible duplicates.
     */
    public function testALinkForSomebodyElsesAccountGoesToHr(): void
    {
        $velha = $this->antiga('Ana Antiga', 'ana.velha@exemplo.invalid');
        $nova = $this->s->contas->criar(self::conta(12, 'ana'), 'Ana Nova', 'ZZEXEMPLO');
        $this->esvaziarFila();
        $segredo = $this->link('ana.velha@exemplo.invalid');

        $this->recusa(Recusado::CONTA_EM_USO, fn() => $this->s->contas->usarLink($segredo, self::conta(12, 'ana'), 'ZZEXEMPLO'));

        $this->assertNull($this->s->pessoas->contaForum($velha));
        $this->assertSame(1, $this->quantas('pessoa_duplicata', "pessoa_a_id = $velha AND pessoa_b_id = $nova"));
    }

    /**
     * "I am new", from somebody who has the name of one person and the address
     * of two others. They get a record of their own, and HR gets the pairs.
     * Twice is one record.
     */
    public function testSomebodyNew(): void
    {
        $mesmoNome = $this->antiga('Bia Téste', 'x@exemplo.invalid');
        $mesmoEmail = $this->antiga('Caio Teste', 'casal@exemplo.invalid');
        $conta = self::conta(13, 'casal', confirmada: false);

        $id = $this->s->contas->criar($conta, 'Bia Teste', 'ZZEXEMPLO');

        $this->assertSame($id, $this->s->contas->criar($conta, 'Bia Teste', 'ZZEXEMPLO'));
        $this->assertNotContains($id, [$mesmoNome, $mesmoEmail]);
        $this->assertEquals([[$mesmoNome, 'nome'], [$mesmoEmail, 'email']], array_map('array_values', $this->banco->linhas('SELECT pessoa_a_id, sinais FROM pessoa_duplicata WHERE pessoa_b_id = ? ORDER BY 1', [$id])));
        $this->assertSame([], $this->enviarFila(), 'they did it themselves: nothing to tell them');
    }

    /**
     * The program is not ready: nobody may register yet. Bia, who already has
     * a record with this account, is not registering. Pressing the button
     * again gives her the same record, as always. Caio has none, and gets none.
     */
    public function testBeforeTheProgramIsReadyOnlyWhoIsAlreadyThere(): void
    {
        $daBia = self::conta(14, 'bia');
        $bia = $this->s->contas->criar($daBia, 'Bia Teste', 'ZZEXEMPLO');
        $this->banco->executar("DELETE FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $pessoas = $this->quantas('pessoa');

        $this->assertSame($bia, $this->s->contas->criar($daBia, 'Bia Teste', 'ZZEXEMPLO'));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->contas->criar(self::conta(15, 'caio'), 'Caio Teste', 'ZZEXEMPLO'));
        $this->assertSame($pessoas, $this->quantas('pessoa'));
    }

    /**
     * HR connected the wrong account and takes it away. The address is still
     * the same, but it does not connect again by itself. A link sent before is
     * dead, and so is the one in an invitation that went out while the account
     * was connected. A new link works.
     */
    public function testHrTakesAnAccountAway(): void
    {
        $bia = $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $segredo = $this->link('bia@exemplo.invalid');
        $conta = self::conta(14, 'bia');
        $rh = $this->rh();
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->contas->conectar($bia, $conta, '  ', $rh, 'ZZEXEMPLO'));
        $this->s->contas->conectar($bia, $conta, 'Pediu por telefone', $rh, 'ZZEXEMPLO');
        $this->recusa(Recusado::CONTA_EM_USO, fn() => $this->s->contas->conectar($bia, self::conta(15, 'x'), 'Outra', $rh, 'ZZEXEMPLO'));

        $doConvite = $this->s->links->criar($bia, (int) $this->s->pessoas->emailPrincipal($bia)['email_id'], Links::CONVITE, $this->campanha)['segredo'];

        $this->s->contas->desconectar($bia, 'Era outra pessoa', $rh);

        $this->assertNull($this->s->contas->entrar($conta, 'ZZEXEMPLO'));
        foreach ([$segredo, $doConvite] as $velho) {
            $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($velho, $conta, 'ZZEXEMPLO'));
        }
        $this->assertSame(['Pediu por telefone', 'Era outra pessoa'], $this->banco->coluna('SELECT motivo FROM pessoa_conta_mudanca WHERE pessoa_id = ? ORDER BY mudanca_id', [$bia]));
        $this->clock->moveTo('2099-01-10 11:00:00');
        $this->esvaziarFila();
        $this->assertSame($bia, $this->s->contas->usarLink($this->link('bia@exemplo.invalid'), $conta, 'ZZEXEMPLO'));
    }

    /**
     * An account that is connected sees everything on the person's page. So
     * only who may approve people connects and disconnects: Gil, who only
     * manages them, may not, and neither may HR of another program.
     */
    public function testOnlyWhoMayApproveConnectsAnAccount(): void
    {
        $bia = $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $this->s->ficha->declararParticipacoes($bia, 'ZZEXEMPLO', 1, '2099-01-01'); // Her tie to the program.
        $conta = self::conta(24, 'bia');
        $gil = $this->usuarioCom('gil', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $deFora = $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'));
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        foreach ([$gil, $deFora] as $quem) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->contas->conectar($bia, $conta, 'Pediu', $quem, 'ZZEXEMPLO'));
        }
        $this->assertNull($this->s->pessoas->contaForum($bia));

        $this->s->contas->conectar($bia, $conta, 'Pediu', $rh, 'ZZEXEMPLO');
        foreach ([$gil, $deFora] as $quem) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->contas->desconectar($bia, 'Engano', $quem));
        }
        $this->assertSame($conta->id, $this->s->pessoas->contaForum($bia));
        $this->s->contas->desconectar($bia, 'Engano', $rh);
        $this->assertNull($this->s->pessoas->contaForum($bia));
    }

    /**
     * Bia asked to keep her diet for the next event, and only her own page
     * shows it. HR might pick the wrong account, so each of the two changes
     * deletes it. One that is refused deletes nothing.
     */
    public function testAWrongConnectionShowsNoKeptDiet(): void
    {
        $this->s->retencao->definir(SigilosasGuardadas::RETENCAO, 365, null);
        $rh = $this->rh();
        $guardar = function (int $candidatura): void {
            $item = $this->item('alimentacao');
            $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], ['restricao' => ['valor' => ['gluten'], 'consentimento' => true]], true);
        };
        $candidatura = $this->selecionada('Bia Teste');
        $bia = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Bia Teste'");

        $guardar($candidatura);
        $this->recusa(Recusado::CONTA_EM_USO, fn() => $this->s->contas->conectar($bia, self::conta(25, 'x'), 'Engano', $rh, 'ZZEXEMPLO'));
        $this->assertTrue($this->s->guardadas->tem($bia));
        $this->s->contas->desconectar($bia, 'Era outra pessoa', $rh);
        $this->assertFalse($this->s->guardadas->tem($bia));

        $guardar($candidatura);
        $this->s->contas->conectar($bia, self::conta(25, 'x'), 'Agora sim', $rh, 'ZZEXEMPLO');
        $this->assertFalse($this->s->guardadas->tem($bia));
    }

    /** Bia changes her address in the forum. From her next visit on, we write to the new one. The old one stays on file. */
    public function testWeWriteToTheForumsAddress(): void
    {
        $bia = $this->antiga('Bia Teste', 'bia@exemplo.invalid');
        $this->s->contas->entrar(self::conta(16, 'bia'), 'ZZEXEMPLO');
        $this->s->contas->entrar(self::conta(16, 'bia', email: 'nova@exemplo.invalid'), 'ZZEXEMPLO');
        $this->assertSame('nova@exemplo.invalid', $this->s->pessoas->emailPrincipal($bia)['email']);
        $this->assertSame(2, $this->quantas('pessoa_email', "pessoa_id = $bia"));
        $this->assertSame(1, $this->quantas('pessoa_email', "pessoa_id = $bia AND principal = 1"));
    }

    /** Joana is already a judge. The login is of her account, so her person points at it, even if she has another name on the forum now. */
    public function testAnExistingLoginOfTheSameAccount(): void
    {
        $login = $this->user('joana');
        $conta = (int) $this->banco->valor('SELECT forum_user_id FROM user WHERE user_id = ?', [$login]);
        $joana = $this->s->contas->criar(self::conta($conta, 'joana_nova'), 'Joana Teste', 'ZZEXEMPLO');
        $this->assertSame($login, (int) $this->banco->valor('SELECT user_id FROM pessoa WHERE pessoa_id = ?', [$joana]));
    }

    /** Somebody else has that name on the forum. It is another account, so it is not their login. */
    public function testALoginOfTheSameNameIsNotTheirs(): void
    {
        $this->user('joana');
        $outra = $this->s->contas->criar(self::conta(18, 'zzrbac_joana'), 'Joana Outra', 'ZZEXEMPLO');
        $this->assertNull($this->banco->valor('SELECT user_id FROM pessoa WHERE pessoa_id = ?', [$outra]));
    }
}
