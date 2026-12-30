<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Auth\Csrf;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;

/**
 * Who may POST to the addresses of the judges' site that pages and phones
 * use behind the scenes, through the REAL web server.
 *
 * Nobody opens these seven in the browser: a script sends them something, and
 * they save it. So a mistake in one of them would not be noticed by looking
 * at the site. Here each gets the request it expects, about the made-up event
 * 00NE, from:
 *
 *   - somebody who is not logged in;
 *   - somebody logged in who has no role;
 *   - a judge of another prova of the same event;
 *   - somebody who manages the event's queues, and nothing else;
 *   - an administrator of the site, but with a wrong token.
 *
 * Every one of them is tried with no token, an empty one and an invented one.
 * Those who are logged in without the right role are also tried with the token
 * that is really theirs, so that it is the role that refuses them.
 *
 * EXPECTED: all are refused, and every row about the event is the same as
 * before. At the end the right person sends the same request and is answered:
 * otherwise a request with a mistake in it would pass for a refusal.
 *
 * Needs the dev stack running: run with BAJA_TEST_DB=1 (see DbTestCase).
 */
final class HttpWhoMayPostTest extends ReviewDbTestCase
{
    use HttpBrowser;

    private const OTHER_PROVA = 'ZZO';
    private const TIMER = 1;

    private const NO_ROLE = self::USER_PREFIX . 'semfunc';
    private const OTHER_JUDGE = self::USER_PREFIX . 'outrojz';
    private const QUEUES = self::USER_PREFIX . 'filas';
    private const ADMIN = self::USER_PREFIX . 'admin';

