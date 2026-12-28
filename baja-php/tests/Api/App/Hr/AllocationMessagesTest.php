<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use PHPUnit\Framework\Attributes\Group;

/** HR's page "Avisos": who was told what, and what they answered. */
#[Group('voluntarios')]
final class AllocationMessagesTest extends AllocationApiTestCase
{
    /**
     * The first sending of the whole allocation. Before it, Ana reads nothing,
     * although HR's board already has her on Projeto. Then HR tells her, with a
     * few words that go to everybody it is sent to, and she reads them.
     */
    public function testTheFirstSending(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $messages = $this->messages();
        $this->assertSame(['never_told', true, ['Projeto'], null], [$messages['Ana']['situation'], $messages['Ana']['is_untold'], $messages['Ana']['days'][0]['activities'], $messages['Ana']['told_at']]);
        $this->assertSame(['nothing_to_do', false], [$messages['Bia']['situation'], $messages['Bia']['is_untold']]);
        $this->assertNull($this->theirs('Ana'));
        $this->assertStringNotContainsString('Projeto', $this->toldAnything('Ana'));

        $sent = $this->tell(['Ana'], 'O portão abre às 7h.')->body;
        $this->assertSame([1, 0, 1, 'no_answer'], [$sent['sent'], $sent['untold'], $sent['told'], self::byFirstName($sent['people'])['Ana']['situation']]);
        $this->assertSame([['Projeto'], 'O portão abre às 7h.'], [$this->theirs('Ana')['dias'][0]['atividades'], $this->theirs('Ana')['mensagem']]);
        $this->assertNull($this->theirs('Bia'));
    }

    /** What the person's own page says about their part of the event. Their preferences name activities too, so only the part is looked at. */
    private function toldAnything(string $name): string
    {
        return (string) json_encode($this->get($this->callers[$name], 'signup?event=' . self::EVENT)->body['signup']['parts'] ?? null, JSON_UNESCAPED_UNICODE);
    }

    /** HR has the list open. A colleague moves Ana. Telling her what the list still shows would be wrong, so nobody is told, Bia neither. */
    public function testAnOldList(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $line = $this->line('projeto', self::WED));
        $this->put('Bia', $this->line('final', self::WED));
        $old = $this->messages();
        $this->assertTrue($this->save(['kind' => 'move', 'person' => $this->people['Ana'], 'line' => $line, 'to' => ['kind' => 'line', 'line' => $this->line('final', self::THU)]], [], $this->hr('colega'))->body['saved']);
        $refused = $this->manage($this->rh, 'round/allocation/tell', ['round' => $this->rodada, 'people' => array_map(static fn(array $p): array => ['id' => $p['id'], 'mark' => $p['mark']], array_values($old))]);
        $this->assertRefused(409, 'out_of_date', $refused);
        $this->assertSame([null, null], [$this->theirs('Ana'), $this->theirs('Bia')]);
    }

    /**
     * Ana calls: she cannot on Wednesday. HR writes it down, with what she
     * said. She keeps her place until HR decides. HR's own words about the
     * call are not on her page.
     *
     * On HR's page of what people still have to do, she is not "missing": she
     * did answer. Nobody should call her again to ask.
     */
    public function testAnAnswerByPhone(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $answer = fn(?string $seen, array $body = []) => $this->manage($this->rh, 'round/allocation/answer', $body + ['round' => $this->rodada, 'person' => $this->people['Ana'], 'seen' => $seen, 'answer' => 'cannot', 'days' => [self::WED], 'comment' => 'NOTA-DO-TELEFONEMA']);
        $this->assertRefused(409, 'out_of_date', $answer('2099-01-10T10:00:00-03:00'));
        $this->tell(['Ana']);
        $told = $this->messages()['Ana']['told_at'];
        $this->assertSame(422, $answer($told, ['comment' => ''])->status, 'who said it to whom has to be written');

        $ana = self::byFirstName($answer($told)->body['people'])['Ana'];
        $this->assertSame(['cannot', 'cannot', [self::WED], 'NOTA-DO-TELEFONEMA'], [$ana['situation'], $ana['answer']['answer'], $ana['answer']['days'], $ana['answer']['comment']]);
        $this->assertNotNull($ana['answer']['written_by'], 'not her own press');
        $this->assertSame([self::WED . ' Projeto' => ['Ana']], $this->whoIsWhere());
        $this->assertStringNotContainsString('NOTA-DO-TELEFONEMA', $this->everythingTheyRead('Ana'));

        $items = $this->get($this->rh, "manage/volunteers/round/items/person?prog=ZZEXEMPLO&round={$this->rodada}&person={$this->people['Ana']}")->body['items'];
        $item = array_column($items, null, 'kind')['alocacao'];
        $this->assertSame([true, false, false], [$item['cannot'], $item['is_done'], $item['is_late']]);
    }

    /** The manager reads the list, and tells nobody. */
    public function testTheManager(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $manager = $this->with('volunteer_manager');
        $this->assertSame('never_told', $this->messages($manager)['Ana']['situation']);
        $this->assertRefused(403, 'forbidden', $this->tell(['Ana'], who: $manager));
        $this->assertNull($this->theirs('Ana'));
    }
}
