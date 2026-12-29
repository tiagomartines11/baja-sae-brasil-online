<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR prepares an event on the pages under "Preparar" (BAJAAPP-134). What each
 * change does is tested with the services (SituacaoTest, DatasEventoTest,
 * AtividadesRodadaTest, ItensRodadaTest, TextosEventoTest). Here: that what a
 * page reads can be sent back, that two people do not undo each other's work,
 * and who may do what.
 *
 * THE EVENT is "Nacional 2099". Today is 10 January, and its sign-up is open
 * from the 8th to the 20th.
 */
#[Group('voluntarios')]
final class SetupEventTest extends HrApiTestCase
{
    private function read(Caller $who, string $page, ?string $what = null): array
    {
        $answer = $this->get($who, "manage/volunteers/setup/$page?prog=" . self::PROGRAM . '&' . ($what ?? "event=$this->campanha"));
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /** Sends it, and it must work. */
    private function send(Caller $who, string $path, array $body): array
    {
        $answer = $this->manage($who, "setup/$path", $body);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        return $answer->body;
    }

    /** The code and the sentence of a refusal. */
    private static function refusal(object $answer): array
    {
        return [$answer->status, $answer->body['code'] ?? null];
    }

    /** HR closes the sign-up early, and opens it again. The page gets the new state in the same answer. */
    public function testClosingAndOpening(): void
    {
        $hr = $this->hr();
        $page = $this->read($hr, 'event');
        // HR gave the event no name yet, so it has the name of the one it is linked to in the site.
        $this->assertSame(['Teste', true, true, false, []], [$page['event']['name'], $page['may_decide'], $page['status'][0]['may_close'], $page['status'][0]['may_open'], $page['status'][0]['missing']]);
        $page = $this->send($hr, 'close', ['event' => $this->campanha]);
        $this->assertSame(['encerrada', true], [$page['event']['campaigns'][0]['state'], $page['status'][0]['may_open']]);
        $this->clock->moveTo('2099-01-05 10:00:00');
        $page = $this->send($hr, 'open', ['event' => $this->campanha]);
        // Before the 8th: it is open, and waits for its day.
        $this->assertSame(['aberta', true], [$page['event']['campaigns'][0]['state'], $page['status'][0]['is_waiting']]);
    }

    /** Without the item "Confirmar presença" the selection does not run. The page says so, and "about" lets it offer the button that adds one. */
    public function testAddingTheItemThatIsMissing(): void
    {
        $hr = $this->hr();
        $about = fn(): array => array_column($this->read($hr, 'event')['status'][0]['check'], 'round', 'about');
        $this->banco->executar("DELETE FROM voluntario_item WHERE rodada_id = ? AND tipo = 'confirmacao'", [$this->rodada]);
        $this->assertSame($this->rodada, $about()['confirmation'] ?? null);
        $round = $this->send($hr, 'items', ['round' => $this->rodada, 'name' => 'Confirmar presença', 'help' => null, 'kind' => 'confirmacao', 'deadline' => '2099-02-10T23:59', 'reminders' => '7,3,1', 'days_for_called' => 3, 'form' => null, 'text' => null]);
        $item = array_column($round['items'], null, 'kind')['confirmacao'];
        $this->assertSame(['Confirmar presença', '2099-02-10T23:59', '7,3,1', 3], [$item['name'], $item['deadline'], $item['reminders'], $item['days_for_called']]);
        $this->assertArrayNotHasKey('confirmation', $about());
    }

    /** The whole event is linked at once: each round, and each activity whose prova or queue has the same code there. */
    public function testLinkingEveryPartAtOnce(): void
    {
        $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $done = $this->send($this->with('volunteer_manager'), 'link', ['event' => $this->campanha, 'linked_event' => '96ZX']);
        $this->assertSame(['96ZX', 0, []], [$done['overview']['event']['linked_event'], $done['connected'], $done['not_found']]);
        $this->assertSame(422, $this->manage($this->hr(), 'setup/link', ['event' => $this->campanha, 'linked_event' => ''])->status);
    }

    /** The page reads the dates, changes one, reads what it does, and saves with the mark of what was read. An old mark is refused. */
    public function testChangingTheDates(): void
    {
        $hr = $this->hr();
        $dates = $this->read($hr, 'dates');
        $campaign = array_intersect_key($dates['campaigns'][0], ['id' => 0, 'name' => 0, 'opens_at' => 0, 'closes_at' => 0]);
        $this->assertSame('2099-01-20T23:59', $campaign['closes_at']);
        $change = ['campaigns' => [['closes_at' => '2099-01-25T23:59'] + $campaign]];
        $review = $this->send($hr, 'dates/review', ['event' => $this->campanha, 'change' => $change]);
        $this->assertSame([[['where' => 'Nacional 2099', 'text' => 'As inscrições ficam abertas até 25/01 às 23:59.', 'refuses' => false]], false], [$review['effects'], $review['is_refused']]);
        $saved = $this->send($hr, 'dates', ['event' => $this->campanha, 'change' => $change, 'seen' => $review['mark']]);
        $this->assertSame('2099-01-25T23:59', $saved['campaigns'][0]['closes_at']);
        $this->assertSame('2099-01-25 23:59:59', $this->s->campanhas->ler($this->campanha)['fecha_em'], 'Up to the last second of the day.');

        $again = $this->manage($hr, 'setup/dates', ['event' => $this->campanha, 'change' => ['name' => 'Outro nome'], 'seen' => $review['mark']]);
        $this->assertSame([409, 'out_of_date'], self::refusal($again));
        foreach (['not a change' => ['change' => 'x'], 'something unknown' => ['change' => ['codigo' => 'x']], 'a name that is not a text' => ['change' => ['name' => 7]]] as $what => $body) {
            $this->assertSame(422, $this->manage($hr, 'setup/dates/review', ['event' => $this->campanha] + $body)->status, $what);
        }
    }

    /** Two people have the page of the activities open. The second one to save is told, and does not bring back what the first took away. */
    public function testTwoPeopleChooseActivities(): void
    {
        $hr = $this->hr();
        $round = $this->read($hr, 'round', "round=$this->rodada");
        $kept = array_values(array_map(static fn(array $a): array => ['id' => $a['id'], 'is_shown' => $a['is_shown'], 'judges_teams' => $a['judges_teams']], array_filter($round['activities'], static fn(array $a): bool => $a['is_in_round'])));
        $without = array_slice($kept, 0, -1);
        $body = ['round' => $this->rodada, 'seen' => $round['mark']];
        $after = $this->send($hr, 'activities', $body + ['activities' => $without]);
        $this->assertCount(count($kept) - 1, array_filter($after['activities'], static fn(array $a): bool => $a['is_in_round']));
        $this->assertSame([409, 'out_of_date'], self::refusal($this->manage($hr, 'setup/activities', $body + ['activities' => $kept])));
        $this->send($hr, 'activities', ['round' => $this->rodada, 'seen' => $after['mark'], 'activities' => $kept]);
    }

    /** The same with an item: what it does is read first, and an old page does not save. */
    public function testChangingAnItem(): void
    {
        $hr = $this->hr();
        $item = array_column($this->read($hr, 'round', "round=$this->rodada")['items'], null, 'name')['Camiseta e hotel'];
        $body = ['round' => $this->rodada, 'item' => $item['id'], 'is_active' => false] + array_intersect_key($item, ['name' => 0, 'help' => 0, 'deadline' => 0, 'reminders' => 0, 'days_for_called' => 0]);
        $this->assertSame(['Deixa de ser pedido. O que já foi respondido fica guardado.'], $this->send($hr, 'item/review', $body)['effects']);
        $after = $this->send($hr, 'item', $body + ['seen' => $item['mark']]);
        $this->assertFalse(array_column($after['items'], 'is_active', 'id')[$item['id']]);
        $this->assertSame([409, 'out_of_date'], self::refusal($this->manage($hr, 'setup/item', $body + ['seen' => $item['mark']])));
        $this->assertSame([403, 'forbidden'], self::refusal($this->manage($hr, 'setup/item', ['item' => 999999999, 'seen' => 'x'] + $body)));
        $this->assertSame(422, $this->manage($hr, 'setup/item', ['name' => ''] + $body + ['seen' => array_column($after['items'], 'mark', 'id')[$item['id']]])->status);
    }

    /** An e-mail is tried before it is saved. What is wrong in it comes as a sentence, and somebody else's text is not lost. */
    public function testWritingAnEmail(): void
    {
        $hr = $this->hr();
        $email = fn(): array => array_column($this->read($hr, 'texts')['emails'], null, 'code')['resultado_publicado'];
        $before = $email();
        $body = ['event' => $this->campanha, 'email' => 'resultado_publicado', 'subject' => 'Saiu: {campanha}', 'body' => "Oi, {nome}!\n{link}"];
        $this->assertSame('Saiu: Nacional 2099', $this->send($hr, 'email/preview', $body)['subject']);
        $wrong = $this->manage($hr, 'setup/email/preview', ['body' => 'Oi, {nmoe}! {link}'] + $body);
        $this->assertSame(422, $wrong->status);
        $this->assertStringContainsString('{nmoe}', $wrong->body['error']);

        $this->send($hr, 'email', $body + ['campaigns' => [$this->campanha], 'seen' => $before['mark']]);
        $this->assertSame([$before['program'], 'Saiu: {campanha}'], [$email()['program'], $email()['own'][0]['subject']]);
        $this->assertSame([409, 'out_of_date'], self::refusal($this->manage($hr, 'setup/email', $body + ['campaigns' => [], 'seen' => $before['mark']])));
    }

    /** A new version of a text, only where HR ticked. */
    public function testANewVersionOfAText(): void
    {
        $hr = $this->hr();
        $text = array_column($this->read($hr, 'texts')['texts'], null, 'title')['Compromisso do voluntário'];
        $body = ['event' => $this->campanha, 'text' => $text['id'], 'version' => $text['next_version'], 'title' => $text['title'], 'body' => 'Outras palavras.', 'url' => null];
        $this->assertSame(422, $this->manage($hr, 'setup/text', $body + ['places' => []])->status);
        $after = $this->send($hr, 'text', $body + ['places' => array_column($text['places'], 'key')]);
        $new = array_column($after['texts'], null, 'title')['Compromisso do voluntário'];
        $this->assertSame(['Outras palavras.', $text['next_version'], 0], [$new['body'], $new['version'], $new['accepted_by']]);
    }

    /** "gerente" reads all four pages. Nothing on them says they may change an event whose sign-up is open, and nothing lets them. */
    public function testTheManagerReadsAnOpenEvent(): void
    {
        $manager = $this->with('volunteer_manager');
        $this->assertSame([false, false], [$this->read($manager, 'event')['may_decide'], $this->read($manager, 'event')['status'][0]['may_change']]);
        $this->assertSame([false, false], [$this->read($manager, 'dates')['may_rename'], $this->read($manager, 'dates')['campaigns'][0]['may_change']]);
        $this->assertSame([false, false], [$this->read($manager, 'texts')['may_decide'], $this->read($manager, 'texts')['campaigns'][0]['may_change']]);
        $this->assertFalse($this->read($manager, 'round', "round=$this->rodada")['may_change']);
        $this->assertSame([403, 'forbidden'], self::refusal($this->manage($manager, 'setup/dates/review', ['event' => $this->campanha, 'change' => ['name' => 'Outro']])));
    }
}
