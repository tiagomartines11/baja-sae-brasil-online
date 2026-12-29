<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Historico;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * What people did: written once, never changed (BAJAAPP-119).
 *
 * WHY IT MATTERS
 *
 * History decides who gets a place next year. If a row could be edited, no
 * one could tell later whether it was always so. So a mistake is corrected by
 * a NEW row that points at the wrong one and says why, and both stay.
 *
 * In each test a made-up person, Ana, has worked at made-up events.
 */
#[Group('voluntarios')]
final class HistoricoTest extends VoluntarioDbTestCase
{
    private int $ana;
    private int $projeto;
    private int $suspensao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->pessoa('Ana Teste Exemplo');
        $this->projeto = $this->atividade('projeto');
        $this->atividade('dinamico', 'projeto');
        $this->suspensao = $this->atividade('suspensao', 'dinamico');
    }

    private function fato(array $mudancas = []): array
    {
        return $mudancas + ['atividade_catalogo_id' => $this->suspensao, 'certeza' => Historico::ALOCADO, 'evento_id' => '96BR', 'ano' => 2099];
    }

    /** MySQL itself refuses to change or delete a history row, even for somebody typing SQL by hand. */
    public function testMysqlRefusesToChangeOrDeleteAFact(): void
    {
        $id = $this->s->historico->registrar($this->ana, $this->fato(), null);
        foreach (["UPDATE voluntario_historico SET ano = 2098 WHERE historico_id = $id", "DELETE FROM voluntario_historico WHERE historico_id = $id"] as $sql) {
            try {
                $this->con->exec($sql);
                $this->fail("MySQL accepted: $sql");
            } catch (Throwable $e) {
                $pdo = $e instanceof PDOException ? $e : $e->getPrevious();
                $this->assertSame('45000', $pdo?->errorInfo[0], 'Refused by our trigger, not by something else.');
            }
        }
        $this->assertSame(1, $this->quantas('voluntario_historico', "historico_id = $id AND ano = 2099"));
    }

    /**
     * Ana was recorded on Suspensão, but it was Projeto. After the
     * correction only Projeto counts, both rows are still there, and the
     * new one kept everything that was not wrong.
     */
    public function testACorrectionReplacesTheOldRowWithoutErasingIt(): void
    {
        $errada = $this->s->historico->registrar($this->ana, $this->fato(['dia' => '2099-03-10']), null);
        $certa = $this->s->historico->corrigir($errada, ['atividade_catalogo_id' => $this->projeto], 'Estava na linha errada', null);

        $vigentes = $this->s->historico->vigentes($this->ana, Historico::CERTEZAS);
        $this->assertSame([[$certa, $this->projeto, '2099-03-10']], array_map(fn($h) => [(int) $h['historico_id'], (int) $h['atividade_catalogo_id'], $h['dia']], $vigentes));
        $this->assertSame(2, $this->quantas('voluntario_historico', "pessoa_id = {$this->ana}"));
    }

    /** Cancelled: it did not happen. Nothing counts any more, and the reason is kept. */
    public function testACancelledFactNoLongerCounts(): void
    {
        $id = $this->s->historico->registrar($this->ana, $this->fato(), null);
        $this->s->historico->anular($id, 'Era de outra pessoa', null);
        $this->assertSame([], $this->s->historico->vigentes($this->ana, Historico::CERTEZAS));
        $this->assertSame([], $this->s->historico->experiencia($this->ana, Historico::CERTEZAS));
    }

    /**
     * What a correction may not do: come without a reason; correct a row that
     * was already corrected (two "right" versions at once); or move the fact
     * to another person (erasing one of them would leave the other's story
     * with a hole).
     */
    public function testCorrectionsThatAreRefused(): void
    {
        $h = $this->s->historico;
        $id = $h->registrar($this->ana, $this->fato(), null);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $h->corrigir($id, ['ano' => 2098], '  ', null));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $h->corrigir($id, ['pessoa_id' => 1], 'motivo', null));
        $h->corrigir($id, ['ano' => 2098], 'motivo', null);
        $this->recusa(Recusado::JA_CORRIGIDO, fn() => $h->corrigir($id, ['ano' => 2097], 'motivo', null));
        $this->assertCount(1, $h->vigentes($this->ana, Historico::CERTEZAS));
    }

    /** A fact needs an activity, an event, a year and a known level of certainty, and dates that exist. */
    public function testIncompleteFactsAreRefused(): void
    {
        foreach ([['certeza' => 'talvez'], ['evento_id' => null], ['ano' => 0], ['dia' => '2099-02-30'], ['resultado' => 'ótimo'], ['nota' => 'x']] as $mudanca) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->historico->registrar($this->ana, $this->fato($mudanca), null));
        }
    }

    /**
     * Ana SAYS she did Projeto in 2098, and our records say she was assigned
     * to Suspensão in 2099. A rule that only trusts our records sees one
     * event; one that also trusts what people say sees two. A rule that does
     * not say which is refused: there is no quiet default.
     */
    public function testEveryQuestionSaysWhichCertaintyItAccepts(): void
    {
        $this->s->historico->registrar($this->ana, $this->fato(), null);
        $this->s->historico->registrar($this->ana, ['atividade_catalogo_id' => $this->projeto, 'certeza' => Historico::DECLARADO, 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);

        $this->assertSame(1, $this->s->historico->experiencia($this->ana, [Historico::ALOCADO])[$this->projeto], 'Suspensão counts for Projeto, two levels above.');
        $this->assertSame(2, $this->s->historico->experiencia($this->ana, [Historico::ALOCADO, Historico::DECLARADO])[$this->projeto]);
        $this->assertArrayNotHasKey($this->suspensao, $this->s->historico->experiencia($this->ana, [Historico::DECLARADO]), 'Projeto does not count for what is below it.');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->historico->experiencia($this->ana, []));
    }

    /** Someone who was absent, or never delivered the report, was assigned but gained no experience. */
    public function testBeingAbsentIsNotExperience(): void
    {
        foreach (['ausente', 'nao_entregue'] as $i => $resultado) {
            $this->s->historico->registrar($this->ana, $this->fato(['resultado' => $resultado, 'ano' => 2099 - $i]), null);
        }
        $this->assertSame([], $this->s->historico->experiencia($this->ana, Historico::CERTEZAS));
    }

    /**
     * Our records assigned Ana to Suspensão on Friday and Saturday. The event
     * recorded that she did not come on Friday. Friday no longer counts, even
     * for a rule that only looks at our records; Saturday does. When she is
     * also recorded absent for the whole event, nothing is left.
     */
    public function testARecordedAbsenceUndoesTheAssignment(): void
    {
        $h = $this->s->historico;
        $h->registrar($this->ana, $this->fato(['dia' => '2099-03-10']), null);
        $h->registrar($this->ana, $this->fato(['dia' => '2099-03-10', 'certeza' => Historico::CONFIRMADO, 'resultado' => 'ausente']), null);
        $this->assertSame([], $h->experiencia($this->ana, [Historico::ALOCADO]));
        $h->registrar($this->ana, $this->fato(['dia' => '2099-03-11']), null);
        $this->assertSame(1, $h->experiencia($this->ana, [Historico::ALOCADO])[$this->projeto]);
        $h->registrar($this->ana, $this->fato(['certeza' => Historico::CONFIRMADO, 'resultado' => 'ausente']), null);
        $this->assertSame([], $h->experiencia($this->ana, Historico::CERTEZAS));
    }

    /** The other way round: she only SAYS she was absent, and the event recorded her present. The better source wins. */
    public function testAWeakerAbsenceDoesNotUndoAStrongerPresence(): void
    {
        $h = $this->s->historico;
        $h->registrar($this->ana, $this->fato(['certeza' => Historico::CONFIRMADO, 'resultado' => 'presente']), null);
        $h->registrar($this->ana, $this->fato(['certeza' => Historico::DECLARADO, 'resultado' => 'ausente']), null);
        $this->assertSame(1, $h->experiencia($this->ana, Historico::CERTEZAS)[$this->projeto]);
    }

    /** The event was wrong: it was one that is not in the system. Giving its name takes the old code away, so the wrong event no longer counts. */
    public function testCorrectingTheEvent(): void
    {
        $h = $this->s->historico;
        $id = $h->registrar($this->ana, $this->fato(), null);
        $id = $h->corrigir($id, ['evento_texto' => 'Etapa antiga'], 'Era outro evento', null);
        $this->assertSame([null, 'Etapa antiga'], [$h->vigentes($this->ana, Historico::CERTEZAS)[0]['evento_id'], $h->vigentes($this->ana, Historico::CERTEZAS)[0]['evento_texto']]);
        $h->corrigir($id, ['evento_id' => '96SU'], 'Era este', null);
        $this->assertSame(['96SU', null], [$h->vigentes($this->ana, Historico::CERTEZAS)[0]['evento_id'], $h->vigentes($this->ana, Historico::CERTEZAS)[0]['evento_texto']]);
    }

    /** "Nacional 2098" and "NACIONAL  2098" are one event, not two. */
    public function testAnEventByNameIsOneEventHoweverItIsTyped(): void
    {
        foreach (['Nacional 2098', 'NACIONAL  2098'] as $texto) {
            $this->s->historico->registrar($this->ana, ['atividade_catalogo_id' => $this->projeto, 'certeza' => Historico::ALOCADO, 'evento_texto' => $texto, 'ano' => 2098], null);
        }
        $this->assertSame(1, $this->s->historico->experiencia($this->ana, [Historico::ALOCADO])[$this->projeto]);
    }
}
