<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\EventLinks\Link;
use Baja\EventLinks\LinkStore;
use Baja\EventLinks\Section;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * juiz/evento.php, an event's settings page, through the real page
 * (BAJAAPP-115).
 *
 * Three things changed there, each with its story below:
 *
 *   1. "Evento padrão site?" (em_andamento) now needs authority on the
 *      platform itself (programa.manage there, a platform admin's): it
 *      decides what every address of a program's site without an event
 *      shows. Since BAJAAPP-96 there is one per program;
 *   2. moving an event to another program needs evento.manage on the
 *      program it LEAVES as well as on the one it goes to, asks for a
 *      confirmation that says who gains and who loses access, and is
 *      written in the audit trail;
 *   3. creating and deleting an event are written in the audit trail, and
 *      deleting it takes away every grant on it.
 *
 * Who is who in these tests (made-up users, RbacDbTestCase's world):
 *   - "evt" manages the event 96BR only (event_manager on 96BR, in BAJA);
 *   - "mover" manages 96BR and the whole AERO program, not BAJA;
 *   - "both" manages both programs, BAJA and AERO (program_manager on each);
 *   - "admin" is a platform admin.
 */
#[Group('rbac')]
final class EventoPageTest extends RbacPageTestCase
{
    /** An event this test creates through the page; removed after each test. */
    private const NEW_EVENT = '96NE';
    /** Events of other programs, for the tests of the default event per program and of cloning. */
    private const FORMULA_EVENTS = ['96FO', '95FO'];

    /** The site's default events before the test, put back after it whatever happens. */
    private array $defaultBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeOwnEvents();
        $this->defaultBefore = $this->defaultEvents();
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('mover'), 'event_manager', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('mover'), 'program_manager', ScopeNode::programa('AERO'));
        $this->giveDirectly($this->user('both'), 'program_manager', ScopeNode::programa('BAJA'));
        $this->giveDirectly($this->user('both'), 'program_manager', ScopeNode::programa('AERO'));
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
    }

    private function removeOwnEvents(): void
    {
        $this->con->exec("DELETE FROM evento WHERE evento_id IN ('" . implode("','", [self::NEW_EVENT, ...self::FORMULA_EVENTS]) . "')");
    }

    /** A made-up Fórmula event, in the database and nothing else. */
    private function formulaEvent(string $id, int $ano, string $presidente = '', bool $default = false): void
    {
        $this->con->prepare(
            "INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, programa_id, presidente, em_andamento)
             VALUES (?, 'Fixture BAJAAPP-96', 'Evento de teste (Fórmula)', 0, ?, '[]', 0, 'FORMULA', ?, ?)"
        )->execute([$id, $ano, $presidente, (int) $default]);
    }

    protected function tearDown(): void
    {
        $this->removeOwnEvents();
        // The default event is real data (the dev seed's 26BR): put it back.
        $this->con->exec('UPDATE evento SET em_andamento = 0');
        $restore = $this->con->prepare('UPDATE evento SET em_andamento = 1 WHERE evento_id = ?');
        foreach ($this->defaultBefore as $evento) {
            $restore->execute([$evento]);
        }
        parent::tearDown();
    }

    /** What the event form sends when "Atualizar" is pressed on 96BR, changing nothing but $changes. */
    private function formOf96BR(array $changes = []): array
    {
        return $changes + [
            'act' => 'Atualizar',
            'titulo' => 'Fixture BAJAAPP-12', 'nome' => 'Evento de teste (RBAC)', 'programa' => 'Nacional', 'ano' => '2099',
            'carga_horaria' => '10', 'menu' => '{}', 'programa_id' => 'BAJA', 'ativo' => '0',
            'data' => '10 a 12 de março de 2099', 'data_inicio' => '2099-03-10', 'data_fim' => '2099-03-12',
            'local' => '', 'presidente' => '', 'mandato' => '',
        ];
    }

    private function programOf(string $evento): ?string
    {
        return $this->value('SELECT programa_id FROM evento WHERE evento_id = ?', [$evento]);
    }

    /** The events that are the site's default (em_andamento) now. */
    private function defaultEvents(): array
    {
        return $this->con->query('SELECT evento_id FROM evento WHERE em_andamento = 1 ORDER BY evento_id')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** The audit rows about one place written by this test's users, as [action, details]. */
    private function auditOf(string $scopeType, string $scopeId): array
    {
        $rows = array_filter($this->auditRows(), fn($row) => $row['scope_type'] === $scopeType && $row['scope_id'] === $scopeId);
        return array_values(array_map(fn($row) => [$row['action'], json_decode((string) $row['details'], true)], $rows));
    }

    // --- 1. The site's default event --------------------------------------------------

    /**
     * SITUATION: the review's reproduction. "evt", who manages only 96BR,
     * saves 96BR's form with "Evento padrão site?" ticked.
     * USED TO: make 96BR the default event of the whole site, turning it
     * off on every other event: every address without an event in it then
     * showed 96BR, for every program.
     * EXPECTED: the rest of the form is saved, the tick is ignored, the
     * default event is still the one it was, and the page says why.
     */
    public function testAnEventManagerCannotMakeTheirEventTheSiteDefault(): void
    {
        $before = $this->defaultEvents();

        $saved = $this->submitAs('evt', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['em_andamento' => '1', 'local' => 'Pista nova']));

        $this->assertSame(302, $saved['status']);
        $this->assertSame($before, $this->defaultEvents(), 'the default event did not change');
        $this->assertSame('Pista nova', $this->value("SELECT local FROM evento WHERE evento_id = '96BR'"), 'the rest was saved');
        $this->assertStringContainsString('padrao=recusado', $saved['location']);

        $page = $this->openAs('evt', '96BR', 'evento.php', ['id' => '96BR', 'padrao' => 'recusado']);
        $this->assertStringContainsString('id="padrao-recusado"', $page['body']);
        $this->assertStringContainsString('Só quem administra a plataforma pode mudar o evento padrão do site', $page['body'],
            'the form itself says why the box is not available');
    }

    /**
     * SITUATION: a platform admin does the same.
     * EXPECTED: 96BR becomes the only default event.
     *
     * And a manager of BOTH programs, BAJA and AERO, who manages a lot but
     * not the platform, is still refused. (The real default
     * event of the dev database is put back afterwards.)
     */
    public function testAPlatformAdminCanChangeTheSiteDefault(): void
    {
        $saved = $this->submitAs('admin', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['em_andamento' => '1']));

        $this->assertSame(302, $saved['status']);
        $this->assertSame(['96BR'], $this->defaultEvents());
        $this->assertStringNotContainsString('padrao=recusado', $saved['location']);

        // Back to 96SE as the default, then "both" tries to move it to 96BR.
        $this->con->exec("UPDATE evento SET em_andamento = (evento_id = '96SE')");
        $byBoth = $this->submitAs('both', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['em_andamento' => '1']));
        $this->assertStringContainsString('padrao=recusado', $byBoth['location']);
        $this->assertSame(['96SE'], $this->defaultEvents());
    }

    /**
     * SITUATION: Fórmula has its default event, 96FO. The platform admin
     * then makes 96BR Baja's.
     * USED TO: take the mark off every other event, so Fórmula's site would
     * have lost its default the day Baja changed its own.
     * EXPECTED: Baja's old default loses the mark, 96FO keeps it.
     */
    public function testEachProgramKeepsItsOwnDefaultEvent(): void
    {
        $this->formulaEvent('96FO', 2099, default: true);

        $saved = $this->submitAs('admin', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['em_andamento' => '1']));

        $this->assertSame(302, $saved['status']);
        $this->assertSame(['96BR', '96FO'], $this->defaultEvents());
    }

    /**
     * SITUATION: 96BR is Baja's default event, and it is moved to Fórmula
     * (it had been created in the wrong program), where 96FO is the default.
     * EXPECTED: the confirmation says that 96BR stops being the default;
     * once confirmed, 96FO is still Fórmula's only one. Without this Fórmula
     * would have two, and its site would open whichever came first.
     *
     * Moved to a region of Baja instead, it stays the default: the regions
     * and Baja share one site.
     */
    public function testADefaultEventThatMovesToAnotherProgramLeavesTheMarkBehind(): void
    {
        $this->formulaEvent('96FO', 2099, default: true);
        $this->con->exec("UPDATE evento SET em_andamento = 1 WHERE evento_id = '96BR'");
        $this->con->exec("UPDATE evento SET em_andamento = 0 WHERE evento_id NOT IN ('96BR', '96FO')");

        $region = $this->submitAs('admin', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['programa_id' => 'BAJA_SU', 'confirmar_programa' => 'BAJA_SU']));
        $this->assertSame(302, $region['status']);
        $this->assertSame(['96BR', '96FO'], $this->defaultEvents());

        $asked = $this->submitAs('admin', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['programa_id' => 'FORMULA']));
        $this->assertStringContainsString('O evento 96BR deixa de ser o evento padrão do site', $asked['body']);
        $this->assertSame(['96BR', '96FO'], $this->defaultEvents(), 'nothing saved before confirming');

        $moved = $this->submitAs('admin', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['programa_id' => 'FORMULA', 'confirmar_programa' => 'FORMULA']));
        $this->assertSame(302, $moved['status']);
        $this->assertSame('FORMULA', $this->programOf('96BR'));
        $this->assertSame(['96FO'], $this->defaultEvents());
    }

    // --- 2. Moving an event to another program --------------------------------------------

    /**
     * SITUATION: the review's reproduction. "mover" manages 96BR and the
     * AERO program, but not BAJA, where 96BR is. They save 96BR's form
     * with the program changed to AERO.
     * USED TO: move it (only the TARGET program was checked). BAJA's own
     * managers then could no longer see the event, nor take mover's grant
     * on it away, and nothing was in the audit trail.
     * EXPECTED: refused; 96BR stays in BAJA.
     */
    public function testMovingAnEventOutNeedsAuthorityOnTheProgramItLeaves(): void
    {
        $answer = $this->submitAs('mover', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['programa_id' => 'AERO', 'confirmar_programa' => 'AERO']));

        $this->assertSame(Authorization::REFUSAL, trim($answer['body']));
        $this->assertSame('BAJA', $this->programOf('96BR'));
    }

    /**
     * SITUATION: "both" manages both programs and moves 96BR from BAJA to
     * AERO.
     * EXPECTED: first a confirmation, saving nothing, that names who gains
     * access (the roles on AERO) and who loses it (the roles on BAJA), with
     * their counts; then, confirmed, the move, and an evento.move audit
     * row from BAJA to AERO.
     */
    public function testMovingAnEventIsConfirmedFirstThenAudited(): void
    {
        $asked = $this->submitAs('both', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['programa_id' => 'AERO']));

        $this->assertSame(200, $asked['status']);
        $this->assertStringContainsString('id="confirmar-programa"', $asked['body']);
        $this->assertMatchesRegularExpression('/Passam a alcançar o evento 96BR: os papéis dados em programa AERO \(\d+ pap/u', $asked['body']);
        $this->assertMatchesRegularExpression('/Deixam de alcançar o evento 96BR: os papéis dados em programa BAJA \(\d+ pap/u', $asked['body']);
        $this->assertStringContainsString('name="confirmar_programa" value="AERO"', $asked['body']);
        $this->assertSame('BAJA', $this->programOf('96BR'), 'nothing saved before confirming');
        $this->assertSame([], $this->auditOf('evento', '96BR'));

        $confirmed = $this->submitAs('both', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR(['programa_id' => 'AERO', 'confirmar_programa' => 'AERO']));

        $this->assertSame(302, $confirmed['status']);
        $this->assertSame('AERO', $this->programOf('96BR'));
        $this->assertEquals([['evento.move', ['from' => 'BAJA', 'to' => 'AERO']]], $this->auditOf('evento', '96BR'));
    }

    /**
     * SITUATION: a save that keeps the event in its program.
     * EXPECTED: no confirmation and no evento.move row: it is not a move.
     */
    public function testSavingWithoutChangingTheProgramIsNotAMove(): void
    {
        $saved = $this->submitAs('evt', '96BR', 'evento.php', ['id' => '96BR'], $this->formOf96BR());

        $this->assertSame(302, $saved['status']);
        $this->assertSame([], $this->auditOf('evento', '96BR'));
    }

    // --- 3. Creating and deleting -----------------------------------------------------------

    /**
     * SITUATION: a platform admin creates an event in BAJA.
     * EXPECTED: an evento.create audit row naming its program.
     */
    public function testCreatingAnEventIsAudited(): void
    {
        $created = $this->submitAs('admin', '96BR', 'evento.php', ['novo' => 'true'], [
            'act' => 'Salvar', 'evento_id' => self::NEW_EVENT,
        ] + $this->formOf96BR(['act' => 'Salvar']));

        $this->assertSame(302, $created['status']);
        $this->assertSame('BAJA', $this->programOf(self::NEW_EVENT));
        $this->assertEquals([['evento.create', ['programa_id' => 'BAJA']]], $this->auditOf('evento', self::NEW_EVENT));
    }

    /**
     * SITUATION: a platform admin types a wrong code for a new event: three
     * letters, small letters, no year.
     * USED TO: create it. No address can open such an event (nginx reads the
     * code from the address, and only a whole one), and the archive of its
     * results would fail every night.
     * EXPECTED: not saved, and the page says what a code looks like.
     */
    public function testANewEventNeedsAnEventCode(): void
    {
        $count = fn(): int => (int) $this->value('SELECT COUNT(*) FROM evento');
        $before = $count();

        foreach (['27F', '27fo', 'FO27', '../x'] as $code) {
            $answer = $this->submitAs('admin', '96BR', 'evento.php', ['novo' => 'true'], ['act' => 'Salvar', 'evento_id' => $code] + $this->formOf96BR());
            $this->assertSame(200, $answer['status'], $code);
            $this->assertStringContainsString('id="codigo-invalido"', $answer['body'], $code);
        }
        $this->assertSame($before, $count());
    }

    /**
     * SITUATION: 95FO, last year's Fórmula, is cloned into 96FO. SAE's
     * president changes, so a clone takes the name from the newest national
     * event instead of copying last year's.
     * USED TO: take it from the newest national event of ANY program, so
     * Fórmula's would come with whatever Baja's says.
     * EXPECTED: from Fórmula's. The clone is a Fórmula event, not marked as
     * default and not listed.
     */
    public function testACloneTakesThePresidentFromItsOwnProgram(): void
    {
        // Older than Baja's newest national, so that looking at every program
        // would find Baja's president first.
        $this->formulaEvent('95FO', 2010, presidente: 'Presidente de teste');

        $cloned = $this->submitAs('admin', '96BR', 'clonar_evento.php', [], ['ref_evento_id' => '95FO', 'novo_evento_id' => '96FO']);

        $this->assertSame('evento.php?id=96FO', $cloned['location'], $cloned['body']);
        $this->assertSame('FORMULA', $this->programOf('96FO'));
        $this->assertSame('Presidente de teste', $this->value("SELECT presidente FROM evento WHERE evento_id = '96FO'"));
        $this->assertSame('0', (string) $this->value("SELECT ativo + em_andamento FROM evento WHERE evento_id = '96FO'"));
    }

    /**
     * SITUATION: the event being cloned has a link on its page, its regulation.
     * EXPECTED: the clone has it too, marked with the event it came from, so
     * the public does not see it before somebody checks it.
     */
    public function testAClonesLinksWaitToBeChecked(): void
    {
        $this->formulaEvent('95FO', 2098);
        LinkStore::import('95FO', [new Link(Section::Regulation, 'Regulamento', 'https://example.org/2095')], 'teste');

        $this->submitAs('admin', '96BR', 'clonar_evento.php', [], ['ref_evento_id' => '95FO', 'novo_evento_id' => '96FO']);

        $links = LinkStore::read('96FO');
        $this->assertSame(['95FO', 'Regulamento'], [$links->copiedFrom, $links->links[0]->name]);
        $this->assertSame([], $links->publicly());
        $this->assertCount(1, LinkStore::read('95FO')->publicly(), 'the event it came from keeps its own');
    }

    /** SITUATION: the same, with a wrong code. EXPECTED: refused, saying why, and nothing created. */
    public function testACloneNeedsAnEventCode(): void
    {
        $this->formulaEvent('95FO', 2098);

        $answer = $this->submitAs('admin', '96BR', 'clonar_evento.php', [], ['ref_evento_id' => '95FO', 'novo_evento_id' => '96fo']);

        $this->assertStringContainsString('Falha ao clonar evento: O novo ID de evento precisa ter os dois dígitos do ano', $answer['body']);
        $this->assertNull($this->programOf('96FO'));
    }

    /**
     * SITUATION: a platform admin deletes 96SE, a test event (the only ones
     * deleted here, BAJAAPP-160), where Joana is a judge.
     * EXPECTED: the event is gone, Joana's grant is revoked (it would
     * otherwise come back if 96SE were created again), and the audit trail
     * has the revoke and the evento.delete.
     */
    public function testDeletingAnEventRevokesItsGrantsAndIsAudited(): void
    {
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96SE', 'ZZA'));

        $this->con->exec("UPDATE evento SET teste = 1 WHERE evento_id = '96SE'");
        $deleted = $this->submitAs('admin', '96SE', 'evento.php', ['id' => '96SE'], ['act' => 'Deletar Evento']);

        $this->assertSame(302, $deleted['status']);
        $this->assertNull($this->programOf('96SE'), 'the event is gone');
        $this->assertNotNull($this->grantRows('joana')[0]['revoked_at'], "Joana's grant is revoked");
        $this->assertEquals([['evento.delete', ['revoked_grants' => 1]]], $this->auditOf('evento', '96SE'));
        $this->assertEquals([['revoke', ['role' => 'judge', 'reason' => 'evento.delete']]], $this->auditOf('prova', '96SE/ZZA'));
    }
}
