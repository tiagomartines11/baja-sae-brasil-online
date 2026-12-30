<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Hr\HrArea;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\ContaForum;
use Baja\Pessoa\ContasForum;
use Baja\Rbac\Authorization;
use Baja\Tests\Support\AppContract;
use Baja\Tests\Voluntario\Db\InscricaoDbTestCase;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Servicos;

/**
 * Base of the tests of the volunteers' endpoints (BAJAAPP-120).
 *
 * WHAT IS REAL AND WHAT IS NOT
 *
 * The database, the rules and the endpoints are the real ones. The event is
 * the made-up "Nacional 2099" of InscricaoDbTestCase, and the clock is
 * stopped on 10 January 2099, with sign-up open. The forum is a list of
 * made-up accounts, below, so a test can say who is logged in in one line.
 * The whole path through the real forum is in
 * baja-web/tests/browser/voluntarios-*.spec.ts.
 *
 * Every answer is also compared with the contract, docs/app-api.yaml.
 */
abstract class VolunteerApiTestCase extends InscricaoDbTestCase
{
    protected const EVENT = 'exemplo-2099';

    /** @var array<int, ContaForum> the made-up forum */
    private array $accounts = [];
    /** @var array<string, mixed> */
    private array $cookies;

    protected function setUp(): void
    {
        $this->cookies = $_COOKIE;
        parent::setUp();
        foreach (['PHPBB_COOKIE_PREFIX' => 'fake', 'BAJA_DOMAIN' => 'baja.local', 'LISTEN_MODE' => 'listen-http', 'LOG_STDOUT' => 'false'] as $name => $value) {
            $this->ambiente($name, $value);
        }
        $_COOKIE = ['fake_sid' => md5('made-up-session-id')];
    }

    protected function tearDown(): void
    {
        VolunteerArea::useForTests(null);
        HrArea::useForTests(null);
        parent::tearDown();
        $_COOKIE = $this->cookies;
    }

    /**
     * Somebody with a forum account, logged in. Nobody here knows them yet.
     *
     * @param bool $confirmed whether the forum made them confirm the address
     */
    protected function account(string $username, ?string $email = null, bool $confirmed = true): Caller
    {
        $id = 910000 + count($this->accounts);
        $this->accounts[$id] = self::conta($id, $username, $confirmed, $email);
        return new Caller($id, $username, null);
    }

    /** The same, already through "É minha primeira vez". */
    protected function newcomer(string $fullName): Caller
    {
        $caller = $this->account(mb_strtolower(explode(' ', $fullName)[0]));
        $this->post($caller, 'start', ['name' => $fullName]);
        return $caller;
    }

    /**
     * The same, who asked to be a volunteer, and said that they were never at
     * an event: nothing is missing to sign up.
     *
     * @param array<string, mixed> $change as in askToVolunteer()
     */
    protected function registered(string $fullName, array $change = []): Caller
    {
        $caller = $this->newcomer($fullName);
        $this->assertSame(200, $this->askToVolunteer($caller, $change)->status);
        $this->assertSame(200, $this->neverTookPart($caller)->status);
        return $caller;
    }

    /** "Nunca participei". */
    protected function neverTookPart(Caller $caller): Answer
    {
        return $this->ask('PUT', $caller, 'profile/history/never', ['never' => true]);
    }

    /** The same, signed up for the event. */
    protected function signedUp(string $fullName): Caller
    {
        $caller = $this->registered($fullName);
        $this->assertSame(200, $this->sendForm($caller, 'signup?event=' . self::EVENT, self::respostas())->status);
        return $caller;
    }

    /** What HR and the selection do inside, before anything is published. */
    protected function decideInside(Caller $caller, EstadoCandidatura ...$steps): int
    {
        $candidacy = $this->candidatura((int) $this->s->pessoas->porConta($caller->forumUserId));
        foreach ($steps as $step) {
            // Only a person of HR refuses somebody.
            [$origin, $author] = $step === EstadoCandidatura::RECUSADO ? ['rh', $this->user('rh')] : ['selecao', null];
            $this->s->candidaturas->mudar($candidacy, $step, $origin, 'Motivo interno que ninguém pode ler', $author);
        }
        return $candidacy;
    }

    // ---- Calling -----------------------------------------------------------

    protected function get(?Caller $caller, string $address = ''): Answer
    {
        return $this->ask('GET', $caller, $address, null);
    }

    /** @param array<string, mixed> $body */
    protected function post(?Caller $caller, string $address, array $body = []): Answer
    {
        return $this->ask('POST', $caller, $address, $body);
    }

    /**
     * Saves a draft, starting from the last save as the page does. $revision
     * says another one, as an old screen would.
     *
     * @param array<string, mixed> $answers
     */
    protected function saveDraft(Caller $caller, string $form, array $answers, ?int $revision = null): Answer
    {
        $revision ??= $this->get($caller, $form)->body['saved']['revision'] ?? null;
        [$path, $query] = explode('?', $form, 2) + [1 => ''];
        return $this->ask('PUT', $caller, "$path/draft" . ($query === '' ? '' : "?$query"), ['answers' => $answers === [] ? new \stdClass() : $answers, 'revision' => $revision]);
    }

    /**
     * Opens the form, as the page does, and sends it.
     *
     * @param array<string, mixed> $answers
     * @param string|false|null $teams null: "Continua igual"; the others: teams()
     */
    protected function sendForm(Caller $caller, string $form, array $answers, string|false|null $teams = null): Answer
    {
        $screen = $this->get($caller, $form)->body;
        return $this->post($caller, $form, ['version_id' => $screen['form']['version_id'], 'privacy_id' => $screen['privacy']['id'], 'answers' => $answers, 'teams' => $teams === null ? null : self::teams($teams), 'rules_id' => $screen['rules']['id'] ?? null]);
    }

