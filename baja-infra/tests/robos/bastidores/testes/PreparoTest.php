<?php
declare(strict_types=1);

namespace Robos\Testes;

use Baja\Auth\UserAccounts;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\RbacServices;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\SystemClock;
use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;
use Baja\Tests\Voluntario\CarteiroDeTeste;
use Robos\Entregador;
use Robos\Limpeza;
use Robos\Robo;
use RuntimeException;

/** Before the robots arrive: is what they find right, and does it refuse when it should? */
final class PreparoTest extends ComBanco
{
    public function testBothEventsAreOpenAndTheRobotsKnowWhatIsAsked(): void
    {
        $cena = $this->preparo()->fazer(self::plano(), $this->quemRoda);
        self::assertSame([], array_diff(Robo::EVENTOS, array_column($this->s->campanhas->abertas(Robo::PROGRAMA), 'codigo')));
        self::assertSame('disponibilidade', $cena['fatos']['quando']);
        self::assertSame(['foto' => true, 'regras' => true, 'comida' => true], $cena['pede']);
    }

    /** Nobody may sign up for two competitions on the same days, so the robots' two are not on the same days. */
    public function testTheTwoEventsAreForDifferentPeopleAndOnDifferentDays(): void
    {
        $this->preparo()->fazer(self::plano(), $this->quemRoda);
        [$um, $outro] = array_map(fn(string $codigo): array => $this->banco->linha('SELECT publico, MIN(inicio) AS comeca, MAX(fim) AS acaba FROM voluntario_campanha JOIN voluntario_rodada USING (campanha_id) WHERE voluntario_campanha.codigo = ? GROUP BY campanha_id', [$codigo]), Robo::EVENTOS);
        self::assertSame(['todos', 'nao_formados'], [$um['publico'], $outro['publico']]);
        self::assertSame(date('Y-m-d'), $um['comeca'], 'the first is on today, so that HR can also change places in the middle of it');
        self::assertGreaterThan($um['acaba'], $outro['comeca']);
    }

    /** On staging HR may not have turned all of it on. Then the robots must not expect it. */
    public function testSaysWhatHrDidNotTurnOn(): void
    {
        $this->banco->executar('UPDATE voluntario_programa SET foto = NULL, regras_texto_id = NULL');
        self::assertSame(['foto' => false, 'regras' => false, 'comida' => true], $this->preparo()->fazer(self::plano(), $this->quemRoda)['pede']);
    }

    /** Somebody from an old spreadsheet: the profile must ask "is it still the same?", not accept it as said. */
    public function testWhoIsOnFileHasAnEducationThatNobodyConfirmed(): void
    {
        $this->preparo()->fazer(self::plano(), $this->quemRoda);
        $pessoa = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa_email WHERE email = 'robo-002@robos.invalid'");
        $faltas = array_column($this->s->voluntariado->situacao($pessoa, Robo::PROGRAMA)['faltas'], 'motivo', 'cartao');
        self::assertSame('confirmar', $faltas['formacao']);
        self::assertSame(1, $this->s->historicoProprio->ler($pessoa, Robo::PROGRAMA)['eventos']);
    }

    public function testRobotsOfHrAreHrOnlyDuringTheTest(): void
    {
        $this->preparo()->fazer(self::plano(), $this->quemRoda);
        self::assertTrue($this->podeAprovar('robo-901'));
        self::assertSame(2, $this->preparo()->tirarPapeis($this->quemRoda));
        self::assertFalse($this->podeAprovar('robo-901'));
        self::assertNotNull($this->banco->valor("SELECT valid_until FROM user_role JOIN user USING (user_id) WHERE username = 'robo-901'"), 'and it would have ended by itself');
    }

    public function testOnlyOneMayReadSensitiveAnswersAndOnlyWhenAsked(): void
    {
        $this->preparo()->fazer(['leitor' => 'robo-903'] + self::plano(), $this->quemRoda);
        self::assertTrue($this->pode('robo-903', Permission::VOLUNTARIO_READ_SENSITIVE));
        self::assertFalse($this->pode('robo-901', Permission::VOLUNTARIO_READ_SENSITIVE));
        self::assertSame(4, $this->preparo()->tirarPapeis($this->quemRoda));
    }

    public function testRefusesToStartOverAnOldRun(): void
    {
        $this->preparo()->fazer(self::plano(), $this->quemRoda);
        $this->recusa('Limpe antes', self::plano());
    }

    public function testRefusesAnInventedCpfThatIsSomebodys(): void
    {
        $this->s->cpf->guardar($this->s->pessoas->criar(['nome' => 'Ana Real'], 'manual'), '90000000175', 'manual');
        $plano = self::plano();
        $plano['pessoas'][0]['cpf'] = '90000000175';
        $this->recusa('outra --semente', $plano);
    }

