<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Endpoints;
use Baja\Api\App\Hr\RegistrationEndpoints;
use Baja\Rbac\Permission\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who may call each of HR's endpoints. This is what keeps the personal data
 * of the volunteers away from everybody else.
 *
 * The first test goes through EVERY endpoint there is, by itself: a new one
 * is tested the day it is written, or the test says that its request is
 * missing.
 */
#[Group('voluntarios')]
final class WhoMayTest extends HrApiTestCase
{
    /** A complete request for each endpoint, so that nothing but the permission can refuse it. @return array<string, array<string, mixed>|null> */
    private function requests(int $id): array
    {
        $seen = ['state' => 'em_analise', 'sent_at' => '2099-01-10T10:00:00-03:00'];
        return [
            '/registrations' => ['filters' => new \stdClass(), 'page' => 1],
            '/registrations/approve' => ['items' => [['id' => $id, 'sent_at' => $seen['sent_at']]]],
            '/registration' => null,
            '/registration/ask' => ['id' => $id, 'seen' => $seen, 'message' => 'Texto'],
            '/registration/approve' => ['id' => $id, 'seen' => $seen, 'rank_id' => $this->rank('assessor'), 'without_cpf' => false],
            '/registration/refuse' => ['id' => $id, 'seen' => $seen, 'message' => 'Texto', 'note' => 'Texto'],
            '/registration/reopen' => ['id' => $id, 'seen' => $seen, 'note' => 'Texto'],
            '/registration/read-cpf' => ['id' => $id, 'purpose' => 'Texto'],
            '/registration/read-answers' => ['id' => $id, 'signup' => 1, 'purpose' => 'Texto'],
            '/registration/read-standing-reason' => ['id' => $id, 'purpose' => 'Texto'],
            '/registration/check-identity' => ['id' => $id, 'means' => 'gov.br', 'cpf' => self::cpf('123123123')],
            '/registration/find-account' => ['id' => $id, 'username' => 'ana'],
            '/registration/connect-account' => ['id' => $id, 'username' => 'ana', 'reason' => 'Texto'],
            '/registration/disconnect-account' => ['id' => $id, 'reason' => 'Texto'],
        ];
    }

    /**
     * Ana registered in the program ZZEXEMPLO. Nobody reaches her:
     *
     *   - a visitor (401), and a volunteer with an account and no role (403)
     *   - somebody with every volunteer role, but in AERO, who names AERO in
     *     the address: she has nothing to do with AERO
     *   - the same person naming her program: they have no role there
     *
     * And the last two hear exactly what they would hear about a
     * registration that does not exist.
     */
    public function testNobodyReachesAPersonOfAnotherProgram(): void
    {
        $ana = $this->waiting('Ana Teste');
        $volunteer = $this->account('curiosa');
        $elsewhere = $this->with('volunteer_hr', 'AERO', 'fora');
        foreach (['volunteer_cpf_reader', 'volunteer_sensitive_reader'] as $role) {
            $this->with($role, 'AERO', 'fora');
        }
        [$requests, $noOne] = [$this->requests($ana), $this->requests(999999999)];
        $checked = 0;
        foreach (Endpoints::all() as $endpoint) {
            $path = substr($endpoint->path, strlen(RegistrationEndpoints::PATH));
            if (!str_starts_with($endpoint->path, RegistrationEndpoints::PATH . '/') || $path === '/programs') {
                continue;
            }
            $this->assertArrayHasKey($path, $requests, "$path is new: add a request for it above");
            $call = fn(?\Baja\Api\App\Caller $who, string $program, int $id, ?array $body) => $this->ask($endpoint->method, $who, "manage/volunteers$path?prog=$program" . ($body === null ? "&id=$id" : ''), $body);

            $this->assertRefused(401, 'not_logged_in', $call(null, self::PROGRAM, $ana, $requests[$path]));
            $this->assertRefused(403, 'forbidden', $call($volunteer, self::PROGRAM, $ana, $requests[$path]));
            $this->assertRefused(403, 'forbidden', $call($elsewhere, self::PROGRAM, $ana, $requests[$path]));
            if ($path === '/registrations') {
                $this->assertSame([], $call($elsewhere, 'AERO', $ana, $requests[$path])->body['items'], 'the list of AERO does not have her');
            } else {
                $hers = $call($elsewhere, 'AERO', $ana, $requests[$path]);
                $this->assertRefused(403, 'forbidden', $hers);
                $this->assertSame($call($elsewhere, 'AERO', 999999999, $noOne[$path])->body, $hers->body, $path);
            }
            $checked++;
        }
        $this->assertSame(count($requests), $checked);
        $this->assertSame('em_analise', $this->state($ana));
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito'), 'nothing was read');
    }

