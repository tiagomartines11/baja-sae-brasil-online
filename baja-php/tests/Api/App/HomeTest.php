<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Limits;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Prova\Db\Support\JuizPages;
use Baja\Tests\Rbac\Db\RbacPageTestCase;
use Baja\Tests\Support\AppContract;
use Baja\Tests\Support\FormulaEvent;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Início: the links each person finds when they open the app.
 *
 * THE SITUATION
 *
 * Judges have always started at juiz/index.php, which lists what their roles
 * open. The app now shows the same list. If the two ever differed, somebody
 * would look for a prova in the app, not find it, and think they had lost
 * their role. So for EVERY role this test opens the real old page and asks
 * the API, and compares three things: what we expect, what the page shows
 * and what the API answers.
 *
 * THE MADE-UP WORLD (RbacDbTestCase, plus three provas)
 *
 *     96BR   ZZA  counted by laps          ZZB  no fields to fill in
 *            ZZN  an ordinary prova        ZZR  "rolling" (many entries per team)
 *            ZZT  a tournament
 *     96SE   ZZA  no fields to fill in     (another program, another event)
 */
final class HomeTest extends RbacPageTestCase
{
    use JuizPages;

    private const LAPS = 'contagem.php?p=ZZA';
    private const NORMAL = 'dashboard.php?p=ZZN';
    private const ROLLING = 'rolling_entry.php?p=ZZR';
    private const TOURNAMENT = 'tournament_entry.php?p=ZZT';
    private const PROVAS = [self::LAPS, self::NORMAL, self::ROLLING, self::TOURNAMENT];

    protected function setUp(): void
    {
        parent::setUp();
        $field = '"inputs": [{"code": "NOTA", "name": "Nota", "type": "numb"}]';
        $prova = $this->con->prepare("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96BR', ?, ?, ?)");
        // A name with characters that mean something in HTML must arrive whole in both.
        $prova->execute(['ZZN', 'Tração & "Força" <1>', "{{$field}}"]);
        $prova->execute(['ZZR', 'Penalidades', "{\"type\": \"rolling\", $field}"]);
        $prova->execute(['ZZT', 'Chaveamento', '{"type": "tournament"}']);
    }

    protected function tearDown(): void
    {
        Authorization::useServices(null);
        FormulaEvent::remove($this->con);
        parent::tearDown();
    }

    /**
     * Every role there is, given in 96BR or above it, and the links it opens there.
     *
     * @return array<string, array{0: string, 1: ScopeNode, 2: string[]}>
     */
    public static function roles(): array
    {
        $platform = ScopeNode::platform();
        $program = ScopeNode::programa('BAJA');
        $event = ScopeNode::evento('96BR');
        $all = [...self::PROVAS, 'premiacoes.php', 'certificados.php', 'timer.php', 'admin_filas.php', 'admin.php', 'admin_usuarios.php'];
        return [
            'platform admin' => ['platform_admin', $platform, $all],
            'program manager' => ['program_manager', $program, $all],
            'event manager' => ['event_manager', $event, [...self::PROVAS, 'premiacoes.php', 'timer.php', 'admin_filas.php', 'admin.php', 'admin_usuarios.php']],
            'head judge, ordinary prova' => ['head_judge', ScopeNode::prova('96BR', 'ZZN'), [self::NORMAL, 'admin_usuarios.php']],
            'head judge, lap prova' => ['head_judge', ScopeNode::prova('96BR', 'ZZA'), [self::LAPS, 'admin_usuarios.php']],
            'judge, ordinary prova' => ['judge', ScopeNode::prova('96BR', 'ZZN'), [self::NORMAL]],
            'judge, rolling prova' => ['judge', ScopeNode::prova('96BR', 'ZZR'), [self::ROLLING]],
            'judge, tournament' => ['judge', ScopeNode::prova('96BR', 'ZZT'), [self::TOURNAMENT]],
            'judge, lap prova' => ['judge', ScopeNode::prova('96BR', 'ZZA'), [self::LAPS]],
            'judge, prova with nothing to fill in' => ['judge', ScopeNode::prova('96BR', 'ZZB'), []],
            'lap counter' => ['lap_counter', ScopeNode::prova('96BR', 'ZZA'), [self::LAPS]],
            'pit logger' => ['pit_logger', ScopeNode::prova('96BR', 'ZZA'), [self::LAPS]],
            'queue manager' => ['queue_manager', ScopeNode::fila('96BR', 1), ['admin_filas.php']],
            'timer manager' => ['timer_manager', $event, ['timer.php']],
            'timer operator' => ['timer_operator', $event, ['timer.php']],
            'awards viewer' => ['awards_viewer', $event, ['premiacoes.php']],
            'certificate manager' => ['certificate_manager', $program, ['certificados.php']],
            // The volunteers' pages for HR are in the app, not in this list.
            'volunteer manager' => ['volunteer_manager', $program, []],
            // They appoint the leaders of activities, so they reach "Papéis" (BAJAAPP-119).
            'volunteer HR' => ['volunteer_hr', $program, ['admin_usuarios.php']],
            // SAE's staff: they only read HR's pages, which are in the app too (BAJAAPP-155).
            'reader of HR pages' => ['volunteer_reader', $program, []],
            'reader of CPFs' => ['volunteer_cpf_reader', $program, []],
            'reader of diets' => ['volunteer_sensitive_reader', $program, []],
            'reader of the list for the kitchen' => ['volunteer_kitchen_reader', $program, []],
            'includer of people who never signed up' => ['volunteer_late_includer', $program, []],
        ];
    }

