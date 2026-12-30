<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tomorrow is the event, somebody is missing, and Duda, who never signed up,
 * is at the desk and can work. HR gives Duda a place (BAJAAPP-131, part 5).
 *
 * The rules are tested with the service (tests/Voluntario/Db/InclusoesTest).
 * Here: who may do it, what HR's page gets, and that Duda reads only what is
 * hers. Ana has a place already, and everything is as AllocationApiTestCase says.
 */
#[Group('voluntarios')]
final class InclusionTest extends AllocationApiTestCase
{
    private const REASON = 'Motivo que só o RH pode ler';
    /** Decides, tells people, and has the extra role "Inclusão de última hora". */
    private Caller $desk;
    private string $cpf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->with('volunteer_hr', name: 'balcao');
        $this->desk = $this->with('volunteer_late_includer', name: 'balcao');
        $this->cpf = self::cpf('123456780');
        $this->withPlace(['Ana' => null]);
        $this->clock->moveTo('2099-03-17 10:00:00');
    }

    private function find(string $by, string $typed, ?Caller $who = null): Answer
    {
        return $this->manage($who ?? $this->desk, 'round/allocation/include/find', ['round' => $this->rodada, 'by' => $by, 'typed' => $typed]);
    }

    /** What HR typed about Duda, and where Duda goes. @param array<string, mixed> $change */
    private function request(array $change = []): array
    {
        return $change + [
            'round' => $this->rodada, 'who' => ['name' => 'Duda Teste', 'phone' => '11 92222-2222', 'email' => 'duda@exemplo.invalid', 'cpf' => $this->cpf], 'teams' => ['has_ties' => false],
            'to' => ['kind' => 'activity', 'activity' => $this->activity('projeto'), 'day' => self::WED], 'rehearsal' => true,
        ];
    }

    private function include(array $change = [], ?Caller $who = null): Answer
    {
        return $this->manage($who ?? $this->desk, 'round/allocation/include', $this->request($change));
    }

    /** A rehearsal, and then the same for real. */
    private function saved(array $change = []): array
    {
        $mark = $this->include($change)->body['mark'];
        $answer = $this->include(['rehearsal' => false, 'mark' => $mark, 'reason' => self::REASON, 'confirmed' => true] + $change);
        $this->assertSame([200, true], [$answer->status, $answer->body['saved'] ?? null], (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        return $answer->body;
    }

    /**
     * The whole way: nobody is found, HR types who Duda is, sees what would
     * happen, and saves it telling Duda.
     *
     *   - the rehearsal makes nobody
     *   - then Duda is on the board, marked as somebody who has to complete the registration
     *   - Duda gets two e-mails, one with the link. No answer to HR has that link
     *   - the reason is in none of them
     */
    public function testSomebodyNew(): void
    {
        $this->assertSame([], $this->find('cpf', $this->cpf)->body['people']);
        $people = $this->quantas('pessoa');
        $rehearsal = $this->include()->body;
        $this->assertSame([false, true, true, 0, null], [$rehearsal['saved'], $rehearsal['is_new'], $rehearsal['sends_link'], $rehearsal['people'][0]['person'], $rehearsal['board']]);
        $this->assertSame(['Projeto'], $rehearsal['people'][0]['changes'][0]['now']['activities']);
        $this->assertSame($people, $this->quantas('pessoa'), 'a rehearsal makes nobody');

        $done = $this->saved(['tell' => true, 'message' => 'Procure a Bia na tenda 2.']);
        $duda = self::byFirstName($done['board']['people'])['Duda'];
        $this->assertSame([true, $this->desk->username], [$duda['included']['must_complete'], $duda['included']['by']]);
        $this->assertStringStartsWith(self::REASON, $duda['included']['reason'], 'and then what HR confirmed');
        $this->assertNull(self::byFirstName($done['board']['people'])['Ana']['included']);
        $this->assertSame([true, $duda['id']], [$done['people'][0]['told'], $done['people'][0]['person']]);

        $this->enviarFila();
        $theirs = array_values(array_filter($this->carteiro->enviados, static fn(array $e): bool => $e['para'] === 'duda@exemplo.invalid'));
        $emails = (string) json_encode($theirs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertNotSame([], $theirs);
        $this->assertStringContainsString('Procure a Bia na tenda 2.', $emails);
        $this->assertStringNotContainsString(self::REASON, $emails);
        $this->assertSame(1, preg_match('#https?://[^\s"\\\\]+?[\#?/]([A-Za-z0-9_-]{40,})#', $emails, $link), 'the link is in the e-mail');
        $this->assertStringNotContainsString($link[1], (string) json_encode($done));
    }

    /** Without a reason, or without having seen a rehearsal, nothing is saved. */
    public function testItNeedsAReasonAndARehearsal(): void
    {
        $mark = $this->include()->body['mark'];
        $this->assertSame(422, $this->include(['rehearsal' => false, 'reason' => self::REASON, 'confirmed' => true])->status);
        $this->assertSame(422, $this->include(['rehearsal' => false, 'mark' => $mark, 'confirmed' => true])->status);
        $this->assertSame(['Ana'], array_keys(self::byFirstName($this->board()['people'])));
    }

    /** Each wrong field has its own message, under the name the page gave it. */
    public function testWhatWasTypedWrong(): void
    {
        $answer = $this->include(['who' => ['name' => '', 'phone' => '12', 'email' => 'duda', 'cpf' => '111'], 'teams' => ['has_ties' => true, 'ties' => '']]);
        $this->assertSame(422, $answer->status);
        $this->assertEqualsCanonicalizing(['name', 'phone', 'email', 'cpf', 'ties'], array_keys((array) $answer->body['fields']));
        $this->assertSame(422, $this->find('cpf', '123')->status);
        $this->assertSame(422, $this->find('name', 'Duda')->status, 'nobody is looked for by name: too many people would be found');
    }

    /** The search finds Ana, who has a place: HR goes to it instead of including her twice. */
    public function testSomebodyWhoIsHereAlready(): void
    {
        $email = (string) $this->banco->valor('SELECT email FROM pessoa_email WHERE pessoa_id = ?', [$this->s->pessoas->porConta($this->callers['Ana']->forumUserId)]);
        $found = $this->find('email', $email)->body['people'];
        $this->assertSame([['has_place', $this->people['Ana']]], array_map(static fn(array $p): array => [$p['state'], $p['person']], $found));
        $this->assertSame(409, $this->include(['who' => ['record' => $found[0]['record']]])->status);
    }

    /** Duda gives the e-mail that Bia uses too. HR sees Bia before saving: it may be the same person. */
    public function testSomebodyWithTheSameEmail(): void
    {
        $bia = $this->registered('Bia Teste');
        $email = (string) $this->banco->valor('SELECT email FROM pessoa_email WHERE pessoa_id = ?', [$this->s->pessoas->porConta($bia->forumUserId)]);
        $rehearsal = $this->include(['who' => ['email' => $email] + $this->request()['who']])->body;
        $this->assertSame([['Bia Teste', ['email']]], array_map(static fn(array $p): array => [$p['name'], array_values(array_intersect($p['same'], ['email']))], $rehearsal['similar']));
        $this->assertNotSame([], $rehearsal['confirm']);
    }

    /**
     * Who may. HR without the extra role reads on the board that they may not,
     * and is refused. The extra role alone, without managing volunteers, is
     * worth nothing. And before the result, or after the event, it is not the time.
     */
    public function testWhoMay(): void
    {
        $this->assertSame(['may', 'may_not'], [$this->board($this->desk)['including'], $this->board($this->rh)['including']]);
        $this->assertRefused(403, 'forbidden', $this->include(who: $this->rh));
        $this->assertRefused(403, 'forbidden', $this->find('cpf', $this->cpf, $this->rh));
        $alone = $this->with('volunteer_late_includer', name: 'sozinha');
        $this->assertRefused(403, 'forbidden', $this->find('cpf', $this->cpf, $alone));
        $this->assertRefused(403, 'forbidden', $this->include(who: $alone));

        $this->clock->moveTo('2099-03-22 10:00:00');
        $this->assertSame('not_now', $this->board($this->desk)['including']);
        $this->assertSame(409, $this->find('cpf', $this->cpf)->status);
    }

    /** The e-mail was typed wrong, so the link never arrived. HR writes the right address, and why, and sends another. Gil, who may include people and does not decide, sends it again, and corrects no address. For Ana, who signed up, there is no link. */
    public function testAnotherLink(): void
    {
        $duda = self::byFirstName($this->saved()['board']['people'])['Duda']['id'];
        $this->enviarFila();
        $send = fn(array $body, ?Caller $who = null): Answer => $this->manage($who ?? $this->desk, 'round/allocation/include/link', ['round' => $this->rodada] + $body);
        $this->with('volunteer_manager', name: 'gil');
        $gil = $this->with('volunteer_late_includer', name: 'gil');
        $this->assertSame(['sent' => true], $send(['person' => $duda], $gil)->body);
        $right = ['person' => $duda, 'email' => 'certa@exemplo.invalid', 'reason' => 'Digitado errado'];
        $this->assertRefused(403, 'forbidden', $send($right, $gil));
        $this->assertSame(['reason'], array_keys($send(['reason' => ''] + $right)->body['fields']));
        $this->assertSame(['email'], array_keys($send(['email' => 'errado'] + $right)->body['fields']));
        $this->assertSame(['sent' => true], $send($right)->body);
        $this->enviarFila();
        $this->assertContains('certa@exemplo.invalid', array_column($this->carteiro->enviados, 'para'));
        $this->assertSame(409, $send(['person' => $this->people['Ana']])->status);
    }

    /** "Pessoas da rodada" marks Duda too, and can show only who came in like that. Ana signed up. */
    public function testTheListOfTheRound(): void
    {
        $this->saved();
        $list = fn(string $included): array => array_column($this->manage($this->desk, 'round/people', ['round' => $this->rodada, 'filters' => ['included' => $included], 'page' => 1])->body['items'], 'included', 'name');
        $this->assertEqualsCanonicalizing(['Ana Teste', 'Duda Teste'], array_keys($list('')));
        $this->assertNull($list('')['Ana Teste']);
        foreach (['all', 'must_complete'] as $only) {
            $this->assertSame(['Duda Teste'], array_keys($list($only)));
        }
        $this->assertTrue($list('all')['Duda Teste']['must_complete']);
        $this->assertSame(422, $this->manage($this->desk, 'round/people', ['round' => $this->rodada, 'filters' => ['included' => 'sim'], 'page' => 1])->status);
    }
}
