<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * The e-mail that says "the allocation changed" (BAJAAPP-174).
 *
 * The scene is the one of LiderDbTestCase: Leo leads Segurança, with Ana and Bia
 * in Tenda 1 and Caio in Tenda 2. Three more people of the team, all with a
 * record and an address:
 *
 *     Rita     HR of the program
 *     Tina     leads only Tenda 2, which is below Leo's
 *     Paulo    leads Projeto, where Davi is
 *
 * It is 10:00 of the day before the event. as() moves the clock, and carteiro()
 * sends what is due at that hour, as the service does every few seconds. The
 * volunteers also get e-mails about their places: the tests here read only the
 * ones to the team.
 */
#[Group('voluntarios')]
final class AvisosMudancaTest extends LiderDbTestCase
{
    private const HOJE = '2099-03-17';
    private User $rita;
    private User $tina;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rita = $this->comPapel('Rita', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->tina = $this->lider('Tina', 'seguranca-2');
        $this->lider('Paulo', 'projeto');
        $this->as('10:00', self::HOJE);
        $this->esvaziarFila();
    }

    /** Somebody with a record, an address and a login, who gets this role. */
    private function comPapel(string $nome, string $papel, ScopeNode $onde): User
    {
        $login = $this->lider($nome, 'final'); // Leading gives them the login.
        $this->s->lideres->tirar($this->local('final'), $this->cadastro($login), $this->rh);
        $this->giveDirectly((int) $login->getUserId(), $papel, $onde);
        return $login;
    }

    private function cadastro(User $login): int
    {
        return (int) $this->banco->valor('SELECT pessoa_id FROM pessoa WHERE user_id = ?', [$login->getUserId()]);
    }

    /** What the service sends at this hour to the team, as "Leo: 2 mudanças". @return string[] in order of name */
    private function carteiro(string $hora): array
    {
        $this->as($hora, self::HOJE);
        $this->carteiro->enviados = [];
        $this->s->despacho->enviar($this->carteiro, 100, 60, static fn() => null);
        $linhas = [];
        foreach ($this->carteiro->enviados as $e) {
            if (preg_match('/^(\d+ mudanças?) na alocação/', $e['assunto'], $quantas) === 1) {
                preg_match('/^Olá, (\w+)/', $e['corpo'], $quem);
                $linhas[] = "$quem[1]: $quantas[1]";
            }
        }
        sort($linhas);
        return $linhas;
    }

    /** The text of the last e-mail to this person. */
    private function corpo(string $nome): string
    {
        $deles = array_filter($this->carteiro->enviados, static fn(array $e) => str_starts_with($e['corpo'], "Olá, $nome ") && str_contains($e['assunto'], 'na alocação'));
        return end($deles)['corpo'] ?? '';
    }

    /**
     * Leo moves people ten times in five minutes. Rita, of HR, and Tina, whose
     * tent it was each time, get one e-mail each, with the number ten. Leo did
     * it, so he gets nothing. Paulo's activity was not touched.
     */
    public function testTenChangesInAFewMinutesAreOneEmail(): void
    {
        foreach (range(0, 9) as $i) {
            $this->as('10:0' . intdiv($i, 2), self::HOJE);
            $this->mover('Ana', $i % 2 === 0 ? 'seguranca-2' : 'seguranca-1');
        }
        $this->assertSame([], $this->carteiro('10:04'));
        $this->assertSame(['Rita: 10 mudanças', 'Tina: 10 mudanças'], $this->carteiro('10:05'));
        $this->assertSame([], $this->carteiro('11:59'));
    }

    /** What is in it: how many, in which activities, and a link. Tina reads only about her tent. No volunteer's name, for anybody. */
    public function testWhatItSays(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->mover('Bia', 'seguranca');
        $this->carteiro('10:05');
        $this->assertStringContainsString("2 mudanças na alocação de", $this->corpo('Rita'));
        $this->assertStringContainsString("- Segurança: 1\n- Tenda 1: 2\n- Tenda 2: 1\n", $this->corpo('Rita'));
        $this->assertStringContainsString("/gestao/voluntarios/selecao/alocacao/mudancas?prog=ZZEXEMPLO&rodada=$this->rodada", $this->corpo('Rita'));
        $this->assertStringContainsString("houve 1 mudança na alocação", $this->corpo('Tina'));
        $this->assertStringContainsString("- Tenda 2: 1\n", $this->corpo('Tina'));
        $this->assertStringContainsString("/voluntarios/lideranca?rodada=$this->rodada&ver=mudancas", $this->corpo('Tina'));
        foreach (['Ana', 'Bia', 'Tenda 1', 'Leo'] as $fora) {
            $this->assertStringNotContainsString($fora, $this->corpo('Tina'));
        }
        $this->assertStringNotContainsString('Ana', $this->corpo('Rita'));
    }

