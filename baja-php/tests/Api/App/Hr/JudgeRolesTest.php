<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Acesso à área dos juízes": giving and taking away the roles that come with an
 * activity.
 *
 * Which role goes where, and until when, is tested in PapeisAlocacaoTest. Here:
 * NOTHING HAPPENS UNLESS SOMEBODY PRESSES, and who may press.
 *
 *     Suspensão is judged in the prova "SUS", and needs "Juiz" there
 *     Ana works in Suspensão, and Bia in Final, which needs no role
 *     $rh        HR: says what an activity needs. May not give judges' roles
 *     $manager   manages the event too, so may give them
 */
#[Group('voluntarios')]
final class JudgeRolesTest extends AllocationApiTestCase
{
    private Caller $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->banco->executar("UPDATE evento SET data_fim = '2099-03-21' WHERE evento_id = '96ZX'");
        $this->banco->executar("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96ZX', 'SUS', 'Suspensão e tração', '{}')");
        $this->giveDirectly($this->user('gestor'), 'event_manager', ScopeNode::evento('96ZX'));
        $this->manager = $this->with('volunteer_manager', name: 'gestor');
        $this->banco->executar("UPDATE voluntario_atividade SET prova_id = 'SUS' WHERE atividade_id = ?", [$this->activity('projeto-suspensao')]);
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        // Both have a login of the judge area already, with a name that the tests clean up.
        foreach (['Ana', 'Bia'] as $name) {
            $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE forum_user_id = ?', [$this->user(strtolower($name)), $this->callers[$name]->forumUserId]);
        }
        $this->put('Ana', $this->line('projeto-suspensao', self::WED));
        $this->put('Bia', $this->line('final', self::WED));
    }

    private function roles(Caller $who): array
    {
        $answer = $this->get($who, "manage/volunteers/round/roles?prog=ZZEXEMPLO&round={$this->rodada}");
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    private function choose(Caller $who, ?string $seen, ?string $role): Answer
    {
        return $this->manage($who, 'round/roles/choose', ['round' => $this->rodada, 'activity' => $this->activity('projeto-suspensao'), 'seen' => $seen, 'role' => $role]);
    }

    /** @param string[] $names */
    private function give(Caller $who, array $names): Answer
    {
        $people = array_map(fn(string $n): array => ['person' => $this->people[$n], 'activity' => $this->activity('projeto-suspensao')], $names);
        return $this->manage($who, 'round/roles/give', ['round' => $this->rodada, 'people' => $people]);
    }

    private function given(): int
    {
        return (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_papel_dado x JOIN user_role g USING (grant_id) WHERE g.revoked_at IS NULL');
    }

    // ---- Tests -------------------------------------------------------------

    /** HR says that Suspensão needs "Juiz". That puts Ana on the list, and gives her nothing. Whoever manages the event gives it. */
    public function testFromTheActivityToTheRole(): void
    {
        $this->assertSame([[], []], [$this->roles($this->rh)['give'], $this->roles($this->rh)['take']]);
        $chosen = $this->choose($this->rh, null, 'judge');
        $this->assertSame(200, $chosen->status, (string) json_encode($chosen->body));
        $this->assertSame(['judge', 'Suspensão e tração'], [...array_values(array_intersect_key(array_column($chosen->body['activities'], null, 'id')[$this->activity('projeto-suspensao')], ['role' => 1, 'place' => 1]))]);
        $this->assertSame(0, $this->given(), 'nobody got anything');

        [$line] = $this->roles($this->manager)['give'];
        $this->assertSame(['Ana Teste', 'Juiz', 'Suspensão e tração', false, null], [$line['name'], $line['role'], $line['place'], $line['is_confirmed'], $line['cannot']]);
        $this->assertStringStartsWith('2099-03-21T23:59:59', $line['until'], 'it ends with the event');

        // Bia needs no role: she is refused, and Ana gets hers all the same.
        $answer = $this->give($this->manager, ['Bia', 'Ana']);
        $this->assertSame([200, 1, [0]], [$answer->status, $answer->body['done'], array_column($answer->body['refused'], 'index')], (string) json_encode($answer->body));
        $this->assertSame([[], 1], [$answer->body['give'], $this->given()]);
    }

    /** HR sees who needs one, and why they cannot give it. Pressing anyway gives nothing. */
    public function testHrSeesTheListAndCannotGive(): void
    {
        $this->choose($this->rh, null, 'judge');
        $page = $this->roles($this->rh);
        $this->assertStringContainsString('Você não pode dar este acesso', $page['give'][0]['cannot']);
        $answer = $this->give($this->rh, ['Ana']);
        $this->assertSame([200, 0, 1], [$answer->status, $answer->body['done'], count($answer->body['refused'])]);
        $this->assertSame(0, $this->given());
        // The manager may give roles, and does not decide what an activity needs.
        $this->assertSame([true, false], [$page['may_choose'], $this->roles($this->manager)['may_choose']]);
        $this->assertRefused(403, 'forbidden', $this->choose($this->manager, 'judge', null));
    }

    /** Ana is moved to Final. She keeps the role until somebody takes it away. */
    public function testTakingAway(): void
    {
        $this->choose($this->rh, null, 'judge');
        $this->give($this->manager, ['Ana']);
        $this->assertSame([], $this->roles($this->manager)['take'], 'she needs it');
        $grant = (int) $this->banco->valor('SELECT grant_id FROM voluntario_papel_dado');
        $take = fn(Caller $who): Answer => $this->manage($who, 'round/roles/take', ['round' => $this->rodada, 'grants' => [$grant]]);
        $this->assertSame([0, 1], [$take($this->manager)->body['done'], $this->given()], 'not on the list, so not by its number either');

        $this->banco->executar('DELETE FROM voluntario_alocacao WHERE candidatura_id = ?', [$this->people['Ana']]);
        $this->assertSame([[$grant, true]], array_map(static fn(array $t): array => [$t['grant'], $t['may_take']], $this->roles($this->manager)['take']));
        $this->assertSame(1, $this->given(), 'nothing is taken away by itself');
        $this->assertSame([0, 1], [$take($this->rh)->body['done'], $this->given()], 'HR may not');
        $done = $take($this->manager)->body;
        $this->assertSame([1, [], [], 0], [$done['done'], $done['refused'], $done['take'], $this->given()]);
    }

    /** A colleague changed it first; a role that does not go there; somebody of another round; nobody chosen; too many at once. */
    public function testWhatIsRefused(): void
    {
        $this->choose($this->rh, null, 'judge');
        $this->assertRefused(409, 'out_of_date', $this->choose($this->rh, null, null));
        $this->assertRefused(422, 'not_possible_now', $this->choose($this->rh, 'judge', 'platform_admin'));
        $send = fn(array $people): Answer => $this->manage($this->manager, 'round/roles/give', ['round' => $this->rodada, 'people' => $people]);
        $ana = ['person' => $this->people['Ana'], 'activity' => $this->activity('projeto-suspensao')];
        $this->assertRefused(403, 'forbidden', $send([$ana, ['person' => 999999999, 'activity' => 1]]));
        $this->assertRefused(422, 'invalid_fields', $send([]));
        $this->assertRefused(422, 'invalid_fields', $send(array_fill(0, 21, $ana)));
        $this->assertSame(0, $this->given(), 'not even to Ana, who came first in one of them');
    }
}
