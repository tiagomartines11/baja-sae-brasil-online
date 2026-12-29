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
    /** These answer with a list, a number or what there is to choose from, in which a person of another program is not. */
    private const LISTS = ['/registrations', '/relations/activities', '/history-options', '/events', '/setup/events', '/duplicates', '/rounds'];

    /**
     * For anybody logged in: the first two are about themselves. The kitchen has
     * permissions of its own, also on one event only, which ?prog= cannot say.
     * KitchenTest goes through who may do what there.
     */
    private const OWN = ['/programs', '/demand/mine', '/kitchen', '/kitchen/list', '/kitchen/people', '/kitchen/name', '/attendance', '/attendance/day', '/attendance/mark'];

    /**
     * A complete request for each endpoint, so that nothing but the permission
     * can refuse it. A text is what a GET has after ?prog=. Where one address
     * both reads and saves, the saving one is "POST /address".
     *
     * @return array<string, array<string, mixed>|string>
     */
    private function requests(int $id, int $event, int $pair, int $round = 0): array
    {
        $seen = ['state' => 'em_analise', 'sent_at' => '2099-01-10T10:00:00-03:00'];
        return [
            '/registrations' => ['filters' => new \stdClass(), 'page' => 1],
            '/registrations/approve' => ['items' => [['id' => $id, 'sent_at' => $seen['sent_at']]]],
            '/registration' => "&id=$id",
            '/relations/activities' => '',
            '/relations/clear' => ['items' => [['id' => $id, 'relation' => 1]]],
            '/registration/evaluate-relation' => ['id' => $id, 'relation' => 1, 'seen' => null, 'result' => 'nao_elegivel', 'reason' => 'Texto'],
            '/registration/ask' => ['id' => $id, 'seen' => $seen, 'message' => 'Texto'],
            '/registration/approve' => ['id' => $id, 'seen' => $seen, 'rank_id' => $this->rank('assessor'), 'without_cpf' => false],
            '/registration/refuse' => ['id' => $id, 'seen' => $seen, 'message' => 'Texto', 'note' => 'Texto'],
            '/registration/reopen' => ['id' => $id, 'seen' => $seen, 'note' => 'Texto'],
            '/registration/read-cpf' => ['id' => $id, 'purpose' => 'Texto'],
            '/registration/read-answers' => ['id' => $id, 'signup' => 1, 'purpose' => 'Texto'],
            '/registration/read-standing-reason' => ['id' => $id, 'purpose' => 'Texto'],
            '/registration/check-identity' => ['id' => $id, 'means' => 'gov.br', 'cpf' => self::cpf('123123123')],
            '/registration/check-name' => ['id' => $id, 'name' => 'Ana Teste', 'keeps_check' => false],
            '/registration/mistake-is-right' => ['id' => $id, 'mistake' => 1],
            '/registration/correct-history' => ['id' => $id, 'fact' => 1, 'change' => ['day' => null], 'reason' => 'x'],
            '/registration/annul-history' => ['id' => $id, 'fact' => 1, 'reason' => 'x'],
            '/registration/find-account' => ['id' => $id, 'username' => 'ana'],
            '/registration/connect-account' => ['id' => $id, 'username' => 'ana', 'reason' => 'Texto'],
            '/registration/disconnect-account' => ['id' => $id, 'reason' => 'Texto'],
            '/registration/remove-photo' => ['id' => $id, 'photo' => str_repeat('a', 32), 'reason' => 'Texto'],
            '/history-options' => '',
            '/events' => '',
            '/event' => "&event=$event",
            '/event/audience' => ['event' => $event, 'audience' => 'todos'],
            '/event/exceptions' => "&event=$event",
            '/event/exceptions/add' => ['event' => $event, 'id' => $id, 'reason' => 'Texto'],
            '/event/exceptions/remove' => ['event' => $event, 'id' => $id],
            '/event/totals' => "&event=$event",
            '/event/signups' => ['event' => $event, 'filters' => new \stdClass(), 'page' => 1],
            '/event/signups/export' => ['event' => $event, 'filters' => new \stdClass()],
            // Setting up an event (BAJAAPP-134)
            '/setup/events' => '',
            '/setup/copy' => "&event=$event",
            'POST /setup/copy' => ['event' => $event, 'name' => 'Outro', 'with_demand' => false, 'campaigns' => [['id' => $event, 'name' => 'Outro', 'opens_at' => null, 'closes_at' => null, 'rounds' => [['id' => $round, 'from' => '2100-03-17', 'to' => '2100-03-20']], 'items' => []]]],
            '/setup/event' => "&event=$event",
            '/setup/open' => ['event' => $event],
            '/setup/close' => ['event' => $event],
            '/setup/link' => ['event' => $event, 'linked_event' => '96ZX'],
            '/setup/dates' => "&event=$event",
            'POST /setup/dates' => ['event' => $event, 'change' => ['name' => 'Outro'], 'seen' => 'x'],
            '/setup/dates/review' => ['event' => $event, 'change' => ['name' => 'Outro']],
            '/setup/round' => "&round=$round",
            '/setup/activities' => ['round' => $round, 'seen' => 'x', 'activities' => []],
            '/setup/items' => ['round' => $round, 'name' => 'Hotel', 'help' => null, 'kind' => 'equipe', 'deadline' => null, 'reminders' => null, 'days_for_called' => null, 'form' => null, 'text' => null],
            '/setup/item' => ['round' => $round, 'item' => 1, 'seen' => 'x', 'name' => 'Hotel', 'help' => null, 'deadline' => null, 'reminders' => null, 'days_for_called' => null, 'is_active' => false],
            '/setup/item/review' => ['round' => $round, 'item' => 1, 'name' => 'Hotel', 'help' => null, 'deadline' => null, 'reminders' => null, 'days_for_called' => null, 'is_active' => false],
            '/setup/texts' => "&event=$event",
            '/setup/email/preview' => ['event' => $event, 'email' => 'convite', 'subject' => 'Oi', 'body' => 'Texto'],
            '/setup/email' => ['event' => $event, 'email' => 'convite', 'subject' => 'Oi', 'body' => 'Texto', 'campaigns' => [], 'seen' => 'x'],
            '/setup/text' => ['event' => $event, 'text' => 1, 'version' => '9', 'title' => 'Texto', 'body' => 'Texto', 'url' => null, 'places' => ['programa:regras']],
            '/duplicates' => '',
            '/duplicate' => "&pair=$pair",
            '/duplicate/decide' => ['pair' => $pair, 'decision' => 'different', 'stays' => null],
            '/rounds' => '',
            '/round' => "&round=$round",
            '/round/settings' => "&round=$round",
            '/round/event' => "&round=$round",
            'POST /round/event' => ['round' => $round, 'seen' => null, 'event' => '96ZX'],
            '/round/hours' => ['round' => $round, 'seen' => null, 'hours' => ['from' => '08:00', 'to' => '18:00']],
            '/round/limit' => ['round' => $round, 'seen' => null, 'limit' => 10],
            '/round/approvals' => ['round' => $round, 'seen' => 1, 'approvals' => 2],
            '/round/requests' => "&round=$round",
            '/round/requests/find' => ['round' => $round, 'text' => 'Ana'],
            '/round/requests/add' => ['round' => $round, 'signup' => 1, 'asked_by' => 'Texto', 'reason' => 'Texto'],
            '/round/requests/withdraw' => ['round' => $round, 'request' => 1],
            '/round/rules' => "&round=$round",
            'POST /round/rules' => ['round' => $round, 'seen' => null, 'rules' => ['newcomers_percent' => 10]],
            '/round/rules/publish' => ['round' => $round, 'seen' => null],
            '/round/demand' => "&round=$round",
            '/round/demand/event' => "&round=$round",
            '/round/demand/changes' => "&round=$round&line=1",
            '/round/demand/save' => ['round' => $round, 'line' => null, 'data' => ['activities' => [1], 'people' => 1, 'day' => '2099-03-20']],
            '/round/demand/close' => ['round' => $round, 'line' => 1, 'seen' => 'x'],
            '/round/demand/reopen' => ['round' => $round, 'line' => 1, 'seen' => 'x'],
            '/round/demand/copy' => ['round' => $round, 'lines' => [1], 'days' => ['2099-03-20']],
            '/round/default-activity' => ['round' => $round, 'day' => '2099-03-20', 'seen' => null, 'activity' => null, 'limit' => null],
            '/round/selection' => "&round=$round",
            '/round/selection/run' => ['round' => $round, 'seen' => null],
            '/round/selection/people' => ['round' => $round, 'selection' => 1, 'filters' => (object) [], 'page' => 1],
            '/round/selection/decide' => ['round' => $round, 'selection' => 1, 'people' => [['id' => 1, 'mark' => 'x']], 'decision' => 'espera', 'reason' => 'Texto'],
            '/round/selection/undo' => ['round' => $round, 'selection' => 1, 'people' => [['id' => 1, 'mark' => 'x']]],
            '/round/selection/approve' => ['round' => $round, 'selection' => 1, 'mark' => 'x'],
            '/round/publication' => "&round=$round",
            '/round/publish' => ['round' => $round, 'name' => 'Texto', 'seen' => ['selected' => 0]],
            '/round/waitlist' => "&round=$round",
            '/round/waitlist/people' => ['round' => $round, 'line' => 1, 'filters' => (object) [], 'page' => 1],
            '/round/waitlist/call' => ['round' => $round, 'person' => 1, 'lines' => [1], 'reason' => 'Texto', 'warnings' => null],
            // The allocation (part 5)
            '/round/allocation' => "&round=$round",
            '/round/allocation/person' => "&round=$round&person=1",
            '/round/allocation/who' => ['round' => $round, 'line' => 1],
            '/round/allocation/change' => ['round' => $round, 'change' => ['kind' => 'place', 'person' => 1, 'to' => ['kind' => 'line', 'line' => 1]], 'rehearsal' => true],
            '/round/allocation/was-saved' => ['round' => $round, 'since' => '2099-01-10T10:00:00-03:00', 'people' => [1]],
            '/round/allocation/left' => "&round=$round&day=2099-03-20",
            '/round/allocation/suggestions' => "&round=$round",
            '/round/allocation/accept' => ['round' => $round, 'chosen' => [['person' => 1, 'line' => 1]]],
            '/round/allocation/messages' => "&round=$round",
            '/round/allocation/tell' => ['round' => $round, 'people' => [['id' => 1, 'mark' => 'x']]],
            '/round/allocation/answer' => ['round' => $round, 'person' => 1, 'seen' => null, 'answer' => 'confirmed', 'comment' => 'Texto'],
            // Somebody who never signed up
            '/round/allocation/include/find' => ['round' => $round, 'by' => 'email', 'typed' => 'ana@exemplo.invalid'],
            '/round/allocation/include' => ['round' => $round, 'who' => ['record' => 1], 'to' => ['kind' => 'default', 'day' => '2099-03-20'], 'rehearsal' => true],
            '/round/allocation/include/link' => ['round' => $round, 'person' => 1],
            '/round/guidance' => "&round=$round",
            '/round/guidance/save' => ['round' => $round, 'activity' => 1, 'seen' => ['whatsapp' => null, 'note' => null], 'whatsapp' => '', 'note' => ''],
            // The judge area's roles, and the history (BAJAAPP-152)
            '/round/roles' => "&round=$round",
            '/round/roles/choose' => ['round' => $round, 'activity' => 1, 'seen' => null, 'role' => null],
            '/round/roles/give' => ['round' => $round, 'people' => [['person' => 1, 'activity' => 1]]],
            '/round/roles/take' => ['round' => $round, 'grants' => [1]],
            '/round/history' => "&round=$round",
            '/round/history/write' => ['round' => $round, 'seen' => ''],
            '/round/people' => ['round' => $round, 'filters' => (object) [], 'page' => 1],
            '/round/people/decide' => ['round' => $round, 'person' => 1, 'seen' => 'inscrito', 'to' => 'recusado', 'reason' => 'Texto'],
            '/round/people/changes' => "&round=$round&person=1",
            '/round/items' => "&round=$round",
            '/round/items/totals' => "&round=$round&item=1",
            '/round/items/people' => ['round' => $round, 'filters' => (object) [], 'page' => 1],
            '/round/items/person' => "&round=$round&person=1",
            '/round/items/mark' => ['round' => $round, 'person' => 1, 'item' => 1, 'seen' => 'x', 'done' => true],
            '/round/items/document' => ['round' => $round, 'person' => 1, 'item' => 1, 'seen' => 'x', 'state' => 'enviado', 'received_on' => null, 'address' => null],
            '/round/items/deadline' => ['round' => $round, 'person' => 1, 'item' => 1, 'seen' => 'x', 'deadline' => null],
            '/activity/people' => ['filters' => (object) [], 'page' => 1],
            '/round/leaders' => "&round=$round",
            '/round/leaders/find' => ['round' => $round, 'text' => 'Ana'],
            '/round/leaders/appoint' => ['round' => $round, 'activity' => 1, 'person' => 1],
            '/round/leaders/remove' => ['round' => $round, 'activity' => 1, 'person' => 1],
        ];
    }

    /**
     * Ana registered in the program ZZEXEMPLO and signed up for its event.
     * Another Ana did too, so the two are a pair to look at. Nobody reaches them:
     *
     *   - a visitor (401), and a volunteer with an account and no role (403)
     *   - somebody with every volunteer role, but in AERO, who names AERO in
     *     the address: she has nothing to do with AERO
     *   - the same person naming her program: they have no role there
     *
     * And the last two hear exactly what they would hear about a
     * registration, an event or a pair that does not exist.
     */
    public function testNobodyReachesAPersonOfAnotherProgram(): void
    {
        $ana = $this->waiting('Ana Teste');
        $this->signedUp('Ana Teste');
        $pair = (int) $this->banco->valor('SELECT duplicata_id FROM pessoa_duplicata');
        $volunteer = $this->account('curiosa');
        $elsewhere = $this->with('volunteer_hr', 'AERO', 'fora');
        foreach (['volunteer_cpf_reader', 'volunteer_sensitive_reader', 'volunteer_late_includer'] as $role) {
            $this->with($role, 'AERO', 'fora');
        }
        [$requests, $noOne] = [$this->requests($ana, $this->campanha, $pair, $this->rodada), $this->requests(999999999, 999999999, 999999999, 999999999)];
        $checked = 0;
        foreach (Endpoints::all() as $endpoint) {
            $path = substr($endpoint->path, strlen(RegistrationEndpoints::PATH));
            if (!str_starts_with($endpoint->path, RegistrationEndpoints::PATH . '/') || in_array($path, self::OWN, true)) {
                continue;
            }
            $key = isset($requests["$endpoint->method $path"]) ? "$endpoint->method $path" : $path;
            $this->assertArrayHasKey($key, $requests, "$path is new: add a request for it above");
            $call = fn(?\Baja\Api\App\Caller $who, string $program, array|string $request) => $this->ask($endpoint->method, $who, "manage/volunteers$path?prog=$program" . (is_string($request) ? $request : ''), is_string($request) ? null : $request);

            $this->assertRefused(401, 'not_logged_in', $call(null, self::PROGRAM, $requests[$key]));
            $this->assertRefused(403, 'forbidden', $call($volunteer, self::PROGRAM, $requests[$key]));
            $this->assertRefused(403, 'forbidden', $call($elsewhere, self::PROGRAM, $requests[$key]));
            $theirs = $call($elsewhere, 'AERO', $requests[$key]);
            if (in_array($path, self::LISTS, true)) {
                $this->assertSame(200, $theirs->status);
                $this->assertStringNotContainsString('Ana', (string) json_encode($theirs->body), "$path of AERO does not have her");
            } else {
                $this->assertRefused(403, 'forbidden', $theirs);
                $this->assertSame($call($elsewhere, 'AERO', $noOne[$key])->body, $theirs->body, $path);
            }
            $checked++;
        }
        $this->assertSame(count($requests), $checked);
        $this->assertSame('em_analise', $this->state($ana));
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito'), 'nothing was read');
        $this->assertNull($this->banco->valor('SELECT decisao FROM pessoa_duplicata'), 'nothing was decided');
        $this->assertSame(0, $this->quantas('pessoa_relacao_avaliacao'));
        $this->assertSame([0, 0, 0], [$this->quantas('voluntario_rodada_mudanca'), $this->quantas('voluntario_pedido_chefe'), $this->quantas('voluntario_regra_versao')], 'nothing about the round changed');
        $this->assertSame([0, 0], [$this->quantas('voluntario_demanda'), $this->quantas('voluntario_atividade_lider')], 'nor its demand');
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
     *
     * Her forum account is HR's too. Whoever is connected to Ana's record
     * reads Ana's "Meu perfil": a manager must not be able to connect an
     * account of their own.
     * Even looking for an account is refused: only connecting needs it.
     */
    public function testAManagerSeesButDoesNotDecide(): void
    {
        $ana = $this->waiting('Ana Teste');
        $manager = $this->with('volunteer_manager');
        $this->assertSame(['Ana Teste'], array_column($this->listed($manager), 'name'));
        $this->assertSame(200, $this->record($manager, $ana)->status);
        foreach (['/registration/ask', '/registration/approve', '/registration/refuse', '/registration/reopen', '/registrations/approve', '/registration/check-name', '/registration/find-account', '/registration/connect-account', '/registration/disconnect-account', '/relations/clear', '/registration/evaluate-relation', '/registration/remove-photo'] as $path) {
            $this->assertRefused(403, 'forbidden', $this->manage($manager, ltrim($path, '/'), $this->requests($ana, 0, 0)[$path]));
        }
        // They prepare the selection. How many must approve it, and publishing its rules, is HR's.
        foreach (['/setup/open', '/setup/close', '/setup/text', '/round/approvals', '/round/rules/publish', '/round/leaders/find', '/round/leaders/appoint', '/round/leaders/remove'] as $path) {
            $this->assertRefused(403, 'forbidden', $this->manage($manager, ltrim($path, '/'), $this->requests($ana, 0, 0, $this->rodada)[$path]));
        }
        $this->assertSame(200, $this->manage($manager, 'round/limit', $this->requests($ana, 0, 0, $this->rodada)['/round/limit'])->status);
        $this->assertSame('ana', $this->record($manager, $ana)->body['account']['username'], 'nothing was disconnected');
        // Checking the identity gives nobody anything, so the manager may. (This CPF is hers.)
        $this->assertSame(200, $this->manage($manager, 'registration/check-identity', $this->requests($ana, 0, 0)['/registration/check-identity'])->status);
        // Reading a CPF and reading a sensitive text are roles of their own.
        foreach (['read-cpf', 'read-answers', 'read-standing-reason'] as $path) {
            $this->assertRefused(403, 'forbidden', $this->manage($this->hr(), "registration/$path", $this->requests($ana, 0, 0)["/registration/$path"]));
        }
        $this->assertSame('em_analise', $this->state($ana));
    }

    /** The old form left some registrations half filled in. They are not HR's to see: they answer like one that does not exist. */
    public function testADraftIsNobodysBusiness(): void
    {
        $ana = $this->newcomer('Ana Teste');
        $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $this->s->pessoas->porConta($ana->forumUserId), 'programa_id' => self::PROGRAM, 'estado' => 'rascunho', 'origem' => 'inscricao', 'criado_em' => self::ABERTA]);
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
        $permissions = array_map(static fn(Permission $p): string => "permission:{$p->value}", [Permission::VOLUNTARIO_MANAGE, Permission::VOLUNTARIO_APPROVE, Permission::VOLUNTARIO_READ_CPF, Permission::VOLUNTARIO_READ_SENSITIVE, Permission::VOLUNTARIO_DEMAND, Permission::VOLUNTARIO_INCLUDE_LATE]);
        foreach (Endpoints::all() as $endpoint) {
            if (str_starts_with($endpoint->path, RegistrationEndpoints::PATH) && !in_array(substr($endpoint->path, strlen(RegistrationEndpoints::PATH)), self::OWN, true)) {
                $this->assertContains($endpoint->access->name, $permissions, $endpoint->path);
                $this->assertArrayHasKey('prog', $endpoint->parameters(), $endpoint->path);
            }
        }
    }
}
