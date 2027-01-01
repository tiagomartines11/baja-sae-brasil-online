<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Caller;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Hr\RegistrationEndpoints;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use PHPUnit\Framework\Attributes\Group;

/**
 * SAE's staff open HR's pages and change nothing (BAJAAPP-155). Their role is
 * "Consulta de voluntários" (volunteer_reader), with voluntario.read alone.
 *
 * Three things are proved here, about every endpoint of HR:
 *
 *   1. EACH ONE IS CLASSIFIED: in READS or in REFUSES. Somebody who writes a new
 *      endpoint has to choose, or the first test fails.
 *   2. WHAT READS, ONLY READS. The database is the same before and after.
 *   3. NOTHING LEAKS. Texts that nobody else would write, like
 *      "SEGREDO-DA-DECISAO", are put wherever HR writes for itself. Then
 *      everything the reader can open is searched for them. The same search as
 *      HR must find them, or it would prove nothing.
 */
#[Group('voluntarios')]
final class ReaderTest extends HrApiTestCase
{
    use HrRequests;

    /** What the reader sees. */
    private const READS = [
        'GET /programs', 'POST /registrations', 'GET /registration',
        'GET /events', 'GET /event', 'GET /event/totals', 'POST /event/signups',
        'GET /rounds', 'GET /round', 'GET /round/demand', 'GET /round/demand/event', 'GET /round/demand/changes', 'GET /round/leaders',
        'GET /round/selection', 'GET /round/selection/overview', 'POST /round/selection/people', 'GET /round/publication',
        'GET /round/waitlist', 'POST /round/waitlist/people', 'POST /round/people', 'GET /round/people/changes',
        'GET /round/items', 'GET /round/items/totals', 'POST /round/items/people', 'GET /round/items/person',
        'GET /round/allocation', 'GET /round/allocation/map', 'GET /round/person', 'GET /attendance/day',
    ];

    /** About what somebody leads or marks. Anybody logged in may ask, and the reader's answer is an empty list. */
    private const EMPTY = ['GET /attendance', 'GET /demand/mine', 'GET /kitchen'];

    /**
     * What the reader may not call. Most of it changes something. The ones that
     * only read are here for what they show, or because everything on their page
     * is a change.
     */
    private const REFUSES = [
        // Changes to a person's registration, and what is read one at a time, with a purpose.
        'POST /registrations/approve', 'POST /registration/ask', 'POST /registration/approve', 'POST /registration/refuse', 'POST /registration/reopen',
        'POST /registration/read-cpf', 'POST /registration/read-answers', 'POST /registration/read-standing-reason',
        'POST /registration/check-identity', 'POST /registration/check-name', 'POST /registration/mistake-is-right', 'POST /registration/correct-history', 'POST /registration/annul-history',
        'POST /registration/correct-email', 'POST /registration/remove-photo', 'POST /registration/change-photo',
        'GET /relations/activities', 'POST /relations/clear', 'POST /registration/evaluate-relation', 'GET /history-options',
        'GET /duplicates', 'GET /duplicate', 'POST /duplicate/decide', 'POST /duplicate/send-again', 'POST /duplicate/correct-email', 'POST /duplicate/give-up',
        // Events: who was let in and why, everybody in one file, and "Preparar".
        'POST /event/audience', 'GET /event/exceptions', 'POST /event/exceptions/add', 'POST /event/exceptions/remove', 'POST /event/signups/export',
        'GET /setup/events', 'GET /setup/copy', 'POST /setup/copy', 'GET /setup/event', 'POST /setup/open', 'POST /setup/close', 'POST /setup/link',
        'GET /setup/dates', 'POST /setup/dates', 'POST /setup/dates/review', 'GET /setup/round', 'POST /setup/activities', 'POST /setup/items', 'POST /setup/item', 'POST /setup/item/review',
        'GET /setup/texts', 'POST /setup/email/preview', 'POST /setup/email', 'POST /setup/text',
        // A round: its settings, the head judges' requests, the rules, and saying who leads.
        'GET /round/settings', 'GET /round/event', 'POST /round/event', 'POST /round/hours', 'POST /round/limit', 'POST /round/approvals', 'POST /round/default-activity',
        'GET /round/requests', 'POST /round/requests/find', 'POST /round/requests/add', 'POST /round/requests/withdraw',
        'GET /round/rules', 'POST /round/rules', 'POST /round/rules/publish',
        'POST /round/demand/save', 'POST /round/demand/close', 'POST /round/demand/reopen', 'POST /round/demand/copy', 'POST /activity/people',
        'POST /round/leaders/find', 'POST /round/leaders/appoint', 'POST /round/leaders/remove',
        'POST /round/selection/run', 'POST /round/selection/decide', 'POST /round/selection/undo', 'POST /round/selection/approve', 'POST /round/publish',
        'POST /round/waitlist/call', 'POST /round/people/decide', 'POST /round/items/mark', 'POST /round/items/document', 'POST /round/items/deadline',
        // The allocation: its reasons and messages, WhatsApp groups, links to complete a registration, the judge area, the history.
        'GET /round/allocation/person', 'POST /round/allocation/who', 'POST /round/allocation/change', 'POST /round/allocation/was-saved', 'GET /round/allocation/left',
        'GET /round/allocation/suggestions', 'POST /round/allocation/accept', 'GET /round/allocation/messages', 'POST /round/allocation/tell', 'POST /round/allocation/answer',
        'POST /round/allocation/include/find', 'POST /round/allocation/include', 'POST /round/allocation/include/link', 'GET /round/guidance', 'POST /round/guidance/save',
        'GET /round/roles', 'POST /round/roles/choose', 'POST /round/roles/give', 'POST /round/roles/take', 'GET /round/history', 'POST /round/history/write',
        // The kitchen has a role of its own.
        'GET /kitchen/list', 'POST /kitchen/people', 'POST /kitchen/name',
        'POST /attendance/mark',
    ];

