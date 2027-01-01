<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * The selection seen from above, for the page "Seleção" (BAJAAPP-176): how many
 * people could come each day, which areas they asked for, why some got no
 * place, and what changed since the run before.
 *
 * Who gets a place is tested in MotorTest. Here each scene is small enough to
 * count the people on your fingers, and the test compares the numbers.
 *
 * The competition is from Wednesday 18 to Saturday 21 March 2099. Its areas are
 * Segurança, Projeto (with Suspensão under it) and Final. Everybody is an
 * "assessor" and graduated in 2090, unless the test says otherwise.
 */
#[Group('voluntarios')]
final class PanoramaTest extends SelecaoDbTestCase
{
    /** The selection runs. @return array<string, mixed> what the page gets then */
    private function rodar(string $semente = 'semente'): array
    {
        $this->s->selecoes->rodar($this->rodada, $this->rh, $semente);
        return $this->ler();
    }

    /** What the page gets. Null: it never ran. */
    private function ler(): ?array
    {
        return $this->s->panorama->ler($this->rodada, $this->rh);
    }

    /** Somebody who asked for these areas, the favourite first. */
    private function quePediu(string $nome, array $atividades, ?array $dias = null, int $formada = 2090): int
    {
        return $this->aprovada("$nome Teste", $dias, 'assessor', self::formadaEm($formada), ['preferencia' => $atividades]);
    }

    /** Each day as [who could come, who got a place, places asked for, places still empty]. */
    private static function dias(array $panorama): array
    {
        return array_column(array_map(static fn(array $d) => [$d['dia'], [$d['podem'], $d['colocados'], $d['pedidas'], $d['faltam']]], $panorama['dias']), 1, 0);
    }

    /** HR opens the page before running the selection for the first time. There is nothing to count yet. */
    public function testBeforeItEverRan(): void
    {
        $this->assertNull($this->ler());
    }

    /**
     * CAN EACH DAY BE FILLED? Friday needs three people and Saturday needs one.
     * Ana can come on both days, Bia only on Friday, and Caio only on Friday
     * from noon on. A normal day of work begins at 8:00, so Caio "could come",
     * and fits no place. One place of Friday stays empty.
     */
    public function testEachDay(): void
    {
        $this->quePediu('Ana', ['projeto'], [self::SEX, self::SAB]);
        $this->quePediu('Bia', ['projeto'], [self::SEX]);
        $this->quePediu('Caio', ['projeto'], [[self::SEX . ' 12:00', self::SAB . ' 00:00']]);
        $this->preparar();
        $this->linha('projeto', self::SEX, 3);
        $this->linha('final', self::SAB, 1);

        $panorama = $this->rodar();
        $this->assertSame([self::QUA => [0, 0, 0, 0], self::QUI => [0, 0, 0, 0], self::SEX => [3, 2, 3, 1], self::SAB => [1, 1, 1, 0]], self::dias($panorama));
        $this->assertSame([4, 1], [$panorama['pedidas'], $panorama['faltam']], 'the same, over the whole event');
        $this->assertSame(['selecionado' => 2, 'lista_de_espera' => 1, 'nao_elegivel' => 0, 'decidir' => 0], $panorama['contagem']);
        $this->assertSame([10, $this->rh->getUsername(), false], [$panorama['limite'], $panorama['por'], $panorama['aprovada']]);
    }