    private const INVENTED = 'an-invented-token';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::OTHER_PROVA, 'END'] as $prova) {
            $this->executeSql(
                'INSERT INTO prova (evento_id, prova_id, nome, status, params) SELECT evento_id, ?, ?, 0, params FROM prova WHERE evento_id = ? AND prova_id = ?',
                [$prova, 'Prova ' . $prova, self::EVENTO_ID, self::PROVA_ID]
            );
        }
        $this->executeSql(
            'INSERT INTO timer (evento_id, timer_id, config, access_key, view_key) VALUES (?, ?, ?, ?, ?)',
            [self::EVENTO_ID, self::TIMER, '{"nome": "Teste", "etapas": [{"nome": "Uma", "tempo": 60}]}', 'ZZNET1', 'ZZNEV1']
        );
        $this->createUser(self::NO_ROLE, ['index']);
        $this->createUser(self::OTHER_JUDGE, ['index', self::EVENTO_ID . '_' . self::OTHER_PROVA]);
        $this->createUser(self::QUEUES, ['index']);
        $this->executeSql(
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
             SELECT u.user_id, r.role_id, 'evento', ?, NOW() FROM user u JOIN role r ON r.code = 'queue_manager' WHERE u.username = ?",
            [self::EVENTO_ID, self::QUEUES]
        );
        $this->createUser(self::ADMIN, ['index', 'admin']);
    }

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return [
            'a phone asks for its upload token' => ['contagem_dispositivo.php'],
            'a phone uploads what was counted' => ['contagem_sync.php'],
            'a decision of the lap counting' => ['contagem_decidir.php'],
            'a button of a timer' => ['timer_action.php'],
            'a sound for the timers' => ['timer_tts.php'],
            'the Enduro spreadsheet' => ['remote.php'],
            'a score' => ['save_entry.php'],
        ];
    }

    #[DataProvider('addresses')]
    public function testOnlyWhoMayIsAnswered(string $page): void
    {
        $before = $this->everythingAboutTheEvent();

        foreach ([null, self::NO_ROLE, self::OTHER_JUDGE, self::QUEUES, self::ADMIN] as $who) {
            $tokens = ['no token' => null, 'an empty token' => '', 'an invented token' => self::INVENTED];
            if ($who !== null && $who !== self::ADMIN) {
                $tokens['their own token'] = $this->tokenOf($page, $who);
            }
            // This one asks for no form token: its answer is a token, which
            // only a page of the site can read.
            if ($who === self::ADMIN && $page === 'contagem_dispositivo.php') {
                continue;
            }
            foreach ($tokens as $which => $token) {
                $answer = $this->send($page, $who, $token);
                $case = "$page, " . ($who ?? 'nobody') . ", $which";
                if ($answer['status'] === 302) {
                    $this->assertStringContainsString('login.php', $answer['location'], $case);
                } elseif ($answer['status'] === 200) {
                    // The judges' pages refuse with a page that says so.
                    $this->assertSame('Você não tem acesso a essa página', trim(strip_tags($answer['body'])), $case);
                } else {
                    $this->assertContains($answer['status'], [401, 403], "$case: {$answer['body']}");
                }
                $this->assertSame($before, $this->everythingAboutTheEvent(), $case);
            }
        }

        if ($page === 'remote.php' && (string) getenv('REMOTE_KEY') === '') {
            return; // This server has no key, so nobody may (HttpRemoteKeyTest).
        }
        $right = $this->send($page, self::ADMIN, $this->rightTokenOf($page));
        $this->assertSame($this->answerToTheRightOne($page), [$right['status'], $right['location']], $right['body']);
    }

    /** What the address answers to who may: [status, where it sends the browser]. */
    private function answerToTheRightOne(string $page): array
    {
        return match ($page) {
            'save_entry.php' => [302, 'dashboard.php?p=' . self::PROVA_ID],
            // An empty text: understood, and nothing to make a sound of.
            'timer_tts.php' => [400, ''],
            // A decision that names no pass: understood, and refused as such.
            'contagem_decidir.php' => [400, ''],
            default => [200, ''],
        };
    }

    private function rightTokenOf(string $page): string
    {
        return match ($page) {
            'contagem_sync.php' => $this->issueToken($this->fontes[0]),
            'remote.php' => (string) getenv('REMOTE_KEY'),
            default => $this->tokenOf($page, self::ADMIN),
        };
    }

    /** The token a page of the site would have for this person: it is worked out from their session. */
    private function tokenOf(string $page, string $who): string
    {
        $before = $_COOKIE;
        $_COOKIE = $this->sessionOf($who);
        try {
            return $page === 'contagem_decidir.php'
                ? Csrf::token('contagem_' . $this->prova->getFullCode())
                : Csrf::token();
        } finally {
            $_COOKIE = $before;
        }
    }

    /** The request the address expects, from this person, with this token. */
    private function send(string $page, ?string $who, ?string $token): array
    {
        $prova = self::PROVA_ID;
        $json = ['Content-Type: application/json'];
        $form = ['Content-Type: application/x-www-form-urlencoded'];
        $inHeader = $token === null ? [] : ['X-CSRF-Token: ' . $token];

        [$query, $headers, $body] = match ($page) {
            'contagem_dispositivo.php' => ["?p=$prova&f=" . $this->fontes[0]->getFonteId(), [...$form, ...$inHeader], ''],
            // Nothing to store: only the device's "I am here".
            'contagem_sync.php' => ['', [...$json, ...($token === null ? [] : ['Authorization: Bearer ' . $token])],
                json_encode(['entries' => [], 'now_ms' => null, 'queue_empty' => false])],
            'contagem_decidir.php' => ["?p=$prova", [...$json, ...($token === null ? [] : ['X-Contagem-Csrf: ' . $token])],
                json_encode(['decisao' => ['tipo' => 'anular'], 'passagem_ids' => [], 'assinatura' => '', 'ultima_decisao_id' => 0])],
            'timer_action.php' => ['?id=' . self::TIMER, [...$json, ...$inHeader],
                json_encode(['acoes' => [['acao' => 'iniciar', 'id' => 'teste1', 'at' => time() * 1000,
                    'state' => ['status' => 'running', 'step' => 0, 'started_at' => time() * 1000, 'remaining_ms' => 60000]]]])],
            'timer_tts.php' => ['', [...$form, ...$inHeader], 'texto='],
            // Neither cars nor a time: even with the right key it changes nothing.
            'remote.php' => ['', $json, json_encode($token === null ? new \stdClass() : ['key' => $token])],
            'save_entry.php' => ['', $form, http_build_query(
                ['p' => $prova, 't' => self::CAR_A, 'delete' => 'Limpar campos manuais'] + ($token === null ? [] : [Csrf::FIELD => $token])
            )],
        };
        return $this->request('POST', '/' . self::EVENTO_ID . "/$page$query", $who === null ? [] : $this->sessionOf($who), (string) $body, self::JUIZ_SITE, $headers);
    }

    /** Every row of every table that says which event it is about, and the lap counting's others. */
    private function everythingAboutTheEvent(): string
    {
        $con = Propel::getWriteConnection('resultados');
        $tables = $con->query(
            "SELECT t.table_name, MAX(c.column_name = 'evento_id')
               FROM information_schema.tables t JOIN information_schema.columns c USING (table_schema, table_name)
              WHERE t.table_schema = DATABASE() AND t.table_type = 'BASE TABLE'
                AND (c.column_name = 'evento_id' OR t.table_name LIKE 'contagem%') GROUP BY t.table_name"
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertGreaterThan(10, count($tables));
        $rows = [];
        foreach ($tables as $table => $hasEvent) {
            $where = $hasEvent ? ' WHERE evento_id = ' . $con->quote(self::EVENTO_ID) : '';
            $rows[$table] = $con->query("SELECT * FROM `$table`$where")->fetchAll(\PDO::FETCH_ASSOC);
        }
        return (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