    private const FRI = '2099-03-20';
    private const LINK = 'https://chat.whatsapp.com/GrupoInventado123';
    private const DOCUMENT = 'https://exemplo.invalid/termo-da-ana';

    private Caller $rh;
    private Caller $reader;
    /** @var array<string, int> first name => their registration */
    private array $registrations = [];
    /** @var array<string, int> first name => their candidacy */
    private array $people = [];
    /** @var array<string, Caller> */
    private array $callers = [];
    /** The line of the demand in Projeto, on Friday. */
    private int $line;
    /** A line with a place nobody has. Null before the result is out: nobody is called until then. */
    private ?int $open = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->hr();
        $this->reader = $this->with('volunteer_reader', name: 'consulta');
    }

    // ---- The scene ---------------------------------------------------------

    /** Signed up and approved. */
    private function approved(string $name): void
    {
        $this->callers[$name] = $this->signedUp("$name Teste");
        $this->registrations[$name] = $this->registrationOf($this->callers[$name]);
        $this->s->analiseCadastros->aprovar($this->registrations[$name], $this->rank('assessor'), $this->rh->user, semCpf: true);
        $this->people[$name] = $this->candidatura($this->personOf($this->registrations[$name]));
    }

    private function activity(string $code): int
    {
        return (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, $code]);
    }

    /** HR presses a button, and it must work. @param array<string, mixed> $body @return array<string, mixed> */
    private function press(string $path, array $body): array
    {
        $answer = $this->manage($this->rh, $path, $body);
        $this->assertSame(200, $answer->status, "$path: " . json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        return $answer->body;
    }

    /**
     * Friday needs one person in Projeto and one in Final. Ana, Bia,
     * Caio and Eva signed up and were approved. The selection gives the places
     * to Ana and Caio, because HR decided that Bia and Eva wait. Wherever HR may
     * write, there is a secret.
     */
    private function selected(): void
    {
        $user = $this->rh->user;
        array_map($this->approved(...), ['Ana', 'Bia', 'Caio', 'Eva']);
        $this->s->ajustes->mudarHoras($this->rodada, '14:00', '17:00', $user);
        $this->s->ajustes->mudarLimite($this->rodada, 10, $user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, [
            'elegibilidade' => [], 'prioridades' => [['nome' => 'SEGREDO-DA-PRIORIDADE', 'formula' => '$pedido_do_chefe > 0']], 'desempates' => [['tipo' => 'pedido_do_chefe', 'limite' => 5]],
        ], $user), $user);
        $this->s->pedidosChefe->registrar($this->rodada, $this->personOf($this->registrations['Ana']), 'SEGREDO-QUEM-PEDIU', 'SEGREDO-DO-PEDIDO', $user);
        foreach (['final', 'projeto'] as $code) {
            $saved = $this->press('round/demand/save', ['round' => $this->rodada, 'line' => null, 'data' => ['activities' => [$this->activity($code)], 'people' => 1, 'day' => self::FRI, 'note' => 'SEGREDO-DA-DEMANDA']]);
            $this->line = $saved['lines'][0]['id'];
        }
        $run = $this->press('round/selection/run', ['round' => $this->rodada, 'seen' => null])['selection'];
        $list = $this->press('round/selection/people', ['round' => $this->rodada, 'selection' => $run['id'], 'filters' => (object) [], 'page' => 1])['items'];
        $wait = array_values(array_filter($list, static fn(array $p): bool => in_array($p['name'], ['Bia Teste', 'Eva Teste'], true)));
        $this->press('round/selection/decide', ['round' => $this->rodada, 'selection' => $run['id'], 'people' => array_map(static fn(array $p): array => ['id' => $p['id'], 'mark' => $p['mark']], $wait), 'decision' => 'espera', 'reason' => 'SEGREDO-DA-DECISAO']);
    }

    /** The result is out. Caio is refused, Bia is called to his place, and one more place is needed, which Eva could take. What HR writes about each has a secret. */
    private function published(): void
    {
        $run = $this->s->selecoes->daRodada($this->rodada, $this->rh->user)[0]['selecao_id'];
        $this->s->selecoes->aprovar($run, $this->rh->user, $this->s->selecoes->ler($run, $this->rh->user)['impressao']);
        $this->publicar();
        $this->press('round/people/decide', ['round' => $this->rodada, 'person' => $this->people['Caio'], 'seen' => 'selecionado', 'to' => 'recusado', 'reason' => 'SEGREDO-DA-RECUSA']);
        [$open] = $this->get($this->rh, "manage/volunteers/round/waitlist?prog=ZZEXEMPLO&round={$this->rodada}")->body['open'];
        $this->press('round/waitlist/call', ['round' => $this->rodada, 'person' => $this->people['Bia'], 'lines' => [$open['line']], 'reason' => 'SEGREDO-DA-CHAMADA', 'warnings' => null]);
        $this->open = $this->press('round/demand/save', ['round' => $this->rodada, 'line' => null, 'data' => ['activities' => [$this->activity('final')], 'people' => 1, 'day' => self::FRI, 'rank' => $this->rank('assessor')]])['lines'][0]['id'];
        $this->press('round/guidance/save', ['round' => $this->rodada, 'activity' => $this->activity('projeto'), 'seen' => ['whatsapp' => null, 'note' => null], 'whatsapp' => self::LINK, 'note' => 'SEGREDO-DA-NOTA']);
        $items = $this->get($this->rh, "manage/volunteers/round/items/person?prog=ZZEXEMPLO&round={$this->rodada}&person={$this->people['Ana']}")->body['items'];
        $document = array_values(array_filter($items, static fn(array $i): bool => $i['kind'] === 'documento'))[0];
        $this->press('round/items/document', ['round' => $this->rodada, 'person' => $this->people['Ana'], 'item' => $document['id'], 'seen' => $document['mark'], 'state' => 'enviado', 'received_on' => null, 'address' => self::DOCUMENT]);
    }

    /** What HR wrote on registrations: Davi's was not approved, with a note, his tie with a team was evaluated, and he is being observed. */
    private function registrationsWithSecrets(): void
    {
        $davi = $this->waiting('Davi Teste', '123123123', ['teams' => 'Fui da Equipe Inventada.']);
        $this->registrations['Davi'] = $davi;
        $relation = $this->record($this->rh, $davi)->body['relation']['id'];
        $this->press('registration/evaluate-relation', ['id' => $davi, 'relation' => $relation, 'seen' => null, 'result' => 'nao_elegivel', 'reason' => 'SEGREDO-DO-VINCULO']);
        $this->press('registration/refuse', ['id' => $davi, 'seen' => $this->seen($this->rh, $davi), 'message' => 'Obrigado por se inscrever.', 'note' => 'SEGREDO-DA-ANOTACAO']);
        $this->s->ficha->mudarSituacao($this->personOf($davi), self::PROGRAM, 'observacao', '2099-01-05', 'SEGREDO-DA-SITUACAO', $this->rh->user?->getUserId());
        // Another record with the same name is a pair to look at, and that is HR's too.
        $this->pessoa('Davi Teste');
    }

    // ---- Reading everything ------------------------------------------------

    /**
     * Everything the reader may open, with real numbers in it.
     *
     * @return array<string, list<string|array<string, mixed>>> "GET /round" => what comes after ?prog=, or the body of a POST. Several, when there are several people
     */
    private function readings(): array
    {
        $round = "&round={$this->rodada}";
        $list = ['round' => $this->rodada, 'filters' => (object) [], 'page' => 1];
        $run = $this->s->selecoes->daRodada($this->rodada, $this->rh->user)[0]['selecao_id'];
        $each = static fn(string $before, array $ids): array => array_map(static fn(int $id): string => $before . $id, array_values($ids));
        return [
            'GET /programs' => [''],
            'POST /registrations' => [['filters' => (object) ['state' => ''], 'page' => 1]],
            'GET /registration' => $each('&id=', $this->registrations),
            'GET /events' => [''],
            'GET /event' => ["&event={$this->campanha}"],
            'GET /event/totals' => ["&event={$this->campanha}"],
            'POST /event/signups' => [['event' => $this->campanha, 'filters' => (object) [], 'page' => 1]],
            'GET /rounds' => [''],
            'GET /round' => [$round],
            'GET /round/demand' => [$round],
            'GET /round/demand/event' => [$round],
            'GET /round/demand/changes' => ["$round&line={$this->line}"],
            'GET /round/leaders' => [$round],
            'GET /round/selection' => [$round],
            'GET /round/selection/overview' => [$round],
            'POST /round/selection/people' => [['selection' => $run] + $list],
            'GET /round/publication' => [$round],
            'GET /round/waitlist' => [$round],
            'POST /round/waitlist/people' => $this->open === null ? [] : [['line' => $this->open] + $list],
            'POST /round/people' => [$list],
            'GET /round/people/changes' => $each("$round&person=", $this->people),
            'GET /round/items' => [$round],
            'GET /round/items/totals' => ["$round&item={$this->item('alimentacao')}"],
            'POST /round/items/people' => [$list],
            'GET /round/items/person' => $each("$round&person=", $this->people),
            'GET /round/allocation' => [$round],
            'GET /round/allocation/map' => [$round],
            'GET /round/person' => $each("$round&person=", $this->people),
            // Nobody has a place before the result is out.
            'GET /attendance/day' => $this->open === null ? [] : ["$round&day=" . self::FRI],
        ];
    }

    /** @return string everything this person gets from readings(), in one text */
    private function everythingRead(Caller $who): string
    {
        $text = '';
        foreach ($this->readings() as $endpoint => $requests) {
            [$method, $path] = explode(' ', $endpoint);
            // These two are not about a program: the address has no "prog".
            $start = $path === '/programs' ? '' : ($path === '/attendance/day' ? '?' : '?prog=' . self::PROGRAM);
            foreach ($requests as $request) {
                $answer = $this->ask($method, $who, "manage/volunteers$path$start" . (is_string($request) ? ltrim($request, $start === '?' ? '&' : '') : ''), is_string($request) ? null : $request);
                $this->assertSame(200, $answer->status, "$endpoint: " . json_encode($answer->body, JSON_UNESCAPED_UNICODE));
                $text .= "\n$endpoint " . json_encode($answer->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        return $text;
    }

    /**
     * One number for each table. It is another one as soon as any row is.
     *
     * Not of the two tables where the services that are always running write,
     * every few seconds, that they are alive: nobody's request does that.
     *
     * @return array<string, string> table => its number
     */
    private function database(): array
    {
        $tables = array_column($this->banco->linhas("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME NOT IN ('push_processo', 'voluntario_email_servico')"), 't');
        return array_column($this->banco->linhas('CHECKSUM TABLE ' . implode(', ', array_map(static fn(string $t): string => "`$t`", $tables))), 'Checksum', 'Table');
    }

    /** @return string[] "GET /round": every endpoint of HR's pages that exists */
    private static function endpoints(): array
    {
        $ofHr = array_filter(Endpoints::all(), static fn($endpoint): bool => str_starts_with($endpoint->path, RegistrationEndpoints::PATH . '/'));
        return array_values(array_map(static fn($endpoint): string => "$endpoint->method " . substr($endpoint->path, strlen(RegistrationEndpoints::PATH)), $ofHr));
    }

    // ---- The tests ---------------------------------------------------------

    /**
     * A NEW ENDPOINT MADE THIS FAIL? Decide whether SAE's staff may see what it
     * answers, and write it in READS or in REFUSES, above. When in doubt, it is
     * REFUSES. In READS, it also needs a request in readings().
     */
    public function testEveryEndpointIsClassified(): void
    {
        $classified = [...self::READS, ...self::EMPTY, ...self::REFUSES];
        $this->assertSame([], array_values(array_diff(self::endpoints(), $classified)), 'These are new. Does the reader see them, or not?');
        $this->assertSame([], array_values(array_diff($classified, self::endpoints())), 'These no longer exist');
        $this->assertSame($classified, array_values(array_unique($classified)), 'Each one is in one list only');
    }

    /** With a complete and correct request, so that nothing but the permission can refuse it. Not one row changes. */
    public function testWhatIsRefused(): void
    {
        $this->selected();
        $this->published();
        $requests = $this->requests($this->registrations['Ana'], $this->campanha, 1, $this->rodada) + [
            '/kitchen/list' => "&round={$this->rodada}", '/kitchen/people' => ['round' => $this->rodada, 'only_unnamed' => false, 'page' => 1, 'purpose' => 'Teste'], '/kitchen/name' => ['round' => $this->rodada, 'form' => 1, 'question' => 1, 'names' => []],
            '/attendance/mark' => ['round' => $this->rodada, 'day' => self::FRI, 'marks' => [['person' => $this->people['Ana'], 'activity' => $this->activity('projeto'), 'mark' => 'came', 'seen' => null]]],
        ];
        $before = $this->database();
        foreach (self::REFUSES as $endpoint) {
            [$method, $path] = explode(' ', $endpoint);
            $request = $requests[$endpoint] ?? $requests[$path] ?? $this->fail("$endpoint needs a request in HrRequests");
            $isKitchen = str_starts_with($path, '/kitchen') || $path === '/attendance/mark';
            $query = is_string($request) ? $request : '';
            $answer = $this->ask($method, $this->reader, "manage/volunteers$path" . ($isKitchen ? ($query === '' ? '' : '?' . ltrim($query, '&')) : '?prog=' . self::PROGRAM . $query), is_string($request) ? null : $request);
            $this->assertSame([403, 'forbidden'], [$answer->status, $answer->body['code'] ?? null], "$endpoint: " . json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame($before, $this->database());
    }

    /** Everything in READS opens, and nothing is written by it: not even who looked. */
    public function testWhatIsReadChangesNothing(): void
    {
        $this->selected();
        $this->registrationsWithSecrets();
        $this->published();
        $this->assertSame(self::READS, array_keys($this->readings()), 'every one is called, in this order');
        $before = $this->database();
        $this->everythingRead($this->reader);
        $this->assertSame($before, $this->database());
        foreach (self::EMPTY as $endpoint) {
            $this->assertSame(['rounds' => []], $this->get($this->reader, 'manage/volunteers' . substr($endpoint, strlen('GET ')))->body, "$endpoint: they lead nothing, and have no kitchen");
        }
    }

    /**
     * The search. Before the result is out, because the selection says the most
     * then, and after it.
     */
    public function testNothingThatIsOnlyForHrIsSent(): void
    {
        $this->selected();
        $this->registrationsWithSecrets();
        $this->nothingLeaks(['SEGREDO-DA-PRIORIDADE', 'SEGREDO-DA-DEMANDA', 'SEGREDO-DA-DECISAO', 'SEGREDO-DO-VINCULO', 'SEGREDO-DA-ANOTACAO']);
        $this->published();
        $this->nothingLeaks(['SEGREDO-DA-RECUSA', 'SEGREDO-DA-CHAMADA', self::DOCUMENT, substr(self::cpf('123123123'), -2)]);
    }

    /** @param string[] $hrReads what the same search must find for HR, or it looks at nothing */
    private function nothingLeaks(array $hrReads): void
    {
        $ofHr = $this->everythingRead($this->rh);
        $theirs = $this->everythingRead($this->reader);
        foreach ($hrReads as $secret) {
            $this->assertStringContainsString($secret, $ofHr, 'HR reads it, so the search does look there');
        }
        foreach (['SEGREDO', 'chat.whatsapp', self::DOCUMENT, self::cpf('123123123')] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $theirs);
        }
        // Not even that there is a CPF, a request of a head judge, or somebody with the same name.
        $this->assertDoesNotMatchRegularExpression('/pedidos? d[eo]s? chefe/iu', $theirs);
        $this->assertDoesNotMatchRegularExpression('/"cpf(_masked)?":(?!null)/', $theirs);
        $this->assertDoesNotMatchRegularExpression('/no_cpf|cpf_in_conflict|"duplicates"(?!:null)/', $theirs);
        $this->assertStringNotContainsString('"has_reason":true', $theirs);
        // What they are there for.
        foreach (['Ana Teste', 'Davi Teste', '(11) 91111-1111', 'ana@exemplo.invalid'] as $seen) {
            $this->assertStringContainsString($seen, $theirs);
        }
    }

    /** What people eat is nowhere in what they read, the totals included. How many answered is. */
    public function testWhatPeopleEatIsNotSent(): void
    {
        $this->selected();
        $this->published();
        $item = 'signup/item?event=' . self::EVENT . '&part=presencial&item=alimentacao';
        $form = $this->get($this->callers['Ana'], $item)->body['form'];
        $this->assertSame(200, $this->post($this->callers['Ana'], $item, ['version_id' => $form['version_id'], 'answers' => ['restricao' => ['valor' => ['vegana'], 'consentimento' => true]], 'keep' => false])->status);
        $this->assertStringNotContainsStringIgnoringCase('vegan', $this->everythingRead($this->reader));
        $this->assertSame(1, $this->get($this->reader, "manage/volunteers/round/items/totals?prog=ZZEXEMPLO&round={$this->rodada}&item={$this->item('alimentacao')}")->body['answered']);
    }

    /**
     * Who leads each activity, and how to reach them. Ana leads Projeto, and got
     * no access yet: that is for HR to solve, and the reader is not told.
     */
    public function testWhoLeads(): void
    {
        $this->approved('Ana');
        $this->banco->inserir('voluntario_atividade_lider', ['atividade_id' => $this->activity('projeto'), 'pessoa_id' => $this->personOf($this->registrations['Ana']), 'criado_em' => '2099-01-10 10:00:00']);
        $page = fn(Caller $who): array => $this->get($who, "manage/volunteers/round/leaders?prog=ZZEXEMPLO&round={$this->rodada}")->body;
        $leaders = static fn(array $page): array => array_filter(array_column($page['activities'], 'leaders', 'name'));
        $ana = ['person' => $this->personOf($this->registrations['Ana']), 'name' => 'Ana Teste', 'phone' => '(11) 91111-1111', 'email' => 'ana@exemplo.invalid'];
        $this->assertSame([false, ['Projeto' => [$ana + ['problem' => null]]]], [$page($this->reader)['may_change'], $leaders($page($this->reader))]);
        $this->assertSame([true, ['Projeto' => [$ana + ['problem' => 'no_role']]]], [$page($this->rh)['may_change'], $leaders($page($this->rh))]);
    }

    /**
     * From the approval to the publication, the lists already say "Selecionado"
     * beside the person's phone, and the person knows nothing. The page warns
     * about it, and "is_unpublished" is how it knows. Before, and after, there is nothing to warn about.
     */
    public function testAResultNobodyWasToldAbout(): void
    {
        $this->selected();
        /** @return array<string, array{string, bool}> first name => state, and whether it is unpublished, in one of the three places */
        $round = fn(): array => array_column(array_map(static fn(array $p): array => [strtok($p['name'], ' '), [$p['state'], $p['is_unpublished']]], $this->manage($this->reader, 'round/people', ['round' => $this->rodada, 'filters' => (object) [], 'page' => 1])->body['items']), 1, 0);
        $signups = fn(): array => array_column(array_map(static fn(array $p): array => [strtok($p['name'], ' '), [$p['rounds'][0]['state'], $p['rounds'][0]['is_unpublished']]], $this->manage($this->reader, 'event/signups', ['event' => $this->campanha, 'filters' => (object) [], 'page' => 1])->body['items']), 1, 0);
        $record = fn(string $name): array => array_map(static fn(array $p): array => [$p['state'], $p['is_unpublished']], $this->record($this->reader, $this->registrations[$name])->body['signups'][0]['parts'])[0];
        $everywhere = function (array $ana, array $bia) use ($round, $signups, $record): void {
            foreach ([$round(), $signups()] as $list) {
                $this->assertSame([$ana, $bia], [$list['Ana'], $list['Bia']]);
            }
            $this->assertSame([$ana, $bia], [$record('Ana'), $record('Bia')]);
        };
        $everywhere(['inscrito', false], ['inscrito', false]);
        $run = $this->s->selecoes->daRodada($this->rodada, $this->rh->user)[0]['selecao_id'];
        $this->s->selecoes->aprovar($run, $this->rh->user, $this->s->selecoes->ler($run, $this->rh->user)['impressao']);
        $everywhere(['selecionado', true], ['lista_de_espera', true]);
        $this->publicar();
        $everywhere(['selecionado', false], ['lista_de_espera', false]);
    }

    /** The filter and the order of the list must not say it either: "show me who has no CPF" would. */
    public function testTheListCannotBeAskedAboutTheCpf(): void
    {
        $this->waiting('Ana Teste');
        $this->waiting('Bia Teste', '321321321');
        $this->assertRefused(422, 'invalid_fields', $this->manage($this->reader, 'registrations', ['filters' => ['cpf' => 'informado'], 'page' => 1]));
        $this->assertCount(2, $this->listed($this->rh, ['cpf' => 'informado']));
        $this->assertCount(2, $this->listed($this->reader));
        // Sorted by "Para conferir", somebody whose only problem is the CPF is not put before the others.
        $this->newcomerWithoutCpf('Caio Teste');
        $sorted = $this->manage($this->reader, 'registrations', ['filters' => (object) [], 'page' => 1, 'sort' => '-check'])->body['items'];
        $this->assertSame([[], [], []], array_column($sorted, 'to_check'));
        $this->assertSame(['Ana Teste', 'Bia Teste', 'Caio Teste'], array_column($sorted, 'name'), 'nothing to check on any: the usual order');
    }

    private function newcomerWithoutCpf(string $name): void
    {
        $this->assertSame(200, $this->askToVolunteer($this->newcomer($name))->status);
    }

    /** The page decides by this what to draw. HR may prepare, the reader may not. */
    public function testWhichPrograms(): void
    {
        $of = fn(Caller $who): array => array_map(static fn(array $p): array => [$p['id'], $p['may_prepare'], $p['may_approve'], $p['may_read_cpf'], $p['may_read_sensitive']], $this->get($who, 'manage/volunteers/programs')->body['programs']);
        $this->assertSame([[self::PROGRAM, false, false, false, false]], $of($this->reader));
        $this->assertSame([[self::PROGRAM, true, true, false, false]], $of($this->rh));
    }

    /** Their role is on one program. In another they are a stranger, and hear what they would hear about something that does not exist. */
    public function testOnlyInTheirProgram(): void
    {
        $ana = $this->waiting('Ana Teste');
        $elsewhere = $this->with('volunteer_reader', 'AERO', 'de-fora');
        $refused = $this->record($elsewhere, $ana);
        $this->assertRefused(403, 'forbidden', $refused);
        $this->assertRefused(403, 'forbidden', $this->record($elsewhere, $ana, 'AERO'));
        $this->assertSame($refused->body, $this->record($elsewhere, 999999999)->body);
        $this->assertRefused(403, 'forbidden', $this->get($elsewhere, "manage/volunteers/round/allocation?prog=ZZEXEMPLO&round={$this->rodada}"));
        $this->assertRefused(403, 'forbidden', $this->get($elsewhere, "manage/volunteers/attendance/day?round={$this->rodada}"));
    }

    /** They see the photo beside the name. The reader of another program gets what a wrong address gets. */
    public function testTheySeePhotos(): void
    {
        $this->carregar(['programa' => self::PROGRAM, 'cadastro' => ['privacidade' => 'privacidade', 'foto' => 'opcional']]);
        $ana = $this->newcomer('Ana Teste');
        $privacy = $this->get($ana, 'registration')->body['privacy']['id'];
        $this->assertSame(200, $this->ask('PUT', $ana, 'profile/photo', ['photo' => base64_encode(FotoTeste::lisa(300, 300, 'png', [255, 0, 0])), 'privacy_id' => $privacy])->status);
        $this->assertSame(200, $this->askToVolunteer($ana)->status);
        [$item] = $this->listed($this->reader);
        $this->assertNotNull($item['photo']);
        $this->assertNotNull($this->get($this->reader, "photo?code={$item['photo']}&size=small")->content);
        $this->assertRefused(404, 'not_found', $this->get($this->with('volunteer_reader', 'AERO', 'de-fora'), "photo?code={$item['photo']}&size=small"));
    }

    /**
     * One person of SAE's staff also leads Projeto. On HR's pages they see
     * every activity, and may mark who came only in theirs. The page of who
     * leads asks with "mine=1", and has only theirs.
     */
    public function testAReaderWhoLeadsAnActivity(): void
    {
        $this->selected();
        $this->published();
        $user = $this->usuarioCom('consulta', 'activity_leader', ScopeNode::atividade($this->activity('projeto')));
        $both = new Caller($this->reader->forumUserId, 'consulta', $user);
        $this->clock->moveTo(self::FRI . ' 15:00:00');
        $day = "manage/volunteers/attendance/day?round={$this->rodada}";
        $marks = fn(string $more = ''): array => array_column($this->get($both, $day . $more)->body['activities'], 'may_mark', 'name');
        $this->assertEquals(['Projeto' => true, 'Final' => false], $marks());
        $this->assertSame(['Projeto' => true], $marks('&mine=1'));
        // Who only reads has no page of their own.
        $this->assertRefused(403, 'forbidden', $this->get($this->with('volunteer_reader', name: 'outra'), "$day&mine=1"));
        // They change the lines of their activity, and the notes of the others stay HR's.
        $lines = array_column($this->get($both, "manage/volunteers/round/demand?prog=ZZEXEMPLO&round={$this->rodada}")->body['lines'], null, 'id');
        $this->assertSame([true, 'SEGREDO-DA-DEMANDA'], [$lines[$this->line]['may_change'], $lines[$this->line]['note']]);
        unset($lines[$this->line]);
        $this->assertSame([[false, null, '']], array_values(array_unique(array_map(static fn(array $l): array => [$l['may_change'], $l['note'], $l['mark']], $lines), SORT_REGULAR)));
    }

    /** Another role may add what it is for, and nothing more. This one reads CPFs, with a purpose, and it is written down. */
    public function testAReaderWhoMayReadCpfs(): void
    {
        $ana = $this->waiting('Ana Teste');
        $this->assertSame([null, null], [$this->record($this->reader, $ana)->body['cpf'], $this->record($this->reader, $ana)->body['cpf_masked']]);
        $both = $this->with('volunteer_cpf_reader', name: 'consulta');
        $record = $this->record($both, $ana)->body;
        $this->assertSame('informado', $record['cpf']);
        $this->assertNotNull($record['cpf_masked']);
        $this->assertNull($record['duplicates'], 'the rest of what is HR\'s stays HR\'s');
        $this->assertSame(self::cpf('123123123'), $this->manage($both, 'registration/read-cpf', ['id' => $ana, 'purpose' => 'Emitir o certificado'])->body['cpf']);
        $this->assertSame(1, $this->quantas('pessoa_acesso_restrito'));
    }
}
