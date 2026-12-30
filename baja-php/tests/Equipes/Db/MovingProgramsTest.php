<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Equipes\CarLinks;
use Baja\Equipes\TopProgram;
use Baja\Programa\ProgramaAdmin;
use Baja\Programa\ProgramaRecusado;
use Baja\Rbac\Audit\DatabaseAuditLog;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Prova\Db\Support\JuizPages;

/**
 * A team is of a program at the top, and its cars go to events of that branch.
 * Moving an event (juiz/evento.php) or a program (juiz/admin_programas.php)
 * could break that, so such a move is refused until the cars are unlinked.
 */
final class MovingProgramsTest extends EquipesDbTestCase
{
    use JuizPages;

    private function linkCar(string $event): int
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        CarLinks::change('BAJA', $event, 1, null, $team, 'ana');
        return $team;
    }

    /** Within BAJA the event may go to a region and back; to AERO only without linked cars. */
    public function testAnEventWithLinkedCars(): void
    {
        $team = $this->linkCar('96BR');
        $this->assertNull(TopProgram::problemOfMovingEvent('96BR', 'BAJA_SU'));
        $this->assertStringContainsString('1 carro deste evento está ligado', TopProgram::problemOfMovingEvent('96BR', 'AERO_FORUM'));
        CarLinks::change('BAJA', '96BR', 1, $team, null, 'ana');
        $this->assertNull(TopProgram::problemOfMovingEvent('96BR', 'AERO_FORUM'));
    }

    /** The same through the page: the form comes back with the reason, and the event stays where it was. */
    public function testThePageOfTheEventRefusesIt(): void
    {
        $this->linkCar('96BR');
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $answer = $this->submitForm('96BR', 'evento.php', 'zzrbac_admin', ['id' => '96BR'], [
            '_csrf' => hash_hmac('sha256', 'juiz', md5('juiz-page-test-session')),
            'act' => 'Atualizar', 'titulo' => 'Fixture', 'nome' => 'Evento de teste', 'programa' => 'Nacional', 'ano' => '2099', 'carga_horaria' => '10',
            'menu' => '{}', 'programa_id' => 'AERO', 'confirmar_programa' => 'AERO', 'data' => '', 'data_inicio' => '2099-03-10', 'data_fim' => '2099-03-12',
            'local' => '', 'presidente' => '', 'mandato' => '',
        ]);
        $this->assertStringContainsString('id="equipes-ligadas"', $answer['body']);
        $this->assertSame('BAJA', $this->rows("SELECT programa_id FROM evento WHERE evento_id = '96BR'")[0]['programa_id']);
    }

    public function testAProgramWithTeamsOrWithLinkedCars(): void
    {
        $this->linkCar('96SU');
        $admin = new ProgramaAdmin($this->con, new DatabaseAuditLog($this->con), $this->clock);
        $move = function (string $program, ?string $parent) use ($admin): string {
            $now = $admin->find($program);
            try {
                $admin->update($this->user('admin'), $program, $now['nome'], $parent, $now['ordem'], $now['ativo']);
            } catch (ProgramaRecusado $refused) {
                $this->assertSame(ProgramaRecusado::PERMANENT_TEAMS, $refused->reason);
                $this->assertSame($now, $admin->find($program));
                return $refused->getMessage();
            }
            $this->fail("$program was moved.");
        };
        $this->assertStringContainsString('BAJA tem equipes permanentes', $move('BAJA', 'AERO'));
        $this->assertStringContainsString('Há carros em eventos de BAJA_SU', $move('BAJA_SU', 'AERO'));
        $this->assertStringContainsString('Há carros em eventos de BAJA_SU', $move('BAJA_SU', null));
    }
}
