<?php
declare(strict_types=1);

namespace Robos\Testes;

use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\RbacServices;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\SystemClock;
use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;
use Baja\Tests\Voluntario\CarteiroDeTeste;
use Robos\Entregador;
use Robos\Robo;
use RuntimeException;

/** Before the robots arrive: is what they find right, and does it refuse when it should? */
final class PreparoTest extends ComBanco
{
    public function testTheEventIsOpenAndTheRobotsKnowWhatEachQuestionIsFor(): void
    {
        $cena = $this->preparo()->fazer(self::plano(), $this->quemRoda);
        self::assertContains(Robo::EVENTO, array_column($this->s->campanhas->abertas(Robo::PROGRAMA), 'codigo'));
        self::assertSame('disponibilidade', $cena['fatos']['quando']);
        self::assertGreaterThan(date('Y-m-d'), $cena['rodadas'][0]['inicio']);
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
    }

    public function testRefusesWhenHrHasNotLoadedAForm(): void
    {
        $this->banco->executar('UPDATE voluntario_campanha SET formulario_id = NULL');
        $this->recusa('nenhum evento com formulário', self::plano());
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
        Authorization::useServices(RbacServices::create($this->banco->con, new SystemClock()));
        try {
            return Authorization::can(UserQuery::create()->findOneByUsername($conta), Permission::VOLUNTARIO_APPROVE, ScopeNode::programa(Robo::PROGRAMA));
        } finally {
            Authorization::useServices(null);
        }
    }
}