    /** @param string[] $expected */
    #[DataProvider('roles')]
    public function testTheAppAndTheOldPageGiveTheSameList(string $role, ScopeNode $place, array $expected): void
    {
        $this->giveDirectly($this->user('ana'), $role, $place);

        $page = $this->linksOf($this->openAs('ana', '96BR', 'index.php')['body']);
        $answer = $this->home('ana', '96BR');
        $this->assertSame(200, $answer->status);
        $api = [];
        foreach ($answer->body['items'] as $item) {
            $this->assertStringStartsWith('http://juiz.baja.local/96BR/', $item['url'], 'the address opens the right event');
            $api[substr($item['url'], strlen('http://juiz.baja.local/96BR/'))] = $item['label'];
        }

        $this->assertSame($api, $page, 'the page and the API, links and names, in the same order');
        $found = array_keys($api);
        sort($found);
        sort($expected);
        $this->assertSame($expected, $found);
        // The app's config editor: for whoever has the old configuration pages.
        $this->assertSame(in_array('admin.php', $expected, true), $answer->body['can_configure']);
        $this->assertSame(in_array('admin.php', $expected, true), $answer->body['can_notify']);
        $this->assertSame(in_array('admin.php', $expected, true), $answer->body['can_manage_cars']);
    }

    /** A role created tomorrow has to get its line in roles() above, or nobody checked what it shows. */
    public function testEveryRoleIsInTheListAbove(): void
    {
        $existing = $this->con->query("SELECT code FROM role WHERE code NOT LIKE 'zz\\_%' ORDER BY code")->fetchAll(\PDO::FETCH_COLUMN);
        // The one role that is never given in an event: the test below.
        $tested = array_values(array_unique([...array_column(self::roles(), 0), 'activity_leader']));
        sort($tested);
        $this->assertSame($existing, $tested);
    }

    /** Leo leads an activity of the volunteers. That opens nothing in the judge area, at any event: his page is in the app. */
    public function testALeaderOfAnActivityHasNothingInTheJudgeArea(): void
    {
        $this->giveDirectly($this->user('leo'), 'activity_leader', ScopeNode::atividade(1));
        $answer = $this->home('leo');
        $this->assertSame([200, [], []], [$answer->status, $answer->body['events'], $answer->body['items']]);
        $this->assertSame(403, $this->home('leo', '96BR')->status);
    }

    /** Ana is a judge at 96BR only: that is the only event offered, and the one that opens. */
    public function testOnlyTheEventsThePersonHasARoleInAreOffered(): void
    {
        $this->giveDirectly($this->user('ana'), 'judge', ScopeNode::prova('96BR', 'ZZN'));
        $answer = $this->home('ana')->body;
        $this->assertSame(['96BR'], array_column($answer['events'], 'id'));
        $this->assertSame('96BR', $answer['event']['id']);
    }

    /**
     * Another event, and one that does not exist: refused with the same words,
     * so the answer does not tell which events exist. The old page refuses too.
     */
    public function testAnotherEventIsRefused(): void
    {
        $this->giveDirectly($this->user('ana'), 'judge', ScopeNode::prova('96BR', 'ZZN'));
        $other = $this->home('ana', '96SE');
        $missing = $this->home('ana', '99ZZ');
        $this->assertSame([403, 'forbidden'], [$other->status, $other->body['code']]);
        $this->assertEquals($other, $missing);
        $this->assertSame(Authorization::REFUSAL, $this->openAs('ana', '96SE', 'index.php')['body']);
    }

