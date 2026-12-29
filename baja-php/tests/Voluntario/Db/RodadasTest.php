<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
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
        return $this->s->rodadas->salvarRodada($campanha, $codigo, ['nome' => 'Competição', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12'], null);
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
        $id = $this->s->rodadas->salvarAtividade($rodada, $seguranca, [], null);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->rodadas->salvarAtividade($rodada, $seguranca, ['prova_id' => 'ZZA'], null));

        $this->s->rodadas->gravarEvento($rodada, '96BR');
        $this->assertSame($id, $this->s->rodadas->salvarAtividade($rodada, $seguranca, ['prova_id' => 'ZZA'], null), 'The same activity, updated.');
        $atividade = $this->s->rodadas->atividades($rodada)[0];
        $this->assertSame(['96BR', 'ZZA'], [$atividade['evento_id'], $atividade['prova_id']]);
    }

    /** Linking to a prova that the event does not have is refused by MySQL, and the message says nothing but the table. */
    public function testAnUnknownProvaIsRefused(): void
    {
        $rodada = $this->rodada();
        $this->s->rodadas->gravarEvento($rodada, '96BR');
        $this->recusa(Recusado::BANCO, fn() => $this->s->rodadas->salvarAtividade($rodada, $this->atividade('seguranca'), ['prova_id' => 'XXX'], null));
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
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $r->gravarEvento($rodada, '96AR'));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $r->gravarEvento($rodada, '99ZZ'));
        $r->gravarEvento($rodada, '96SU');
        $r->gravarEvento($rodada, '96BR');
        $r->salvarAtividade($rodada, $this->atividade('seguranca'), ['prova_id' => 'ZZA'], null);
        $this->recusa(Recusado::EM_USO, fn() => $r->gravarEvento($rodada, '96SU'));
        $r->gravarEvento($rodada, '96BR'); // Again, the same one: nothing to do, and no complaint.
        $this->assertSame('96BR', $r->rodada($rodada)['evento_id']);
    }

    /**
     * HR chooses the event on a page, from a list. A round of March 2099 of
     * the program BAJA is offered BAJA's events and those of its regions, never
     * AERO's. The events of 2099 come before those of other years, and once
     * one is linked it comes first.
     */
    public function testTheEventsHrMayChoose(): void
    {
        $r = $this->s->rodadas;
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('BAJA'));
        $rodada = $this->rodada();
        $eventos = $r->eventosPossiveis($rodada, $rh);
        $codigos = array_column($eventos, 'evento_id');
        $this->assertContains('96BR', $codigos);
        $this->assertContains('96SU', $codigos);
        $this->assertNotContains('96AR', $codigos);
        $anos = array_column($eventos, 'ano');
        $de2099 = count(array_keys($anos, 2099, true));
        $this->assertSame(array_fill(0, $de2099, 2099), array_slice($anos, 0, $de2099), 'The year of the round comes first.');
        $this->assertSame([], array_filter(array_column($eventos, 'atual')));

        $r->vincularEvento($rodada, '96SU', $rh);
        $primeiro = $r->eventosPossiveis($rodada, $rh)[0];
        $this->assertSame(['96SU', true], [$primeiro['evento_id'], $primeiro['atual']]);
        $this->assertStringNotContainsString('&nbsp;', implode(array_column($eventos, 'nome')));
    }

    /**
     * WITHOUT THIS A JUDGE COULD DO THEIR WORK IN THE WHOLE EVENT.
     *
     * Last year, in 96BR, Segurança was at the prova ZZA, Projeto at ZZB, and
     * Final at the queue 1. HR copies the event, and in January links it to
     * the new one, 96SU, which has a prova ZZA and nothing else. Segurança is
     * connected by itself. The page has to say that the other two were not.
     */
    public function testLinkingTheEventConnectsTheActivitiesByCode(): void
    {
        $r = $this->s->rodadas;
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('BAJA'));
        $antiga = $this->rodada();
        $r->gravarEvento($antiga, '96BR');
        foreach (['seguranca' => ['prova_id' => 'ZZA'], 'projeto' => ['prova_id' => 'ZZB'], 'final' => ['fila_id' => 1], 'cozinha' => []] as $codigo => $lugar) {
            $r->salvarAtividade($antiga, $this->atividade($codigo), $lugar, null);
        }
        $nova = $this->rodada('copia');
        $r->clonarAtividades($antiga, $nova, null);
        $ligadas = fn(int $rodada): array => array_map(static fn(array $a) => [$a['evento_id'], $a['prova_id'], $a['fila_id']], $r->atividades($rodada));
        $this->assertSame(array_fill(0, 4, [null, null, null]), $ligadas($nova), 'The copy has no event, so it can point at nothing yet.');

        $feito = $r->vincularEvento($nova, '96SU', $rh);
        $this->assertSame([['prova', 'ZZA']], array_map(static fn(array $a) => [$a['tipo'], $a['codigo']], $feito['ligadas']));
        $this->assertEqualsCanonicalizing([['prova', 'ZZB'], ['fila', '1']], array_map(static fn(array $a) => [$a['tipo'], $a['codigo']], $feito['sem']), 'Cozinha was never at a place, so it is not missing one.');
        $this->assertCount(1, array_filter($ligadas($nova), static fn(array $a) => $a === ['96SU', 'ZZA', null]));

        // Somebody creates the prova later. Linking the same event again finds it, and leaves the first alone.
        $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome) VALUES ('96SU', 'ZZB', 'Projeto')");
        $feito = $r->vincularEvento($nova, '96SU', $rh);
        $this->assertSame([['ZZB'], ['1']], [array_column($feito['ligadas'], 'codigo'), array_column($feito['sem'], 'codigo')]);

        // It was the wrong event. All of them move to the right one, which has the queue too.
        $feito = $r->vincularEvento($nova, '96BR', $rh);
        $this->assertSame([3, []], [count($feito['ligadas']), $feito['sem']]);
        $this->assertSame(array_fill(0, 3, '96BR'), array_column(array_filter($ligadas($nova), static fn(array $a) => $a[1] !== null || $a[2] !== null), 0));
    }

    /** The one the round's year asks for comes before a newer one: a round of 2098 is not offered 2099 first. */
    public function testTheYearOfTheRoundComesFirst(): void
    {
        $this->con->exec("INSERT INTO evento (evento_id, titulo, ano, ativo, programa_id, data) VALUES ('96ZX', 'De 2098', 2098, 0, 'BAJA', 'a definir')");
        $campanha = $this->s->rodadas->salvarCampanha('BAJA', 'zz-2098', 'Campanha', null, null, null);
        $rodada = $this->s->rodadas->salvarRodada($campanha, 'r', ['nome' => 'R', 'conclusao' => 'presenca', 'inicio' => '2098-03-10', 'fim' => '2098-03-12'], null);
        $eventos = $this->s->rodadas->eventosPossiveis($rodada, $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('BAJA')));
        $this->assertSame(['96ZX', 'De 2098', 2098, false], array_values($eventos[0]));
        $this->assertSame(2099, $eventos[1]['ano']);
    }

    /**
     * Linking is for who manages the volunteers of that program: not for
     * HR of another program, nor for somebody who is only a judge. A round
     * that does not exist gets the same words. Who did it stays on record.
     */
    public function testWhoMayLinkTheEvent(): void
    {
        $r = $this->s->rodadas;
        $rodada = $this->rodada();
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('BAJA'));
        $palavras = [];
        foreach ([[$this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO')), $rodada], [$this->usuarioCom('regional', 'volunteer_hr', ScopeNode::programa('BAJA_SU')), $rodada], [$rh, 999999999]] as [$quem, $qual]) {
            $palavras[] = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $r->vincularEvento($qual, '96BR', $quem))->getMessage();
            $palavras[] = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $r->eventosPossiveis($qual, $quem))->getMessage();
        }
        $this->assertCount(1, array_unique($palavras));
        $this->assertNull($r->rodada($rodada)['evento_id']);

        $r->vincularEvento($rodada, '96BR', $rh);
        $agora = $this->clock->now()->format('Y-m-d H:i:s');
        $this->assertSame(['96BR', $rh->getUserId(), $agora], array_map(static fn(string $c) => $r->rodada($rodada)[$c], ['evento_id', 'evento_vinculado_por', 'evento_vinculado_em']));
        // The same rules as for the file: an event of another program is not possible.
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $r->vincularEvento($rodada, '96AR', $rh));

        // The same event again changes nothing, not even who did it.
        $this->clock->moveTo('2099-03-02 10:00:00');
        $r->vincularEvento($rodada, '96BR', $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('BAJA')));
        $this->assertSame([$rh->getUserId(), $agora], [$r->rodada($rodada)['evento_vinculado_por'], $r->rodada($rodada)['evento_vinculado_em']]);
    }

    /** People read the result as the result of that event. After it is published, HR's page cannot change the event any more. */
    public function testAPublishedRoundKeepsItsEvent(): void
    {
        $r = $this->s->rodadas;
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('BAJA'));
        $r->vincularEvento($rodada = $this->rodada(), '96BR', $rh);
        $this->banco->executar("UPDATE voluntario_rodada SET resultado_publicado_em = '2099-03-01 10:00:00' WHERE rodada_id = ?", [$rodada]);
        $this->recusa(Recusado::ESTADO, fn() => $r->vincularEvento($rodada, '96SU', $rh));
        $r->vincularEvento($rodada, '96BR', $rh);
        $this->assertSame('96BR', $r->rodada($rodada)['evento_id']);
    }

    /** The page puts the choice of the event next to this message. It knows the case by a code, not by comparing sentences. */
    public function testWhatNeedsTheEventSaysSo(): void
    {
        $rodada = $this->rodada();
        $this->assertSame(Recusado::SEM_EVENTO, $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->rodadas->salvarAtividade($rodada, $this->atividade('seguranca'), ['prova_id' => 'ZZA'], null))->codigo);
        $this->assertNull($this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->rodadas->rodada(999999999))->codigo);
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
        $s = $this->s->rodadas->salvarAtividade($rodada, $suspensao, [], null);
        $p = $this->s->rodadas->salvarAtividade($rodada, $projeto, [], null);
        $this->assertSame([$p], $this->s->rodadas->arvore($rodada)->acimaDe($s));
        $d = $this->s->rodadas->salvarAtividade($rodada, $dinamico, [], null);
        $this->assertSame([$d, $p], $this->s->rodadas->arvore($rodada)->acimaDe($s));
    }

    /** Copying last year's activities brings names and settings, not the provas (another event's) nor activities already there. Twice copies nothing more. */
    public function testCloningAnEarlierRound(): void
    {
        $r = $this->s->rodadas;
        [$antiga, $nova] = [$this->rodada('antiga'), $this->rodada('nova')];
        $r->gravarEvento($antiga, '96BR');
        $projeto = $this->atividade('projeto');
        $r->salvarAtividade($antiga, $projeto, ['prova_id' => 'ZZA', 'nome' => 'Projeto (nome antigo)'], null);
        $r->salvarAtividade($antiga, $this->atividade('suspensao', 'projeto'), ['mostrar_ao_voluntario' => false], null);
        $r->salvarAtividade($nova, $projeto, ['nome' => 'Projeto'], null);

        $this->assertSame(1, $r->clonarAtividades($antiga, $nova, null));
        $this->assertSame(0, $r->clonarAtividades($antiga, $nova, null));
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
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->rodadas->salvarAtividade($this->rodada('presencial', 'AERO'), $doBaja, [], null));
    }

    /** Suspensão is moved to under Projeto in the catalogue, after the round already had both. The round's tree follows by itself. */
    public function testMovingInTheCatalogueMovesInTheRounds(): void
    {
        $rodada = $this->rodada();
        $p = $this->s->rodadas->salvarAtividade($rodada, $this->atividade('projeto'), [], null);
        $s = $this->s->rodadas->salvarAtividade($rodada, $this->atividade('suspensao'), [], null);
        $this->assertSame([], $this->s->rodadas->arvore($rodada)->acimaDe($s));
        $this->atividade('suspensao', 'projeto');
        $this->assertSame([$p], $this->s->rodadas->arvore($rodada)->acimaDe($s));
    }

    /** Two people lead Segurança; then only one does. The same person twice is once. */
    public function testWhoLeadsAnActivity(): void
    {
        $id = $this->s->rodadas->salvarAtividade($this->rodada(), $this->atividade('seguranca'), [], null);
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        $this->s->rodadas->definirLideres($id, [$bia, $ana, $ana], null);
        $this->assertSame([$ana, $bia], $this->s->rodadas->lideres($id));
        $this->s->rodadas->definirLideres($id, [$bia], null);
        $this->assertSame([$bia], $this->s->rodadas->lideres($id));
    }
}