    /**
     * Saturday has a default activity, where whoever has nothing specific goes.
     * Ana is there on Saturday. Nobody asked for a number of people there, so she
     * is counted apart: with her among "Colocados", a day could have more people
     * than places, and look as if there were too many.
     */
    public function testTheDefaultActivityIsNotAPlaceAskedFor(): void
    {
        $this->quePediu('Ana', ['projeto']);
        $this->preparar();
        $this->linha('projeto', self::SEX, 1);
        $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $this->local('seguranca'), null, $this->rh);
        $panorama = $this->rodar();
        $dias = self::dias($panorama);
        $this->assertSame([[1, 1, 1, 0], [1, 0, 0, 0]], [$dias[self::SEX], $dias[self::SAB]]);
        $this->assertSame([self::SEX => 0, self::SAB => 1], array_slice(array_column($panorama['dias'], 'no_padrao', 'dia'), -2));
    }

    /**
     * One line of the demand may be for two activities at once: the same two
     * people look after Projeto and Final. The day needs two people, not four.
     * Each of the two areas needs two.
     */
    public function testALineOfTwoActivitiesIsCountedOnceInTheDay(): void
    {
        $this->quePediu('Ana', ['projeto']);
        $this->preparar();
        $this->linha(['projeto', 'final'], self::SEX, 2);
        $panorama = $this->rodar();
        $this->assertSame([1, 1, 2, 1], self::dias($panorama)[self::SEX]);
        $this->assertSame(['Projeto' => 2, 'Final' => 2], array_filter(array_column($panorama['areas'], 'precisa', 'nome')));
    }

    /**
     * WHAT THEY ASKED FOR, AND WHAT IS NEEDED. Suspensão is under Projeto, so
     * whoever asks for it asks for the area Projeto. Ana asked for both, and is
     * one person. Projeto needs 2 people on Friday and 3 on Saturday: what
     * matters is its fullest day, because the same people may come on both.
     * Nobody asked for Segurança and it needs nobody, so it is not there. The
     * others still say that they are the second and the third area of the event.
     */
    public function testAreas(): void
    {
        $this->quePediu('Ana', ['projeto-suspensao', 'projeto', 'final']);
        $this->quePediu('Bia', ['final', 'projeto-suspensao']);
        $this->quePediu('Caio', ['final']);
        $this->preparar();
        $this->linha('projeto', self::SEX, 2);
        $this->linha('projeto', self::SAB, 1);
        $this->linha('projeto-suspensao', self::SAB, 2);
        $areas = array_map(static fn(array $a) => [$a['nome'], $a['ordem'], $a['pediram'], $a['primeira'], $a['precisa'], $a['dia']], $this->rodar()['areas']);
        $this->assertSame([['Projeto', 1, 2, 1, 3, self::SAB], ['Final', 2, 3, 2, 0, null]], $areas);
    }

    /**
     * Davi graduated last year, and the rules ask for two years. He is not
     * eligible, so he can fill no place: he is not among who could come, nor
     * among who asked for Projeto. He is in the totals, with his reason.
     */
    public function testWhoIsNotEligibleFillsNoPlace(): void
    {
        $this->quePediu('Ana', ['projeto']);
        $this->quePediu('Davi', ['projeto'], null, 2098);
        $this->preparar(10, ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não participa.']]]);
        $this->linha('projeto', self::SEX, 2);
        $panorama = $this->rodar();
        $this->assertSame([1, 1, 2, 1], self::dias($panorama)[self::SEX]);
        $this->assertSame(1, $panorama['areas'][0]['pediram']);
        $this->assertSame([['resultado' => 'nao_elegivel', 'codigo' => 'regra', 'quantas' => 1]], $panorama['motivos']);
    }

    /**
     * WHY THEY GOT NO PLACE. One place on Friday, and Ana has it, because HR
     * said so. Bia and Caio fit the same place and wait: it is taken. Davi only
     * comes on Saturday, when there is nothing to do. Eva's registration was
     * not approved, so somebody has to decide about her, and she comes last:
     * hers is not a result yet.
     *
     * Then we take the codes out, as in a run from before they were kept. The
     * page still counts the people, and says "motivo não registrado".
     */
    public function testReasons(): void
    {
        $ana = $this->quePediu('Ana', ['projeto']);
        $this->quePediu('Bia', ['projeto']);
        $this->quePediu('Caio', ['projeto']);
        $this->quePediu('Davi', ['projeto'], [self::SAB]);
        $this->inscrita('Eva Teste');
        $this->preparar();
        $this->linha('projeto', self::SEX, 1);
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->s->selecoes->mudar($selecao, [$ana], 'selecionar', 'Combinado com a equipe', $this->rh);

        $motivos = fn() => array_map(static fn(array $m) => [$m['resultado'], $m['codigo'], $m['quantas']], $this->ler()['motivos']);
        $this->assertSame([['lista_de_espera', 'ocupados', 2], ['lista_de_espera', 'dias', 1], ['decidir', 'falta_decidir', 1]], $motivos());

        $this->banco->executar('UPDATE voluntario_selecao_candidato SET motivo_codigo = NULL WHERE selecao_id = ?', [$selecao]);
        $this->assertSame([['lista_de_espera', null, 3], ['decidir', null, 1]], $motivos());
    }

    /**
     * WHAT THE LAST RUN CHANGED. Two places on Friday, and the round takes one
     * person, so one place stays empty. HR gives it to Ana. There was no run
     * before this one, and nothing to compare.
     *
     * Then the limit goes up to two and it runs again: Bia comes in too, and no
     * place is empty. Then Ana gives up the event and it runs a third time: she
     * is out, and her place is empty again. Each time it is compared with the
     * run just before, and not with the first one.
     */
    public function testSinceTheLastRun(): void
    {
        $ana = $this->quePediu('Ana', ['projeto']);
        $bia = $this->quePediu('Bia', ['projeto']);
        $this->preparar(1);
        $this->linha('projeto', self::SEX, 2);
        $primeira = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->s->selecoes->mudar($primeira, [$ana], 'selecionar', 'Combinado com a equipe', $this->rh);
        $this->assertSame([1, null], [$this->ler()['faltam'], $this->ler()['antes']]);

        $this->s->ajustes->mudarLimite($this->rodada, 2, $this->rh);
        $segunda = $this->rodar();
        $this->assertSame([$primeira, 1, 0], [$segunda['antes']['selecao_id'], $segunda['antes']['faltavam'], $segunda['faltam']]);
        $this->assertSame([[['candidatura_id' => $bia, 'nome' => 'Bia Teste']], []], [$segunda['antes']['entraram'], $segunda['antes']['sairam']]);

        $this->s->candidaturas->mudar($ana, EstadoCandidatura::DESISTIU, 'pessoa');
        $terceira = $this->rodar();
        $this->assertSame([$segunda['selecao_id'], 0, 1], [$terceira['antes']['selecao_id'], $terceira['antes']['faltavam'], $terceira['faltam']]);
        $this->assertSame([[], [['candidatura_id' => $ana, 'nome' => 'Ana Teste']]], [$terceira['antes']['entraram'], $terceira['antes']['sairam']]);
    }

    /**
     * THE NUMBERS ARE OF THE RUN, not of this minute. HR asks for five more
     * people after it ran. The page goes on showing what the result was made
     * from, or "2 selecionados" would stand beside places nobody tried to fill.
     */
    public function testADemandThatChangedAfterwards(): void
    {
        $this->quePediu('Ana', ['projeto']);
        $this->preparar();
        $this->linha('projeto', self::SEX, 1);
        $antes = $this->rodar();
        $this->linha('final', self::SEX, 5);
        $this->assertSame($antes, $this->ler());
        $this->assertSame(0, $antes['faltam']);
    }

    /** SAE's staff may read it. Who works for another program hears that there is no such round. */
    public function testWhoMayRead(): void
    {
        $this->quePediu('Ana', ['projeto']);
        $this->preparar();
        $this->linha('projeto', self::SEX, 1);
        $panorama = $this->rodar();
        $this->assertSame($panorama, $this->s->panorama->ler($this->rodada, $this->usuarioCom('consulta', 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'))));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->panorama->ler($this->rodada, $this->usuarioCom('de-fora', 'volunteer_hr', ScopeNode::programa('AERO'))));
    }
}