    /** Somebody with the role in both programs still cannot open Ana as if she were AERO's: her address would say something false. */
    public function testTheAddressMustNameTheRightProgram(): void
    {
        $ana = $this->waiting('Ana Teste');
        $this->with('volunteer_hr', 'AERO', 'rh');
        $both = $this->hr();
        $this->assertSame(200, $this->record($both, $ana)->status);
        $this->assertRefused(403, 'forbidden', $this->record($both, $ana, 'AERO'));
    }

    /**
     * The manager prepares, and only HR decides. The manager opens Ana's
     * record and may ask nothing of her, approve nothing, refuse nothing.
     */
    public function testAManagerSeesButDoesNotDecide(): void
    {
        $ana = $this->waiting('Ana Teste');
        $manager = $this->with('volunteer_manager');
        $this->assertSame(['Ana Teste'], array_column($this->listed($manager), 'name'));
        $this->assertSame(200, $this->record($manager, $ana)->status);
        foreach (['/registration/ask', '/registration/approve', '/registration/refuse', '/registration/reopen', '/registrations/approve'] as $path) {
            $this->assertRefused(403, 'forbidden', $this->manage($manager, ltrim($path, '/'), $this->requests($ana)[$path]));
        }
        // Reading a CPF and reading a sensitive text are roles of their own.
        foreach (['read-cpf', 'read-answers', 'read-standing-reason'] as $path) {
            $this->assertRefused(403, 'forbidden', $this->manage($this->hr(), "registration/$path", $this->requests($ana)["/registration/$path"]));
        }
        $this->assertSame('em_analise', $this->state($ana));
    }

    /** A registration still being filled in is not HR's to see: it answers like one that does not exist. */
    public function testADraftIsNobodysBusiness(): void
    {
        $ana = $this->newcomer('Ana Teste');
        $this->saveDraft($ana, 'registration', ['nome' => 'Ana Teste']);
        $this->assertRefused(403, 'forbidden', $this->record($this->hr(), $this->registrationOf($ana)));
        $this->assertSame([], $this->listed($this->hr()));
    }

    /** The page's buttons follow these. Somebody with no role gets an empty list, and it is not an error. */
    public function testWhichProgramsAndWhatInEach(): void
    {
        $this->assertSame([], $this->get($this->account('curiosa'), 'manage/volunteers/programs')->body['programs']);
        $this->assertSame([], $this->get($this->with('head_judge', name: 'juiza'), 'manage/volunteers/programs')->body['programs']);
        [$program] = $this->get($this->with('volunteer_manager'), 'manage/volunteers/programs')->body['programs'];
        $this->assertSame([self::PROGRAM, false, false, false], [$program['id'], $program['may_approve'], $program['may_read_cpf'], $program['may_read_sensitive']]);
        $this->assertSame(['comissario', 'assessor', 'juiz'], array_column($program['ranks'], 'code'));
        $this->with('volunteer_cpf_reader', name: 'rh');
        [$program] = $this->get($this->hr(), 'manage/volunteers/programs')->body['programs'];
        $this->assertSame([true, true, false], [$program['may_approve'], $program['may_read_cpf'], $program['may_read_sensitive']]);
    }

    /** voluntario.manage exists on events too, but registrations are of a program: each endpoint must ask there. */
    public function testEveryEndpointAsksForAVolunteerPermission(): void
    {
        $permissions = array_map(static fn(Permission $p): string => "permission:{$p->value}", [Permission::VOLUNTARIO_MANAGE, Permission::VOLUNTARIO_APPROVE, Permission::VOLUNTARIO_READ_CPF, Permission::VOLUNTARIO_READ_SENSITIVE]);
        foreach (Endpoints::all() as $endpoint) {
            if (str_starts_with($endpoint->path, RegistrationEndpoints::PATH) && $endpoint->path !== RegistrationEndpoints::PATH . '/programs') {
                $this->assertContains($endpoint->access->name, $permissions, $endpoint->path);
                $this->assertArrayHasKey('prog', $endpoint->parameters(), $endpoint->path);
            }
        }
    }
}
