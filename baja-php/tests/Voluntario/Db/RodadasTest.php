<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use PHPUnit\Framework\Attributes\Group;

/**
 * The activity catalogue, campaigns and rounds (BAJAAPP-119).
 *
 * THE SITUATION THAT MATTERS MOST: sign-up for the March event opens before
 * the event exists in the system. So a round must work with no event, and be
 * linked to it later, without losing anything.
 */
#[Group('voluntarios')]
final class RodadasTest extends VoluntarioDbTestCase
{
    private function rodada(string $codigo = 'presencial', string $programa = 'BAJA'): int
    {
        $campanha = $this->s->rodadas->salvarCampanha($programa, 'zz-' . strtolower($programa) . '-2099', 'Campanha de teste', null, null, null);
        return $this->s->rodadas->salvarRodada($campanha, $codigo, ['nome' => 'Competição', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12']);
    }

    /**
     * The round starts with no event. An activity can be added, but not tied
     * to a prova, because a prova belongs to an event. Then the event is
     * created and linked: now it can.
     */
    public function testARoundWorksBeforeItsEventExists(): void
    {
        $rodada = $this->rodada();
        $seguranca = $this->atividade('seguranca');
        $id = $this->s->rodadas->salvarAtividade($rodada, $seguranca);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->rodadas->salvarAtividade($rodada, $seguranca, ['prova_id' => 'ZZA']));

        $this->s->rodadas->vincularEvento($rodada, '96BR');
        $this->assertSame($id, $this->s->rodadas->salvarAtividade($rodada, $seguranca, ['prova_id' => 'ZZA']), 'The same activity, updated.');
        $atividade = $this->s->rodadas->atividades($rodada)[0];
        $this->assertSame(['96BR', 'ZZA'], [$atividade['evento_id'], $atividade['prova_id']]);
    }

    /** Linking to a prova that the event does not have is refused by MySQL, and the message says nothing but the table. */
    public function testAnUnknownProvaIsRefused(): void
    {
        $rodada = $this->rodada();
        $this->s->rodadas->vincularEvento($rodada, '96BR');
        $this->recusa(Recusado::BANCO, fn() => $this->s->rodadas->salvarAtividade($rodada, $this->atividade('seguranca'), ['prova_id' => 'XXX']));
    }

    /**
     * Which events a BAJA round may be linked to: 96BR (BAJA) and 96SU
     * (BAJA_SU, a region under BAJA), but not 96AR, which is AERO's. Also not
     * another event once activities point at provas of the first one: they
     * would point at nothing.
     */
    public function testTheEventMustBeOfTheSameProgram(): void
    {
        $r = $this->s->rodadas;
        $rodada = $this->rodada();
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $r->vincularEvento($rodada, '96AR'));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $r->vincularEvento($rodada, '99ZZ'));
        $r->vincularEvento($rodada, '96SU');
        $r->vincularEvento($rodada, '96BR');
        $r->salvarAtividade($rodada, $this->atividade('seguranca'), ['prova_id' => 'ZZA']);
        $this->recusa(Recusado::EM_USO, fn() => $r->vincularEvento($rodada, '96SU'));
        $r->vincularEvento($rodada, '96BR'); // Again, the same one: nothing to do, and no complaint.
        $this->assertSame('96BR', $r->rodada($rodada)['evento_id']);
    }

    /**
     * The catalogue has Projeto > Dinâmico > Suspensão, and the round uses
     * only Projeto and Suspensão. In the round, Suspensão sits directly
     * under Projeto. If Dinâmico is added later, it takes its place between
     * them.
     */
    public function testTheRoundsTreeFollowsTheCatalogue(): void
    {
        $rodada = $this->rodada();
        [$projeto, $dinamico, $suspensao] = [$this->atividade('projeto'), $this->atividade('dinamico', 'projeto'), $this->atividade('suspensao', 'dinamico')];
        $s = $this->s->rodadas->salvarAtividade($rodada, $suspensao);
        $p = $this->s->rodadas->salvarAtividade($rodada, $projeto);
        $this->assertSame([$p], $this->s->rodadas->arvore($rodada)->acimaDe($s));
        $d = $this->s->rodadas->salvarAtividade($rodada, $dinamico);
        $this->assertSame([$d, $p], $this->s->rodadas->arvore($rodada)->acimaDe($s));
    }

    /** Copying last year's activities brings names and settings, not the provas (another event's) nor activities already there. Twice copies nothing more. */
    public function testCloningAnEarlierRound(): void
    {
        $r = $this->s->rodadas;
        [$antiga, $nova] = [$this->rodada('antiga'), $this->rodada('nova')];
        $r->vincularEvento($antiga, '96BR');
        $projeto = $this->atividade('projeto');
        $r->salvarAtividade($antiga, $projeto, ['prova_id' => 'ZZA', 'nome' => 'Projeto (nome antigo)']);
        $r->salvarAtividade($antiga, $this->atividade('suspensao', 'projeto'), ['mostrar_ao_voluntario' => false]);
        $r->salvarAtividade($nova, $projeto, ['nome' => 'Projeto']);

        $this->assertSame(1, $r->clonarAtividades($antiga, $nova));
        $this->assertSame(0, $r->clonarAtividades($antiga, $nova));
        $this->assertSame([['Projeto', 1, null], [null, 0, null]], array_map(fn($a) => [$a['nome'], (int) $a['mostrar_ao_voluntario'], $a['prova_id']], $r->atividades($nova)));
    }

    /** Moving Projeto to below Suspensão, which is below it, is refused, and the catalogue stays as it was. */
    public function testTheCatalogueRefusesLoops(): void
    {
        $projeto = $this->atividade('projeto');
        $suspensao = $this->atividade('suspensao', 'projeto');
        $this->recusa(Recusado::LACO, fn() => $this->atividade('projeto', 'suspensao'));
        $this->assertSame([$projeto], $this->s->cadastros->arvoreDoCatalogo()->acimaDe($suspensao));
    }

    /**
     * BAJA's catalogue also serves BAJA_SU, which is under it. AERO does not
     * see it, and may have an activity with the same code.
     */
    public function testACatalogueServesTheProgramsBelowIt(): void
    {
        $doBaja = $this->atividade('seguranca');
        $this->assertSame($doBaja, $this->s->cadastros->idDoCodigo('atividade_catalogo', 'BAJA_SU', 'zz-seguranca'));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->cadastros->idDoCodigo('atividade_catalogo', 'AERO', 'zz-seguranca'));
        $this->assertNotSame($doBaja, $this->atividade('seguranca', programa: 'AERO'));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->rodadas->salvarAtividade($this->rodada('presencial', 'AERO'), $doBaja));
    }

    /** Suspensão is moved to under Projeto in the catalogue, after the round already had both. The round's tree follows by itself. */
    public function testMovingInTheCatalogueMovesInTheRounds(): void
    {
        $rodada = $this->rodada();
        $p = $this->s->rodadas->salvarAtividade($rodada, $this->atividade('projeto'));
        $s = $this->s->rodadas->salvarAtividade($rodada, $this->atividade('suspensao'));
        $this->assertSame([], $this->s->rodadas->arvore($rodada)->acimaDe($s));
        $this->atividade('suspensao', 'projeto');
        $this->assertSame([$p], $this->s->rodadas->arvore($rodada)->acimaDe($s));
    }

    /** Two people lead Segurança; then only one does. The same person twice is once. */
    public function testWhoLeadsAnActivity(): void
    {
        $id = $this->s->rodadas->salvarAtividade($this->rodada(), $this->atividade('seguranca'));
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        $this->s->rodadas->definirLideres($id, [$bia, $ana, $ana]);
        $this->assertSame([$ana, $bia], $this->s->rodadas->lideres($id));
        $this->s->rodadas->definirLideres($id, [$bia]);
        $this->assertSame([$bia], $this->s->rodadas->lideres($id));
    }
}
