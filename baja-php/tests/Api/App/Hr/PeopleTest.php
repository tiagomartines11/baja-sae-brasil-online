<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who works in an activity, for who leads it.
 *
 * The rule about the telephone is in Candidatos::daAtividade(), and tested in
 * ResultadoTest. Here: that the page gets exactly that, and who gets nothing.
 */
#[Group('voluntarios')]
final class PeopleTest extends HrApiTestCase
{
    private const DAY = '2099-03-20';

    private function activity(string $code): int
    {
        return (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, $code]);
    }

    private function leader(string $code): Caller
    {
        $user = $this->usuarioCom("lidera-$code", 'activity_leader', ScopeNode::atividade($this->activity($code)));
        return new Caller(800000 + (int) $user->getUserId(), (string) $user->getUsername(), $user);
    }

    private function people(Caller $caller, string $code, string $program = self::PROGRAM): Answer
    {
        return $this->post($caller, "manage/volunteers/activity/people?prog=$program&activity=" . $this->activity($code), ['filters' => (object) [], 'page' => 1]);
    }

    /** Somebody HR approved, who signed up for the round. @return int their candidacy */
    private function approved(string $name): int
    {
        $caller = $this->signedUp($name);
        $registration = $this->registrationOf($caller);
        $this->clearRelation($registration);
        $this->s->analiseCadastros->aprovar($registration, $this->rank('assessor'), $this->hr()->user, semCpf: true);
        return $this->candidatura($this->personOf($registration));
    }

    /**
     * Ana and Bia both got a place in Projeto. Before the result is published,
     * Leo, who leads Projeto, sees nobody. After it he sees both, and Ana's
     * telephone once she confirmed. HR sees both telephones.
     *
     * Who leads Final sees none of it, and neither does HR of another program.
     */
    public function testWhoWorksThereAndTheTelephoneOfWhoConfirmed(): void
    {
        $hr = $this->hr();
        [$ana, $bia] = [$this->approved('Ana Teste'), $this->approved('Bia Teste')];
        $this->s->ajustes->mudarHoras($this->rodada, '14:00', '17:00', $hr->user);
        $this->s->ajustes->mudarLimite($this->rodada, 10, $hr->user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, [], $hr->user), $hr->user);
        $line = $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$this->activity('projeto')], 'dia' => self::DAY, 'quantidade' => 2], $hr->user);
        $selection = $this->s->selecoes->rodar($this->rodada, $hr->user);
        $this->s->selecoes->aprovar($selection, $hr->user, $this->s->selecoes->ler($selection, $hr->user)['impressao']);
        $leo = $this->leader('projeto');
        $this->assertSame([[], 0], [$this->people($leo, 'projeto')->body['items'], $this->people($hr, 'projeto')->body['total']], 'not even HR reads it here before the result is out');
        $this->assertFalse($this->get($leo, 'manage/volunteers/demand/mine')->body['rounds'][0]['is_published']);

        $this->s->publicacao->publicar($this->rodada, $hr->user);
        $this->s->candidatos->decidir($ana, EstadoCandidatura::CONFIRMADO, 'Confirmou por telefone', $hr->user);
        $this->assertTrue($this->get($leo, 'manage/volunteers/demand/mine')->body['rounds'][0]['is_published']);
        $seen = $this->people($leo, 'projeto');
        $this->assertSame(200, $seen->status, (string) json_encode($seen->body));
        $this->assertSame([[$ana, 'Ana Teste', 'confirmado'], [$bia, 'Bia Teste', 'selecionado']], array_map(static fn(array $p): array => [$p['id'], $p['name'], $p['state']], $seen->body['items']));
        [$phone, $none] = array_column($seen->body['items'], 'phone');
        $this->assertMatchesRegularExpression('/^\(\d\d\) 9\d{4}-\d{4}$/', $phone);
        $this->assertNull($none);
        $this->assertSame([['line' => $line, 'day' => self::DAY, 'from' => '14:00', 'to' => '17:00', 'activities' => ['Projeto']]], $seen->body['items'][0]['places']);
        $this->assertNotContains(null, array_column($this->people($hr, 'projeto')->body['items'], 'phone'));

        $this->assertRefused(403, 'forbidden', $this->people($this->leader('final'), 'projeto'));
        $this->assertRefused(403, 'forbidden', $this->people($leo, 'final'));
        $elsewhere = $this->with('volunteer_hr', 'AERO', 'fora');
        foreach (['AERO', self::PROGRAM] as $program) {
            $this->assertRefused(403, 'forbidden', $this->people($elsewhere, 'projeto', $program));
        }
        $this->assertRefused(403, 'forbidden', $this->people($hr, 'projeto', 'AERO'));
        // Without the activity there is nothing to answer about, also for HR.
        $this->assertRefused(403, 'forbidden', $this->manage($hr, 'activity/people', ['filters' => (object) [], 'page' => 1]));
    }
}