    /** The event under way opens by itself, even when there is a newer one. */
    public function testTheEventUnderWayOpensFirst(): void
    {
        $this->giveDirectly($this->user('ana'), 'platform_admin', ScopeNode::platform());
        $this->con->exec("UPDATE evento SET em_andamento = 1, ano = 2098 WHERE evento_id = '96SU'");
        $answer = $this->home('ana')->body;
        $this->assertSame('96SU', $answer['event']['id']);
        $this->assertNotSame('96SU', $answer['events'][0]['id'], 'the list itself stays newest first');
    }

    /**
     * Two competitions share this system, and each marks its own default
     * event. A platform admin may open both. The app is on Baja's address, so
     * it opens Baja's event, although Fórmula's (97FO) is newer and marked too.
     */
    public function testAnotherProgramsDefaultEventDoesNotTakeOver(): void
    {
        FormulaEvent::load($this->con);
        $this->con->exec("UPDATE evento SET em_andamento = 1 WHERE evento_id = '96BR'");
        $this->giveDirectly($this->user('ana'), 'platform_admin', ScopeNode::platform());
        $answer = $this->home('ana')->body;
        $this->assertContains('97FO', array_column($answer['events'], 'id'), 'it can still be chosen');
        $this->assertSame('96BR', $answer['event']['id']);
    }

    /** Somebody who works only for Fórmula has nothing of Baja's to open: they get their own event, not an empty page. */
    public function testAFormulaJudgeGetsTheFormulaEvent(): void
    {
        FormulaEvent::load($this->con);
        $this->giveDirectly($this->user('ana'), 'judge', ScopeNode::prova('97FO', 'CST'));
        $this->assertSame('97FO', $this->home('ana')->body['event']['id']);
    }

    /** A role that was taken away shows nothing any more. */
    public function testARevokedRoleShowsNothing(): void
    {
        $this->giveDirectly($this->user('ana'), 'judge', ScopeNode::prova('96BR', 'ZZN'), revokedAt: '2099-01-02 00:00:00');
        $this->assertSame(['event' => null, 'events' => [], 'items' => [], 'can_configure' => false, 'can_notify' => false, 'can_manage_cars' => false, 'teams_program' => null], $this->home('ana')->body);
    }

    /** A volunteer: a forum account and no row in `user`. Empty, and not an error. */
    public function testAVolunteerGetsEmptyLists(): void
    {
        $answer = $this->ask(new Caller(9002, 'voluntaria', null), null);
        $this->assertSame(200, $answer->status);
        $this->assertSame(['event' => null, 'events' => [], 'items' => [], 'can_configure' => false, 'can_notify' => false, 'can_manage_cars' => false, 'teams_program' => null], $answer->body);
        $this->assertSame(403, $this->ask(new Caller(9002, 'voluntaria', null), '96BR')->status);
    }

    public function testAVisitorHasToLogIn(): void
    {
        $this->assertSame(401, $this->ask(null, null)->status);
    }

    // --- Helpers ---------------------------------------------------------------------------

    private function home(string $user, ?string $event = null): Answer
    {
        $row = UserQuery::create()->findPk($this->user($user));
        return $this->ask(new Caller(9001, (string) $row->getUsername(), $row), $event);
    }

    private function ask(?Caller $caller, ?string $event): Answer
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $dispatcher = new Dispatcher(Endpoints::all(), static fn(): ?Caller => $caller, new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]));
        $query = $event === null ? '' : "evt=$event";
        $answer = $dispatcher->respond([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/api/app/home' . ($query === '' ? '' : "?$query"),
            'QUERY_STRING' => $query,
        ]);
        AppContract::assertAnswer('GET', '/api/app/home', $answer->status, (string) json_encode($answer->body));
        return $answer;
    }

    /** @return array<string, string> address => name: the page's own links, without "Logout" and the fixed "Resultados" */
    private function linksOf(string $html): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $links = [];
        foreach ($document->getElementsByTagName('a') as $link) {
            $address = $link->getAttribute('href');
            if ($address !== 'login.php?act=logout' && !preg_match('~^https?://~', $address)) {
                $links[$address] = $link->textContent;
            }
        }
        return $links;
    }
}
