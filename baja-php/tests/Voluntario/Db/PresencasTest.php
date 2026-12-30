<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Presencas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who came to work, day by day (BAJAAPP-154).
 *
 * THE SCENE. The event is from Wednesday 18 to Saturday 21 March 2099. Leo
 * leads Projeto. Ana and Bia work in Projeto on Wednesday, and Caio in Final:
 *
 *     Projeto (Leo leads it)    Ana, Bia
 *     Final                     Caio
 *
 * A mark says "veio", "parte" (part of the day) or "faltou". No mark means
 * that nobody checked, and that is what most of these tests protect: an
 * unmarked person is never treated as absent.
 *
 * "vista" is the mark that the person marking had on their screen. It is how
 * two people who mark at the same time do not overwrite each other.
 */
#[Group('voluntarios')]
final class PresencasTest extends AlocacaoDbTestCase
{
    use ForumInventado;

    /** @var array<string, int> first name => candidacy */
    private array $gente;
    private int $linhaProjeto;
    private User $leo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $this->linhaProjeto = $this->linha('projeto', self::QUA, 2);
        $this->por($this->gente['Ana'], $this->linhaProjeto);
        $this->por($this->gente['Bia'], $this->linhaProjeto);
        $this->por($this->gente['Caio'], $this->linha('final', self::QUA));
        $this->leo = $this->lider('Leo', 'projeto');
        $this->as('09:00');
    }

    /** Somebody HR appoints to lead this activity. They get a login, and the role until the last day of the event. */
    private function lider(string $nome, string $atividade): User
    {
        $usuario = 'zzrbac_' . strtolower($nome);
        $this->assertTrue($this->s->lideres->nomear($this->local($atividade), $this->comConta("$nome Teste", $usuario), $this->rh));
        return $this->login($usuario);
    }

    /** Now it is this hour. A page is a new request each time, so what was read before is forgotten. */
    private function as(string $hora, string $dia = self::QUA): void
    {
        $this->clock->moveTo("$dia $hora:00");
        $this->novaRequisicao();
        Authorization::useServices($this->rbac);
    }

    /** One mark, as the page sends it. */
    private function marca(string $nome, ?string $marca, ?string $vista = null, string $atividade = 'projeto'): array
    {
        return ['candidatura_id' => $this->gente[$nome], 'atividade_id' => $this->local($atividade), 'marca' => $marca, 'vista' => $vista];
    }

    /** Sends one mark. @return array<string, mixed> what became of it */
    private function marcar(User $quem, string $nome, ?string $marca, ?string $vista = null, string $atividade = 'projeto', string $dia = self::QUA): array
    {
        return $this->s->presencas->marcar($this->rodada, $dia, [$this->marca($nome, $marca, $vista, $atividade)], $quem)[0];
    }

    /** What the page shows for one day, in short. @return array<string, array<string, ?string>> activity => first name => mark */
    private function pagina(User $quem, string $dia = self::QUA): array
    {
        $mostra = [];
        foreach ($this->s->presencas->quadro($this->rodada, $dia, $quem)['atividades'] as $a) {
            foreach ($a['pessoas'] as $p) {
                $mostra[$a['nome']][strtok($p['nome'], ' ')] = $p['marca'];
            }
        }
        return $mostra;
    }

    // ---- What is marked ----------------------------------------------------

    /** Leo sees only his own activity, marks both people, and sees it. HR sees everybody, and Caio, whom nobody marked, has no mark: he is not absent. */
    public function testTheLeaderMarks(): void
    {
        $this->assertSame(['Projeto' => ['Ana' => null, 'Bia' => null]], $this->pagina($this->leo));

        $feitas = $this->s->presencas->marcar($this->rodada, self::QUA, [$this->marca('Ana', 'veio'), $this->marca('Bia', 'faltou')], $this->leo);
        $this->assertSame([['salva', 'veio', 'zzrbac_leo', true], ['salva', 'faltou', 'zzrbac_leo', true]], array_map(static fn(array $f) => [$f['resultado'], $f['marca'], $f['por'], $f['minha']], $feitas));

        $this->assertSame(['Projeto' => ['Ana' => 'veio', 'Bia' => 'faltou']], $this->pagina($this->leo));
        $this->assertSame(['Projeto' => ['Ana' => 'veio', 'Bia' => 'faltou'], 'Final' => ['Caio' => null]], $this->pagina($this->rh));
    }

    /** The numbers above the list: how many there are to mark, and how many of each. An activity is checked when nobody in it is left. */
    public function testTheNumbersOfADay(): void
    {
        $this->marcar($this->leo, 'Ana', 'parte');
        $conta = fn(): array => array_diff_key($this->s->presencas->quadro($this->rodada, null, $this->rh)['dias'][0], ['dia' => 0]);
        $this->assertSame(['futuro' => false, 'atividades' => 2, 'conferidas' => 0, 'lugares' => 3, 'veio' => 0, 'parte' => 1, 'faltou' => 0, 'sem_marca' => 2], $conta());
        $this->marcar($this->leo, 'Bia', 'faltou');
        $this->assertSame(['futuro' => false, 'atividades' => 2, 'conferidas' => 1, 'lugares' => 3, 'veio' => 0, 'parte' => 1, 'faltou' => 1, 'sem_marca' => 1], $conta());
    }

    /** Marked by mistake: the mark is changed, and then taken away. The record of every change has the three, with who. */
    public function testCorrectingAndTakingAway(): void
    {
        $this->marcar($this->leo, 'Ana', 'faltou');
        $this->assertSame('salva', $this->marcar($this->rh, 'Ana', 'veio', 'faltou')['resultado']);
        $this->assertSame(['salva', null], array_values(array_intersect_key($this->marcar($this->leo, 'Ana', null, 'veio'), ['resultado' => 0, 'marca' => 0])));
        $this->assertSame(['Ana' => null, 'Bia' => null], $this->pagina($this->leo)['Projeto']);

        $linhas = $this->banco->linhas("SELECT acao, autor_id, pessoa_id, alvo FROM voluntario_registro WHERE acao LIKE 'presenca.%' ORDER BY registro_id");
        $this->assertSame(['presenca.criar', 'presenca.mudar', 'presenca.apagar'], array_column($linhas, 'acao'));
        $this->assertEquals([$this->leo->getUserId(), $this->rh->getUserId(), $this->leo->getUserId()], array_column($linhas, 'autor_id'));
        $this->assertEquals([$this->pessoaDe($this->gente['Ana'])], array_values(array_unique(array_column($linhas, 'pessoa_id'))));
        $this->assertStringEndsWith('/projeto/' . self::QUA, $linhas[0]['alvo']);
    }

    /** Absent is only a mark. Bia keeps her place and her state, and no e-mail goes out. */
    public function testAbsentChangesNothingElse(): void
    {
        $antes = [$this->lugares($this->gente['Bia']), $this->estado($this->gente['Bia']), $this->quantas('voluntario_email'), $this->quantas('voluntario_historico')];
        $this->marcar($this->leo, 'Bia', 'faltou');
        $this->assertSame($antes, [$this->lugares($this->gente['Bia']), $this->estado($this->gente['Bia']), $this->quantas('voluntario_email'), $this->quantas('voluntario_historico')]);
    }

    // ---- Two people, and a bad signal --------------------------------------

    /**
     * Leo's phone lost the signal. Meanwhile HR marked Ana as absent. When the
     * phone sends "veio", he is told what is there, and nothing is written.
     * He looks at both and chooses his. Now it is saved, because he saw HR's.
     */
    public function testNeverOverSomebodyElsesMarkInSilence(): void
    {
        $this->marcar($this->rh, 'Ana', 'faltou');
        $f = $this->marcar($this->leo, 'Ana', 'veio', vista: null);
        $this->assertSame(['outra', 'faltou', false], [$f['resultado'], $f['marca'], $f['minha']]);
        $this->assertSame('faltou', $this->pagina($this->rh)['Projeto']['Ana']);

        $this->assertSame('salva', $this->marcar($this->leo, 'Ana', 'veio', vista: 'faltou')['resultado']);
        $this->assertSame('veio', $this->pagina($this->rh)['Projeto']['Ana']);
    }

    /** The marks arrived, and the answer got lost on the way back. The phone sends them again: they are saved, once. Also when somebody else marked the same. */
    public function testSendingAgain(): void
    {
        $this->assertSame('salva', $this->marcar($this->leo, 'Ana', 'veio')['resultado']);
        $this->assertSame('salva', $this->marcar($this->leo, 'Ana', 'veio')['resultado']);
        $this->assertSame(['salva', 'zzrbac_leo'], array_values(array_intersect_key($this->marcar($this->rh, 'Ana', 'veio'), ['resultado' => 0, 'por' => 0])));
        $this->assertSame([1, 1], [$this->quantas('voluntario_presenca'), $this->quantas('voluntario_registro', "acao LIKE 'presenca.%'")]);
    }

    /** One mark that cannot be saved does not hold back the others. */
    public function testEachMarkByItself(): void
    {
        $this->marcar($this->rh, 'Ana', 'faltou');
        $feitas = $this->s->presencas->marcar($this->rodada, self::QUA, [$this->marca('Ana', 'veio'), $this->marca('Caio', 'veio', null, 'final'), $this->marca('Bia', 'veio')], $this->leo);
        $this->assertSame(['outra', 'recusada', 'salva'], array_column($feitas, 'resultado'));
        $this->assertNull($feitas[1]['por'], 'Final is not his: he is not told what is marked there');
    }

    // ---- When the allocation changes ---------------------------------------

    /**
     * Bia did not come, and HR gave her place to somebody else at ten. The
     * mark stays, and the page says that she is no longer there.
     *
     * Ana worked until noon and went to Final. She is in both.
     */
    public function testMarksStayWhenPeopleMove(): void
    {
        $this->marcar($this->leo, 'Bia', 'faltou');
        $this->as('12:00');
        $final = $this->linha('final', self::QUA);
        $this->s->alocacoes->tirar($this->gente['Bia'], $this->linhaProjeto, Lugar::nenhum(), new Mudanca($this->rh, trabalhouAte: [$this->gente['Bia'] => false]));
        $this->s->alocacoes->mover($this->gente['Ana'], $this->linhaProjeto, Lugar::linha($final), new Mudanca($this->rh, trabalhouAte: [$this->gente['Ana'] => '12:00']));

        $atividades = array_column($this->s->presencas->quadro($this->rodada, self::QUA, $this->rh)['atividades'], 'pessoas', 'nome');
        $curto = static fn(array $p): array => [strtok($p['nome'], ' '), $p['saiu'], $p['marca'], array_map(static fn(array $h) => substr($h['inicio'], 11, 5) . '-' . substr($h['fim'], 11, 5), $p['horas'])];
        $this->assertSame([['Ana', false, null, ['08:00-12:00']], ['Bia', true, 'faltou', []]], array_map($curto, $atividades['Projeto']));
        $this->assertSame([['Ana', false, null, ['12:00-18:00']], ['Caio', false, null, ['08:00-18:00']]], array_map($curto, $atividades['Final']));
    }

    /** HR moved Bia away while Leo's phone was offline. What he saw this morning is still worth keeping, so it is accepted. Somebody who was never there is refused, in words. */
    public function testAMarkThatArrivesAfterTheMove(): void
    {
        $this->s->alocacoes->tirar($this->gente['Bia'], $this->linhaProjeto, Lugar::nenhum(), new Mudanca($this->rh, trabalhouAte: [$this->gente['Bia'] => false]));
        $this->assertSame('salva', $this->marcar($this->leo, 'Bia', 'faltou')['resultado']);

        $f = $this->marcar($this->leo, 'Caio', 'veio');
        $this->assertSame('recusada', $f['resultado']);
        $this->assertStringContainsString('avise o RH', $f['motivo']);
    }

    // ---- Who, and until when -----------------------------------------------

    /** Leo leads Projeto, and with it Suspensão, which is below. */
    public function testWhatIsBelowToo(): void
    {
        $this->por($this->gente['Caio'], $this->linha('projeto-suspensao', self::QUI));
        $this->as('09:00', self::QUI);
        $this->assertSame([['Caio' => null]], array_values($this->pagina($this->leo, self::QUI)));
        $this->assertSame('salva', $this->marcar($this->leo, 'Caio', 'veio', null, 'projeto-suspensao', self::QUI)['resultado']);
    }

    /** Nobody can know today who comes tomorrow. */
    public function testNotBeforeTheDay(): void
    {
        $this->por($this->gente['Ana'], $this->linha('projeto', self::QUI));
        foreach ([$this->leo, $this->rh] as $quem) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->marcar($quem, 'Ana', 'veio', null, 'projeto', self::QUI));
        }
        $this->assertSame([false, true, true, true], array_column($this->s->presencas->quadro($this->rodada, null, $this->leo)['dias'], 'futuro'));
        $this->as('00:10', self::QUI);
        $this->assertSame('salva', $this->marcar($this->leo, 'Ana', 'veio', null, 'projeto', self::QUI)['resultado']);
    }

    /**
     * THE TWO EXTRA DAYS. The event ends on Saturday 21. Leo may mark until
     * the end of Monday 23.
     *
     *     day                  mark    everything else a leader has
     *     ----------------------------------------------------------
     *     Saturday 21          yes     yes
     *     Sunday 22, Monday 23 yes     no: the role ended
     *     Tuesday 24           no      no
     *
     * HR may still correct on Tuesday, and any day after.
     */
    #[DataProvider('dias')]
    public function testUntilWhen(string $dia, bool $marca, bool $resto): void
    {
        $this->as('20:00', $dia);
        $this->assertSame($resto, Authorization::can($this->leo, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($this->local('projeto'))));
        $this->assertSame($resto ? 1 : 0, count($this->s->demandas->minhas($this->leo)));
        $this->assertSame($marca ? [['2099-03-23']] : [], array_map(static fn(array $r) => [$r['ate']], $this->s->presencas->rodadas($this->leo)));
        $this->assertSame([$marca, false], [$this->s->presencas->lideraAlgo($this->leo), $this->s->presencas->lideraAlgo($this->rh)], 'HR marks, and leads nothing');
        if ($marca) {
            $this->assertSame('salva', $this->marcar($this->leo, 'Ana', 'veio')['resultado']);
            $this->assertSame('recusada', $this->marcar($this->leo, 'Caio', 'veio', null, 'final')['resultado']);
        } else {
            $this->assertStringContainsString('23/03/2099', $this->recusa(Recusado::ESTADO, fn() => $this->marcar($this->leo, 'Ana', 'veio'))->getMessage());
            $this->recusa(Recusado::ESTADO, fn() => $this->s->presencas->quadro($this->rodada, null, $this->leo));
        }
        $this->assertSame('salva', $this->marcar($this->rh, 'Bia', 'veio')['resultado']);
    }

    public static function dias(): array
    {
        return ['the last day' => [self::SAB, true, true], 'one day after' => ['2099-03-22', true, false], 'two days after' => ['2099-03-23', true, false], 'three days after' => ['2099-03-24', false, false]];
    }

    /** HR takes the lead away from Leo on Sunday. The role had already ended, and the two extra days end too. Also when the role was taken away during the event. */
    public function testALeaderNoLonger(): void
    {
        $eva = $this->lider('Eva', 'final');
        $this->s->lideres->tirar($this->local('final'), $this->s->pessoas->registros((int) $this->banco->valor('SELECT pessoa_id FROM pessoa WHERE user_id = ?', [$eva->getUserId()]))[0], $this->rh);
        $this->as('09:00', '2099-03-22');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->presencas->quadro($this->rodada, null, $eva));

        $this->assertNotSame([], $this->s->presencas->rodadas($this->leo));
        $this->s->lideres->tirar($this->local('projeto'), (int) $this->banco->valor('SELECT pessoa_id FROM pessoa WHERE user_id = ?', [$this->leo->getUserId()]), $this->rh);
        $this->assertSame([], $this->s->presencas->rodadas($this->leo));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->marcar($this->leo, 'Ana', 'veio'));
    }

    /** A login with no part in this event sees nothing, and a round that does not exist gets the same words. */
    public function testNobodyElse(): void
    {
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $a = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->presencas->quadro($this->rodada, null, $outro))->getMessage();
        $b = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->presencas->quadro(999999, null, $outro))->getMessage();
        $this->assertSame($a, $b);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->marcar($outro, 'Ana', 'veio'));
        $this->assertSame([], $this->s->presencas->rodadas($outro));
    }

    /**
     * Who only reads sees every mark, and marks nothing. When the same person
     * also leads Projeto, they mark there. Their own page (soSuas) shows only
     * that activity: "Atividades que lidero" is not the page of the whole event.
     */
    public function testWhoOnlyReads(): void
    {
        $consulta = $this->usuarioCom('consulta', 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'));
        $this->marcar($this->leo, 'Ana', 'veio');
        $podeMarcar = fn(User $quem, bool $soSuas): array => array_column($this->s->presencas->quadro($this->rodada, null, $quem, $soSuas)['atividades'], 'pode_marcar', 'nome');
        $this->assertSame(['Projeto' => ['Ana' => 'veio', 'Bia' => null], 'Final' => ['Caio' => null]], $this->pagina($consulta));
        $this->assertSame(['Projeto' => false, 'Final' => false], $podeMarcar($consulta, false));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->marcar($consulta, 'Bia', 'faltou'));
        $this->assertSame(1, $this->quantas('voluntario_presenca'));

        $this->giveDirectly((int) $this->leo->getUserId(), 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'));
        $this->as('09:05');
        $this->assertSame(['Projeto' => true, 'Final' => false], $podeMarcar($this->leo, false));
        $this->assertSame(['Projeto' => true], $podeMarcar($this->leo, true));
    }

    /** Before the first day there is nothing to mark, so the round is not offered. HR may open it and see who will come. */
    public function testBeforeTheEvent(): void
    {
        $this->as('10:00', '2099-03-17');
        $this->assertSame([[], []], [$this->s->presencas->rodadas($this->leo), $this->s->presencas->rodadas($this->rh)]);
        $this->assertSame(self::QUA, $this->s->presencas->quadro($this->rodada, null, $this->rh)['dia']);
    }

    /** What cannot be a mark, a day or a list of marks. */
    public function testNonsense(): void
    {
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->marcar($this->rh, 'Ana', 'talvez'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->marcar($this->rh, 'Ana', 'veio', null, 'projeto', '2099-03-99'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->presencas->marcar($this->rodada, self::QUA, [], $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->presencas->marcar($this->rodada, self::QUA, array_fill(0, Presencas::POR_VEZ + 1, $this->marca('Ana', 'veio')), $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->presencas->quadro($this->rodada, '2099-04-01', $this->rh));
        $this->assertSame(0, $this->quantas('voluntario_presenca'));
    }
}
