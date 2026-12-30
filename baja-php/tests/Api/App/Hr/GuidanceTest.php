<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The WhatsApp group and the note of each activity.
 *
 * Whoever has the link of a group can enter it and read everybody's phone. So
 * only the people who work there may get it, and only on their own page.
 */
#[Group('voluntarios')]
final class GuidanceTest extends AllocationApiTestCase
{
    private const LINK = 'https://chat.whatsapp.com/GrupoInventado123';

    private function write(string $activity, array $body, ?Caller $who = null, string $more = ''): Answer
    {
        return $this->post($who ?? $this->rh, "manage/volunteers/round/guidance/save?prog=ZZEXEMPLO$more", $body + ['round' => $this->rodada, 'activity' => $this->activity($activity), 'seen' => ['whatsapp' => null, 'note' => null], 'whatsapp' => self::LINK, 'note' => 'Encontro na tenda azul.']);
    }

    /**
     * HR writes the group of Projeto. Ana works there and was told, so she
     * reads it. Bia works on Final, and does not. The link is not in Ana's
     * e-mail: an e-mail is forwarded, and stays in the box for years.
     */
    public function testOnlyWhoWorksThereReadsIt(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->put('Bia', $this->line('final', self::WED));
        $this->assertSame(200, $this->write('projeto', [])->status);
        $this->assertNull($this->theirs('Ana'), 'nothing before she is told');
        $this->tell(['Ana', 'Bia']);
        $this->assertSame([self::LINK, 'Encontro na tenda azul.'], [$this->theirs('Ana')['dias'][0]['orientacoes'][0]['whatsapp'], $this->theirs('Ana')['dias'][0]['orientacoes'][0]['nota']]);
        $this->assertStringNotContainsString('chat.whatsapp', (string) json_encode($this->theirs('Bia'), JSON_UNESCAPED_SLASHES));
        $this->enviarFila();
        $this->assertCount(2, $this->carteiro->enviados);
        $this->assertStringNotContainsString('chat.whatsapp', (string) json_encode($this->carteiro->enviados, JSON_UNESCAPED_SLASHES));
    }

    /** Another address is not a group, and may lead people anywhere. And with two pages open, the second to save does not erase the first. */
    public function testWhatIsRefused(): void
    {
        $refused = $this->write('projeto', ['whatsapp' => 'https://exemplo.invalid/grupo']);
        $this->assertSame(422, $refused->status);
        $this->assertStringNotContainsString('exemplo.invalid', (string) json_encode($refused->body, JSON_UNESCAPED_SLASHES), 'what was typed is not repeated');
        $this->assertSame(200, $this->write('projeto', [])->status);
        $this->assertRefused(409, 'out_of_date', $this->write('projeto', ['note' => 'Outra']));
        $this->assertSame(200, $this->write('projeto', ['seen' => ['whatsapp' => self::LINK, 'note' => 'Encontro na tenda azul.'], 'whatsapp' => '', 'note' => ''])->status, 'and it can be taken away');
    }

    /** Caio leads Projeto. He writes there, not on Final, and the allocation is not his to open. */
    public function testALeader(): void
    {
        $user = $this->usuarioCom('caio', 'activity_leader', ScopeNode::atividade($this->activity('projeto')));
        $caller = new Caller(800000 + (int) $user->getUserId(), 'caio', $user);
        $mine = '&activity=' . $this->activity('projeto');
        $read = $this->get($caller, "manage/volunteers/round/guidance?prog=ZZEXEMPLO&round={$this->rodada}$mine");
        $this->assertSame(200, $read->status, (string) json_encode($read->body));
        $this->assertNotContains('Final', array_column($read->body['activities'], 'name'));
        $this->assertSame(200, $this->write('projeto', [], $caller, $mine)->status);
        $this->assertRefused(403, 'forbidden', $this->write('final', [], $caller, $mine));
        $this->assertRefused(403, 'forbidden', $this->get($caller, "manage/volunteers/round/allocation?prog=ZZEXEMPLO&round={$this->rodada}"));
    }
}