    public function testRefusesAPlanWithSomebodyWhoIsNotARobot(): void
    {
        foreach ([['conta', 'pessoa-real'], ['email', 'pessoa@exemplo.invalid'], ['email_no_cadastro', 'pessoa@exemplo.invalid']] as [$campo, $valor]) {
            $plano = self::plano();
            $plano['pessoas'][3][$campo] = $valor;
            $this->recusa('não é de robô', $plano);
        }
        $this->recusa('não é robô', ['rh' => ['superadmin']] + self::plano());
        $this->recusa('não é robô', ['leitor' => 'superadmin'] + self::plano());
        $this->recusa('não é robô', ['regional' => ['conta' => 'superadmin', 'programa' => 'BAJA_SU']] + self::plano());
    }

    public function testRefusesWhenHrHasNotLoadedAForm(): void
    {
        $this->banco->executar('UPDATE voluntario_campanha SET formulario_id = NULL');
        $this->recusa('nenhum evento com formulário', self::plano());
    }

    /** HR writes the texts of the e-mails about the result. Without them the robots would only stop after half an hour. */
    public function testForAWholeSeasonRefusesWhileATextOrTheConfirmationIsMissing(): void
    {
        $falta = function (string $motivo): void {
            try {
                $this->preparo()->fazer(self::plano(), $this->quemRoda, temporada: true);
                self::fail('It should have refused.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString($motivo, $e->getMessage());
            }
        };
        $this->banco->executar("UPDATE voluntario_item SET ativo = 0 WHERE tipo = 'confirmacao'");
        $falta('um item do tipo "confirmacao"');
        $this->banco->executar("UPDATE voluntario_item SET ativo = 1 WHERE tipo = 'confirmacao'");
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE codigo = 'alocacao'");
        $falta('o texto do e-mail "alocacao"');
        self::assertNotSame([], $this->preparo()->fazer(self::plano(), $this->quemRoda), 'only for signing people up, that is not needed');
    }

    /** What the selected must do is copied too, with a deadline that did not pass; and the site's list of competitions gets one that is not public. */
    public function testTheEventHasWhatComesAfterTheResult(): void
    {
        $cena = $this->preparo()->fazer(self::plano(), $this->quemRoda, temporada: true);
        $itens = $this->banco->linhas('SELECT i.tipo, i.prazo FROM voluntario_item i JOIN voluntario_rodada USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = ?', [Robo::EVENTO]);
        self::assertContains('confirmacao', array_column($itens, 'tipo'));
        self::assertGreaterThan(date('Y-m-d'), min(array_filter(array_column($itens, 'prazo'))));
        self::assertSame(0, (int) $this->banco->valor('SELECT ativo FROM evento WHERE evento_id = ?', [$cena['competicao']]));
    }

    /** Including somebody who never signed up needs a role of its own. One robot of HR gets it, and the other must be refused. Outside a whole season, nobody does. */
    public function testOnlyOneOfHrMayIncludePeople(): void
    {
        $quem = fn(): array => $this->banco->coluna("SELECT u.username FROM user_role r JOIN user u USING (user_id) JOIN role p USING (role_id) WHERE p.code = 'volunteer_late_includer' AND r.revoked_at IS NULL");
        $this->preparo()->fazer(self::plano(), $this->quemRoda, temporada: true);
        self::assertSame(['robo-901'], $quem());
        $this->preparo()->tirarPapeis($this->quemRoda);
        self::assertSame([], $quem(), 'and it is taken back with the others');
    }

    /** A robot that leads moves people, and HR gets an e-mail about that. Not the real HR: this event is not theirs. And what says so goes away with the event. */
    public function testTheRealHrIsNotWrittenToAboutTheRobotsEvent(): void
    {
        $ana = $this->voluntario('ana-real', 'ana@exemplo.invalid', 'Ana Real');
        $conta = UserAccounts::forRequest()->rowNamed('ana-real');
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE pessoa_id = ?', [$conta->getUserId(), $ana]);
        RbacServices::create($this->banco->con, new SystemClock())->granting->grant($this->quemRoda->getUserId(), $conta->getUserId(), 'volunteer_hr', ScopeNode::programa(Robo::PROGRAMA));
        $desligados = fn(): array => $this->banco->linhas('SELECT c.codigo, d.pessoa_id FROM voluntario_aviso_desligado d JOIN voluntario_campanha c USING (campanha_id)');
        try {
            $this->preparo()->fazer(self::plano(), $this->quemRoda, temporada: true);
            self::assertEquals([['codigo' => Robo::EVENTO, 'pessoa_id' => $ana]], $desligados(), 'in the robots\' event only');
            (new Limpeza($this->banco, $this->armazens))->apagar();
            self::assertSame([], $desligados());
            self::assertSame(1, (int) $this->banco->valor('SELECT COUNT(*) FROM pessoa WHERE pessoa_id = ?', [$ana]), 'and she is still there');
        } finally {
            $this->banco->executar('DELETE FROM user_role WHERE user_id = ?', [$conta->getUserId()]);
        }
    }

    /** The caterer reads how many people cannot eat what, and nothing else: of no other event, and nobody's name. */
    public function testTheCatererOnlyHasTheRobotsEvent(): void
    {
        $this->preparo()->fazer(['cozinha' => 'robo-904'] + self::plano(), $this->quemRoda, temporada: true);
        self::assertSame(
            [['code' => 'volunteer_kitchen_reader', 'scope_type' => 'evento', 'scope_id' => Robo::COMPETICAO]],
            $this->banco->linhas("SELECT p.code, r.scope_type, r.scope_id FROM user_role r JOIN user u USING (user_id) JOIN role p USING (role_id) WHERE u.username = 'robo-904' AND r.revoked_at IS NULL")
        );
        self::assertFalse($this->pode('robo-904', Permission::VOLUNTARIO_READ_KITCHEN), 'not on the whole program, where the real events are');
        self::assertFalse($this->pode('robo-901', Permission::VOLUNTARIO_READ_KITCHEN), 'and HR by itself does not have it');
    }

    /** HR of a regional reaches who was at one of its events, and nobody else. Its robot has the role in the regional only. */
    public function testHrOfARegionalReachesOnlyWhoWasThere(): void
    {
        $plano = ['regional' => ['conta' => 'robo-905', 'programa' => 'BAJA_SU']] + self::plano();
        $plano['pessoas'][1]['na_regional'] = true;
        $this->preparo()->fazer($plano, $this->quemRoda, temporada: true);
        $rh = UserQuery::create()->findOneByUsername('robo-905');
        $pessoa = fn(string $email): int => (int) $this->banco->valor('SELECT pessoa_id FROM pessoa_email WHERE email = ?', [$email]);
        self::assertTrue($this->s->acesso->pode($rh, Permission::VOLUNTARIO_APPROVE, $pessoa('robo-002@robos.invalid')));
        self::assertFalse($this->s->acesso->pode($rh, Permission::VOLUNTARIO_READ, $pessoa('robo-003-antigo@robos.invalid')));
        self::assertFalse($this->podeAprovar('robo-905'), 'not in the program that has everybody');
    }

    /** What the runbook promises: after "limpar --apagar" no robot has any role, also when a run stopped before giving them back. */
    public function testCleaningAlsoTakesTheRolesAway(): void
    {
        $deRobos = fn(): int => (int) $this->banco->valor("SELECT COUNT(*) FROM user_role r JOIN user u USING (user_id) WHERE u.username LIKE 'robo-%'");
        $antes = (int) $this->banco->valor('SELECT COUNT(*) FROM user_role');
        $this->preparo()->fazer(['cozinha' => 'robo-904'] + self::plano(), $this->quemRoda, temporada: true);
        self::assertSame(4, $deRobos(), 'HR twice, including people, the caterer');
        $tabelas = (new Limpeza($this->banco, $this->armazens))->apagar()['tabelas'];
        self::assertSame(['total' => $antes + 4, 'robos' => 4, 'depois' => $antes], $tabelas['user_role']);
        self::assertSame(0, $deRobos());
    }

    /** Who HR will include is in the plan too, and must be a robot like everybody else. */
    public function testTheOneWhoNeverSignsUpMustAlsoBeARobot(): void
    {
        $this->recusa('não é de robô', ['incluida' => ['email' => 'ana@exemplo.invalid'] + self::plano()['pessoas'][0]] + self::plano());
    }

    public function testDoesNotSendTheEmailsOfRealPeople(): void
    {
        $this->robos();
        $ana = $this->voluntario('ana-real', 'ana@exemplo.invalid', 'Ana Real');
        $this->s->fila->colocar('convite:x', 'convite', Robo::PROGRAMA, $ana, ['campanha_id' => $this->s->campanhas->id('exemplo-2027')]);
        $carteiro = new CarteiroDeTeste();
        try {
            (new Entregador($this->s, $carteiro))->umaVolta();
            self::fail('It should have stopped.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('1 e-mail(s)', $e->getMessage());
            self::assertSame('pendente', $this->banco->valor("SELECT estado FROM voluntario_email WHERE chave = 'convite:x'"));
        }
    }

    private function recusa(string $motivo, array $plano): void
    {
        $antes = $this->fotografia();
        try {
            $this->preparo()->fazer($plano, $this->quemRoda);
        } catch (RuntimeException | Recusado $e) {
            self::assertStringContainsString($motivo, $e->getMessage());
            self::assertSame($antes, $this->fotografia(), 'a refusal leaves nothing behind');
            return;
        }
        self::fail('It should have refused.');
    }

    private function podeAprovar(string $conta): bool
    {
        return $this->pode($conta, Permission::VOLUNTARIO_APPROVE);
    }

    private function pode(string $conta, Permission $permissao): bool
    {
        Authorization::useServices(RbacServices::create($this->banco->con, new SystemClock()));
        try {
            return Authorization::can(UserQuery::create()->findOneByUsername($conta), $permissao, ScopeNode::programa(Robo::PROGRAMA));
        } finally {
            Authorization::useServices(null);
        }
    }
}