    /** The question about teams: false is a "Não", and a text is a "Sim" with it. @return array<string, mixed> */
    protected static function teams(string|false $answer): array
    {
        return $answer === false ? ['has_tie' => false] : ['has_tie' => true, 'text' => $answer];
    }

    /**
     * Asks to be a volunteer as the page does: opens it, fills the cards and
     * sends them. Whoever has no CPF yet says so, and only the tests about
     * CPFs have one. $change replaces answers; null leaves one out.
     *
     * @param array{name?: string, cpf?: string, phone?: ?string, teams?: string|false|null, year?: ?int, finished?: bool, motivation?: string} $change
     */
    protected function askToVolunteer(Caller $caller, array $change = []): Answer
    {
        $screen = $this->get($caller, 'registration')->body;
        $cards = array_column($screen['cards'], null, 'code');
        $a = $change + ['phone' => '11 91111-1111', 'teams' => false, 'year' => 2090, 'finished' => true];
        $onFile = $cards['identity']['data'];
        $noCpf = isset($a['cpf']) || $onFile['cpf'] !== null || $onFile['has_no_cpf'] ? [] : ['has_no_cpf' => true];
        $filled = [
            'contact' => $a['phone'] === null ? [] : ['phone' => $a['phone']],
            'identity' => array_intersect_key($a, ['name' => 0, 'cpf' => 0]) + $noCpf,
            'education' => $a['year'] === null ? [] : ['items' => [['level' => 'graduacao', 'course' => null, 'school' => 'Universidade Exemplo', 'finished' => $a['finished'], 'year' => $a['year']]]],
            'teams' => $a['teams'] === null ? [] : self::teams($a['teams']),
        ];
        $sent = [];
        foreach (array_filter($filled) as $code => $data) {
            $sent[$code] = ['version' => $cards[$code]['version'], 'data' => $data];
        }
        return $this->post($caller, 'registration', ['privacy_id' => $screen['privacy']['id'], 'cards' => (object) $sent, 'motivation' => $a['motivation'] ?? null, 'rules_id' => $screen['rules']['id'] ?? null]);
    }

    /** One card of the profile, as this person reads it now. @return array<string, mixed> */
    protected function card(Caller $caller, string $code): array
    {
        $answer = $this->get($caller, "profile/card?card=$code");
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /**
     * Saves one card, starting from what is on file now. $version says
     * another one, as an old screen would.
     *
     * @param array<string, mixed> $data only what changed
     */
    protected function saveCard(Caller $caller, string $code, array $data, ?string $version = null): Answer
    {
        $version ??= $this->card($caller, $code)['version'];
        $privacy = $this->get($caller, 'profile')->body['privacy']['id'];
        return $this->ask('PUT', $caller, "profile/card?card=$code", ['version' => $version, 'privacy_id' => $privacy, 'data' => (object) $data]);
    }

    /** @param array<string, mixed>|null $body */
    protected function ask(string $method, ?Caller $caller, string $address, ?array $body): Answer
    {
        // A new request remembers nothing of the one before.
        $forum = new class ($this->accounts) implements ContasForum {
            /** @param array<int, ContaForum> $accounts */
            public function __construct(private array $accounts)
            {
            }

            public function buscar(int $forumUserId): ?ContaForum
            {
                return $this->accounts[$forumUserId] ?? null;
            }
        };
        $services = new Servicos($this->banco, $this->clock, $forum);
        VolunteerArea::useForTests(new VolunteerArea($services, 'ZZEXEMPLO'));
        HrArea::useForTests(new HrArea($services, fn(string $username): ?int => array_column($this->accounts, 'id', 'usuario')[$username] ?? null));
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $uri = rtrim(preg_match('#^(profile|photo|session$|manage/)#', $address) === 1 ? "/api/app/$address" : "/api/app/volunteer/$address", '/');
        [$path, $query] = explode('?', $uri, 2) + [1 => ''];
        $dispatcher = new Dispatcher(Endpoints::all(), static fn(): ?Caller => $caller, new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]));
        $lastChange = (int) $this->banco->valor('SELECT COALESCE(MAX(registro_id), 0) FROM voluntario_registro');
        $answer = $dispatcher->respond([
            'REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'QUERY_STRING' => $query, 'HTTP_ORIGIN' => 'http://app.baja.local', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => SessionToken::current(),
        ], $body === null ? '' : (string) json_encode($body === [] ? new \stdClass() : $body));
        $this->assertEverybodyIsNamed($lastChange, "$method $path");
        if ($answer->content !== null) {
            AppContract::assertFile($method, $path, $answer->content->type);
            return $answer;
        }
        $json = (string) json_encode($answer->body);
        AppContract::assertAnswer($method, $path, $answer->status, $json);
        // As the page gets it: objects and lists included.
        return new Answer($answer->status, json_decode($json, true), $answer->headers);
    }

    /**
     * The record of every change says who made each one. An endpoint that does
     * not tell the service who is logged in leaves a row by "desconhecido",
     * and nobody would notice until the day somebody asks "who did this?".
     *
     * Only what the request itself wrote: a test may prepare things with no author.
     */
    private function assertEverybodyIsNamed(int $lastChange, string $request): void
    {
        $this->assertSame(
            [],
            $this->banco->linhas("SELECT acao, alvo FROM voluntario_registro WHERE registro_id > ? AND quem = 'desconhecido'", [$lastChange]),
            "$request changed something and did not say who: give the service the id of whoever is logged in."
        );
    }

    protected function assertRefused(int $status, string $code, Answer $answer): void
    {
        $this->assertSame([$status, $code], [$answer->status, $answer->body['code'] ?? null], (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
    }
}