    /**
     * After the first one, at most one every 30 minutes. What happened in between
     * is in the next one, and nothing is counted twice.
     */
    public function testAtMostOneEveryThirtyMinutes(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->assertSame(['Rita: 1 mudança', 'Tina: 1 mudança'], $this->carteiro('10:05'));
        $this->as('10:06', self::HOJE);
        $this->mover('Bia', 'seguranca-2');
        $this->assertSame([], $this->carteiro('10:20'));
        $this->mover('Ana', 'seguranca-1');
        $this->assertSame([], $this->carteiro('10:34'));
        $this->assertSame(['Rita: 2 mudanças', 'Tina: 2 mudanças'], $this->carteiro('10:35'));
        // Quiet for more than half an hour: the next one waits only its five minutes.
        $this->as('12:00', self::HOJE);
        $this->mover('Bia', 'seguranca-1');
        $this->assertSame([], $this->carteiro('12:04'));
        $this->assertSame(['Rita: 1 mudança', 'Tina: 1 mudança'], $this->carteiro('12:05'));
    }

    /** HR moves somebody: who leads those activities is told, also of a place that somebody of another area got. HR is not. */
    public function testHrsOwnChangeTellsTheLeadersAndNotHr(): void
    {
        $this->rhMove('Davi', 'seguranca-1');
        $this->assertSame(['Leo: 1 mudança', 'Paulo: 1 mudança'], $this->carteiro('10:05'));
    }

    /** Tina moves nobody out of her only tent, but HR's Rita may also lead. Then she is told once, and what HR did in her activity is in it. */
    public function testALeaderWhoIsAlsoHrGetsOneMessage(): void
    {
        $this->s->lideres->nomear($this->local('seguranca-1'), $this->cadastro($this->rita), $this->rh);
        $this->mover('Ana', 'seguranca-2');  // For both reasons: a leader did it, and it was in her tent.
        $this->rhMove('Davi', 'seguranca-1'); // Because she leads there.
        $this->rhMove('Caio', 'final');       // HR's, in a tent that is not hers.
        $this->assertSame(['Leo: 2 mudanças', 'Paulo: 1 mudança', 'Rita: 2 mudanças', 'Tina: 2 mudanças'], $this->carteiro('10:05'));
    }

    /** Rita makes a change herself, as HR, in an activity she leads. Nobody is told of their own change. */
    public function testNobodyIsToldOfTheirOwnChange(): void
    {
        $this->s->lideres->nomear($this->local('seguranca-1'), $this->cadastro($this->rita), $this->rh);
        $this->as('10:00', self::HOJE);
        $this->s->alocacoes->mover($this->gente['Ana'], $this->tenda1, Lugar::atividade($this->local('final'), self::QUA), new Mudanca($this->rita, 'Combinado', mesmoAssim: true));
        $this->assertSame(['Leo: 1 mudança'], $this->carteiro('10:05'));
        // Leo's message has Rita's change. His own, made meanwhile, is not counted.
        $this->as('11:00', self::HOJE);
        $this->rhMove('Davi', 'seguranca-1');
        $this->mover('Bia', 'seguranca');
        $this->assertContains('Leo: 1 mudança', $this->carteiro('11:05'));
    }

    /** Ana gives up on her own page. Leo has to look for somebody else. HR has its own list of who left. */
    public function testSomebodyGivesUp(): void
    {
        $this->s->candidaturas->mudar($this->gente['Ana'], EstadoCandidatura::DESISTIU, 'pessoa');
        $this->assertSame(['Leo: 1 mudança'], $this->carteiro('10:05'));
        $this->assertStringContainsString('- Tenda 1: 1', $this->corpo('Leo'));
    }

