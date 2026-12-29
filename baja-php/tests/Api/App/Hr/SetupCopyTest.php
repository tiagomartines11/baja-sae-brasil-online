<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use PHPUnit\Framework\Attributes\Group;

/**
 * HR copies an event on the page "Novo evento" (BAJAAPP-134). What comes along
 * is tested in CopiaEventoTest. Here: what the page gets and sends, above all
 * the dates, which the browser writes in another way than the database.
 */
#[Group('voluntarios')]
final class SetupCopyTest extends HrApiTestCase
{
    /** The page asks what there is to copy, changes the year, and sends it back. */
    private function request(array $source, array $change = []): array
    {
        $later = static fn(?string $when): ?string => $when === null ? null : str_replace('2099', '2100', $when);
        return $change + ['event' => $this->campanha, 'name' => 'Nacional 2100', 'with_demand' => true, 'campaigns' => array_map(static fn(array $c): array => [
            'id' => $c['id'], 'name' => 'Nacional 2100', 'opens_at' => $later($c['opens_at']), 'closes_at' => $later($c['closes_at']),
            'rounds' => array_map(static fn(array $r): array => ['id' => $r['id'], 'from' => $later($r['from']), 'to' => $later($r['to'])], $c['rounds']),
            'items' => array_map(static fn(array $i): array => ['id' => $i['id'], 'deadline' => $later($i['deadline'])], array_merge(...array_column($c['rounds'], 'items'))),
        ], $source['campaigns'])];
    }

    /**
     * Sign-up closes on 20 January at 23:59. The browser has no seconds, and
     * the volunteer who sends at 23:59:30 must still be on time: the new date
     * goes up to the last second too.
     */
    public function testHrCopiesAnEvent(): void
    {
        $hr = $this->with('volunteer_manager');
        $source = $this->get($hr, 'manage/volunteers/setup/copy?prog=' . self::PROGRAM . "&event=$this->campanha");
        $this->assertSame(200, $source->status, (string) json_encode($source->body));
        [$campaign] = $source->body['campaigns'];
        $this->assertSame('2099-01-20T23:59', $campaign['closes_at']);
        $this->assertSame(['2099-03-18', '2099-03-21'], [$campaign['rounds'][0]['from'], $campaign['rounds'][0]['to']]);

        $answer = $this->manage($hr, 'setup/copy', $this->request($source->body));
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertSame([], $answer->body['warnings']);
        $this->assertSame(['rascunho', '2100-01-20 23:59:59'], array_map(fn(string $c) => $this->s->campanhas->ler($answer->body['event'])[$c], ['estado', 'fecha_em']));

        // Both are in the list, the new one first.
        $events = $this->get($hr, 'manage/volunteers/setup/events?prog=' . self::PROGRAM)->body['events'];
        $this->assertSame([$answer->body['event'], $this->campanha], array_slice(array_column($events, 'id'), 0, 2));
        $this->assertSame(['Nacional 2100', 'rascunho'], [$events[0]['name'], $events[0]['campaigns'][0]['state']]);

        // A second click on the button: refused with a sentence, and not a second event.
        $again = $this->manage($hr, 'setup/copy', $this->request($source->body));
        $this->assertSame([409, 'Já existe o evento "Nacional 2100". Escolha outro nome.'], [$again->status, $again->body['error']]);
    }

    /** What a page would never send, but somebody else could. Nothing is created. */
    public function testARequestThatMakesNoSense(): void
    {
        $hr = $this->hr();
        $good = $this->request($this->get($hr, 'manage/volunteers/setup/copy?prog=' . self::PROGRAM . "&event=$this->campanha")->body);
        $campaign = $good['campaigns'][0];
        $before = $this->banco->valor('SELECT COUNT(*) FROM voluntario_campanha');
        foreach ([
            'no name' => ['name' => ' '] + $good,
            'no campaigns' => ['campaigns' => []] + $good,
            'campaigns that are not a list' => ['campaigns' => 'todas'] + $good,
            'a round without its dates' => ['campaigns' => [['rounds' => []] + $campaign]] + $good,
            'a time in another form' => ['campaigns' => [['opens_at' => '07/01/2100'] + $campaign]] + $good,
            'a day that does not exist' => ['campaigns' => [['rounds' => [['id' => $campaign['rounds'][0]['id'], 'from' => '2100-02-30', 'to' => '2100-03-02']]] + $campaign]] + $good,
            'with the demand?' => ['with_demand' => 'sim'] + $good,
        ] as $what => $body) {
            $this->assertSame(422, $this->manage($hr, 'setup/copy', $body)->status, $what);
        }
        $this->assertSame($before, $this->banco->valor('SELECT COUNT(*) FROM voluntario_campanha'));
    }
}
