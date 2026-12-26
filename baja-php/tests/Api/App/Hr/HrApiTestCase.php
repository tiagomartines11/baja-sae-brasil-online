<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Api\App\Volunteer\VolunteerApiTestCase;

/**
 * Base of the tests of HR's endpoints (BAJAAPP-120).
 *
 * The volunteers are the made-up ones of VolunteerApiTestCase, who register
 * through the volunteer's own endpoints. HR here is a made-up user with a
 * role on the tests' program, ZZEXEMPLO. AERO is another program.
 *
 * The ranks are the example's: Comissário is the first one of a student,
 * Assessor Técnico of a graduate, and Juiz comes later.
 */
abstract class HrApiTestCase extends VolunteerApiTestCase
{
    protected const PROGRAM = 'ZZEXEMPLO';

    /** Somebody logged in who holds one role on one program. */
    protected function with(string $role, string $program = self::PROGRAM, string $name = ''): Caller
    {
        $user = $this->usuarioCom($name === '' ? $role : $name, $role, ScopeNode::programa($program));
        return new Caller(800000 + (int) $user->getUserId(), (string) $user->getUsername(), $user);
    }

    /** The role that decides. */
    protected function hr(string $name = 'rh'): Caller
    {
        return $this->with('volunteer_hr', name: $name);
    }

    /** @param array<string, mixed> $body */
    protected function manage(Caller $caller, string $path, array $body = [], string $program = self::PROGRAM): Answer
    {
        return $this->post($caller, "manage/volunteers/$path?prog=$program", $body);
    }

    protected function record(Caller $caller, int $id, string $program = self::PROGRAM): Answer
    {
        return $this->get($caller, "manage/volunteers/registration?prog=$program&id=$id");
    }

    /** @param array<string, string> $filters @return list<array<string, mixed>> */
    protected function listed(Caller $caller, array $filters = []): array
    {
        $answer = $this->manage($caller, 'registrations', ['filters' => (object) $filters, 'page' => 1]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body['items'];
    }

    /** Somebody who sent their registration, with a CPF. @param array<string, mixed> $change see askToVolunteer() @return int the registration */
    protected function waiting(string $fullName, string $nineDigits = '123123123', array $change = []): int
    {
        $caller = $this->newcomer($fullName);
        $this->assertSame(200, $this->askToVolunteer($caller, $change + ['cpf' => self::cpf($nineDigits)])->status);
        return $this->registrationOf($caller);
    }

    protected function registrationOf(Caller $volunteer): int
    {
        return (int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE programa_id = ? AND pessoa_id = ?', [self::PROGRAM, $this->s->pessoas->porConta($volunteer->forumUserId)]);
    }

    protected function personOf(int $registration): int
    {
        return (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_cadastro WHERE cadastro_id = ?', [$registration]);
    }

    /** HR read the answer about teams, and it is no impediment. */
    protected function clearRelation(int ...$registrations): void
    {
        $rh = $this->hr('avaliadora')->user;
        $this->s->relacoes->semImpedimento(self::PROGRAM, array_map(fn(int $id): int => $this->s->relacoes->ler($this->personOf($id), self::PROGRAM)['relacao_id'], $registrations), $rh);
    }

    protected function rank(string $code): int
    {
        return $this->s->cadastros->idDoCodigo('cargo', self::PROGRAM, $code);
    }

    /** What the page had on the screen, to send with a decision. @return array{state: string, sent_at: ?string} */
    protected function seen(Caller $caller, int $id): array
    {
        $record = $this->record($caller, $id)->body;
        return ['state' => $record['state'], 'sent_at' => $record['sent_at']];
    }

    protected function state(int $registration): string
    {
        return (string) $this->banco->valor('SELECT estado FROM voluntario_cadastro WHERE cadastro_id = ?', [$registration]);
    }
}