    /** While HR prepares, nobody is told. After the last day, neither. */
    public function testOnlyBetweenTheFirstSendingAndTheLastDay(): void
    {
        $this->banco->executar('DELETE e FROM voluntario_alocacao_envio e JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ?', [$this->rodada]);
        $this->rhMove('Davi', 'seguranca-1');
        $this->assertSame(0, $this->quantasNaFila());
        $this->mandar($this->gente['Caio']);
        $this->as('10:10', self::HOJE);
        $this->rhMove('Bia', 'seguranca-2');
        $this->assertSame(2, $this->quantasNaFila(), 'Leo and Tina');
        $this->as('10:00', '2099-03-22');
        $this->s->candidaturas->mudar($this->gente['Ana'], EstadoCandidatura::RECUSADO, 'rh', 'Não veio', (int) $this->rh->getUserId());
        $this->assertSame(2, $this->quantasNaFila());
    }

    private function quantasNaFila(): int
    {
        return $this->quantas('voluntario_email', "chave LIKE 'mudancas:%'");
    }

    /** Rita turns it off on the page with the list, and on again. Only for this event, and only for her. */
    public function testTurningItOff(): void
    {
        $avisos = $this->s->avisosMudanca;
        $this->assertSame(['recebe' => true, 'ligado' => true, 'motivo' => null], array_diff_key($avisos->situacao($this->rodada, $this->rita), ['email' => 0]));
        $this->mover('Ana', 'seguranca-2'); // One was already waiting for her.
        $avisos->ligar($this->rodada, $this->rita, false);
        $avisos->ligar($this->rodada, $this->rita, false); // Twice is the same as once.
        $this->assertSame(['recebe' => false, 'ligado' => false, 'motivo' => null], array_diff_key($avisos->situacao($this->rodada, $this->rita), ['email' => 0]));
        $this->assertSame(['Tina: 1 mudança'], $this->carteiro('10:05'));
        $this->mover('Bia', 'seguranca-2');
        $this->as('10:06', self::HOJE);
        $this->s->avisosMudanca->ligar($this->rodada, $this->rita, true);
        $this->mover('Ana', 'seguranca-1');
        $this->assertSame(['Rita: 1 mudança'], $this->carteiro('10:11'));
    }

    /** Why somebody gets none, for the page to say. An admin without HR's role, HR without a record, and a program without the text. */
    public function testWhySomebodyGetsNone(): void
    {
        $motivo = fn(User $quem): ?string => $this->s->avisosMudanca->situacao($this->rodada, $quem)['motivo'];
        $this->assertSame('sem_papel', $motivo($this->gerente));
        $this->assertSame('sem_cadastro', $motivo($this->rh));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->avisosMudanca->ligar($this->rodada, $this->rh, false));
        $this->banco->executar('DELETE FROM voluntario_email_modelo WHERE codigo = ?', [Modelos::MUDANCAS]);
        $this->assertSame('sem_texto', $motivo($this->rita));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->avisosMudanca->situacao($this->rodada, $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'))));
    }

    /** The text is missing: people are moved as always, and nothing fails. */
    public function testWithoutTheTextEverythingElseWorks(): void
    {
        $this->banco->executar('DELETE FROM voluntario_email_modelo WHERE codigo = ?', [Modelos::MUDANCAS]);
        $this->mover('Ana', 'seguranca-2');
        $this->assertSame(['Tenda 2'], $this->onde('Ana'));
        $this->assertSame(0, $this->quantasNaFila());
        $this->assertNotContains(Modelos::MUDANCAS, Modelos::obrigatorios());
    }

    /** Tina is not a leader any more when her message's turn comes. She gets nothing. */
    public function testWhoLeftTheTeamGetsNothing(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->s->lideres->tirar($this->local('seguranca-2'), $this->cadastro($this->tina), $this->rh);
        $this->assertSame(['Rita: 1 mudança'], $this->carteiro('10:05'));
    }

    /** The mail server refused one for good. What was in it goes in the next one. */
    public function testWhatWasInAMessageThatFailedIsInTheNextOne(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->banco->executar("UPDATE voluntario_email SET estado = 'falhou', erro = 'recusado' WHERE chave LIKE 'mudancas:%'");
        $this->as('15:00', self::HOJE);
        $this->mover('Bia', 'seguranca-2');
        $this->assertSame(['Rita: 2 mudanças', 'Tina: 2 mudanças'], $this->carteiro('15:05'));
    }
}
