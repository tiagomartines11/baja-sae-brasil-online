<?php
declare(strict_types=1);

namespace Baja\Tests\Evento\Db;

use Baja\Evento\EventLocked;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Rbac\Db\RbacPageTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The judge area's old pages in an event that has ended (BAJAAPP-160,
 * Baja\Juiz\EndedEvent), through the real pages.
 *
 * As in EventLockTest, every change is tried twice on the same made-up event
 * 96BR: after its end, when the page answers 409 and every table of the event
 * stays as it was, and while it runs, when something changes. The second half
 * proves that the first one tried anything.
 */
final class EndedEventPagesTest extends RbacPageTestCase
{
    private const EVENT = '96BR';
    private const REMOTE_KEY = 'made-up-key';
    private const STEPS = '{"nome": "Timer", "etapas": [{"nome": "Um", "tempo": 60}]}';
    private const TABLES = ['evento', 'equipe', 'input', 'prova', 'resultado', 'premiacao', 'timer', 'tournament', 'recalculo'];

    private string|false $remoteKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->remoteKey = getenv('REMOTE_KEY');
        putenv('REMOTE_KEY=' . self::REMOTE_KEY);
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        foreach ([1, 2, 3, 4] as $car) {
            $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, equipe, escola, cidade, estado, presente) VALUES ('96BR', $car, 'Carro $car', 'Escola', 'Cidade', 'SP', 1)");
        }
        $backups = '{"-1": {"a": 1}, "antes": {"a": 1}}';
        $this->con->exec("UPDATE prova SET params = '{\"inputs\": []}', params_backup = '$backups' WHERE evento_id = '96BR' AND prova_id = 'ZZB'");
        // A bracket that was created, one that is frozen, and one that is not.
        foreach (['CHA' => '{"frozen": true, "classification": [1, 2, 3, 4]}', 'CON' => '{"frozen": true, "classification": [1, 2, 3, 4]}', 'LIV' => '{"frozen": false}'] as $id => $status) {
            $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96BR', '$id', 'Chave', '{\"type\": \"tournament\", \"inputs\": [], \"tournament\": {\"third_place_match\": false}, \"status\": $status}')");
        }
        $this->con->exec("INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, equipe2_id, winner) VALUES
            ('96BR', 'CHA', 125, 1, '1', '4', 1), ('96BR', 'CHA', 126, 1, '2', '3', NULL), ('96BR', 'CHA', 127, 0, 'win125', 'win126', NULL)");
        $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96BR', 'END', 'Enduro da planilha', '{\"inputs\": []}')");
        $this->con->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados) VALUES ('96BR', 'END', 1, '{\"VOLTAS\": 3}')");
        $this->con->exec("INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas, colunas_backup) VALUES ('96BR_G', '96BR', 'Geral', '[\"ZZB\"]', '[]', '$backups')");
        $this->con->exec("INSERT INTO premiacao (premiacao_id, evento_id, nome, status, categorias, categorias_backup) VALUES ('96BR_P', '96BR', 'Prêmios', 0, '[]', '$backups')");
        $this->con->exec("INSERT INTO timer (evento_id, timer_id, config, config_backup, access_key, view_key) VALUES ('96BR', 1, '" . self::STEPS . "', '$backups', 'zzkey1', 'zzkey2')");
    }

    protected function tearDown(): void
    {
        putenv($this->remoteKey === false ? 'REMOTE_KEY' : 'REMOTE_KEY=' . $this->remoteKey);
        parent::tearDown();
    }

    private function end(bool $ended = true): void
    {
        $this->con->exec('UPDATE evento SET finalizado = ' . (int) $ended . " WHERE evento_id = '96BR'");
    }

    /** @return array<string, list<array<string, mixed>>> everything of the event that these pages can change */
    private function everything(): array
    {
        $stored = [];
        foreach (self::TABLES as $table) {
            $stored[$table] = $this->con->query("SELECT * FROM $table WHERE evento_id = '96BR' ORDER BY 1, 2, 3")->fetchAll(\PDO::FETCH_ASSOC);
        }
        unset($stored['evento'][0]['finalizado']);
        return $stored;
    }

    /** @return array<string, array{string, array<string, string>, array<string, string>}> page, address, form */
    public static function changes(): array
    {
        $prova = ['nome' => 'Mudada', 'params' => '{"inputs": [], "a": 2}'];
        $resultado = ['nome' => 'Mudado', 'inputs' => 'ZZB', 'colunas' => '[{"nome": "A", "val": "1"}]'];
        $award = ['nome' => 'Mudada', 'categorias' => '[{"nome": "A"}]'];
        $timer = ['config' => '{"nome": "Outro", "etapas": [{"nome": "Dois", "tempo": 30}]}'];
        $keep = ['act' => '💾', 'novoNomeadoNome' => 'novo'];
        $forget = ['act' => '❌', 'nomeado' => 'antes'];
        return [
            'prova: created' => ['prova.php', ['nova' => 'true'], ['act' => 'Salvar', 'prova_id' => 'NEW'] + $prova],
            'prova: saved' => ['prova.php', ['id' => 'ZZB'], ['act' => 'Atualizar'] + $prova],
            'prova: points again' => ['prova.php', ['id' => 'ZZB'], ['act' => 'Refresh Pontos']],
            'prova: backup kept' => ['prova.php', ['id' => 'ZZB'], $keep + $prova],
            'prova: backup deleted' => ['prova.php', ['id' => 'ZZB'], $forget],
            'prova: deleted' => ['prova.php', ['id' => 'ZZB'], ['act' => 'Deletar Prova']],
            'resultado: created' => ['resultado.php', ['novo' => 'true'], ['act' => 'Salvar', 'resultado_id' => '96BR_N'] + $resultado],
            'resultado: saved' => ['resultado.php', ['id' => '96BR_G'], ['act' => 'Atualizar'] + $resultado],
            'resultado: backup kept' => ['resultado.php', ['id' => '96BR_G'], $keep + $resultado],
            'resultado: backup deleted' => ['resultado.php', ['id' => '96BR_G'], $forget],
            'resultado: deleted' => ['resultado.php', ['id' => '96BR_G'], ['act' => 'Deletar Resultado']],
            'award: created' => ['premiacao_admin.php', ['nova' => 'true'], ['act' => 'Salvar', 'premiacao_id' => '96BR_N'] + $award],
            'award: saved' => ['premiacao_admin.php', ['id' => '96BR_P'], ['act' => 'Atualizar'] + $award],
            'award: backup kept' => ['premiacao_admin.php', ['id' => '96BR_P'], $keep + $award],
            'award: backup deleted' => ['premiacao_admin.php', ['id' => '96BR_P'], $forget],
            'award: deleted' => ['premiacao_admin.php', ['id' => '96BR_P'], ['act' => 'Deletar Premiação']],
            'timer: created' => ['timer_admin.php', ['nova' => 'true'], ['act' => 'Salvar', 'timer_id' => '2'] + $timer],
            'timer: saved' => ['timer_admin.php', ['id' => '1'], ['act' => 'Atualizar'] + $timer],
            'timer: backup kept' => ['timer_admin.php', ['id' => '1'], $keep + $timer],
            'timer: backup deleted' => ['timer_admin.php', ['id' => '1'], $forget],
            'timer: new key' => ['timer_admin.php', ['id' => '1'], ['act' => 'Gerar Nova Chave']],
            'timer: new reading key' => ['timer_admin.php', ['id' => '1'], ['act' => 'Gerar Nova Chave de Leitura']],
            'timer: deleted' => ['timer_admin.php', ['id' => '1'], ['act' => 'Deletar Timer']],
            'list of provas: status' => ['admin_provas.php', [], ['act' => 'chstatus', 'prova' => 'ZZB']],
            'list of provas: spoilers' => ['admin_provas.php', [], ['act' => 'spoilers']],
            'list of resultados: status' => ['admin_resultados.php', [], ['act' => 'chstatus', 'prova' => 'ZZB']],
            'list of resultados: spoilers' => ['admin_resultados.php', [], ['act' => 'spoilers']],
            'bracket: frozen' => ['torneio.php', ['id' => 'LIV'], ['freeze' => '1', 'classification' => '1,2,3,4']],
            'bracket: not frozen any more' => ['torneio.php', ['id' => 'CON'], ['unfreeze' => '1']],
            'bracket: created' => ['torneio.php', ['id' => 'CON'], ['createbracket' => '1']],
            'bracket: deleted' => ['torneio.php', ['id' => 'CHA'], ['destroybracket' => '1']],
            'match: a winner' => ['tournament_entry.php', ['p' => 'CHA'], ['match' => '126', 'setwinner' => '2']],
            'match: undone' => ['tournament_entry.php', ['p' => 'CHA'], ['reset' => '125']],
        ];
    }

    /** @param array<string, string> $address @param array<string, string> $form */
    #[DataProvider('changes')]
    public function testNothingIsSaved(string $page, array $address, array $form): void
    {
        $this->end();
        $before = $this->everything();
        $refused = $this->submitAs('admin', self::EVENT, $page, $address, $form);
        $this->assertSame(409, $refused['status'], $refused['location']);
        $this->assertStringContainsString(EventLocked::MESSAGE, $refused['body']);
        $this->assertStringContainsString('Nada foi salvo.', $refused['body']);
        $this->assertSame($before, $this->everything());

        $this->end(false);
        $saved = $this->submitAs('admin', self::EVENT, $page, $address, $form);
        $this->assertSame(302, $saved['status'], substr(strip_tags($saved['body']), 0, 500));
        $this->assertNotEquals($before, $this->everything(), 'the same change, while the event runs');
    }

    /** @return array<string, array{string, array<string, string>, string}> page, address, something of it that is still there to read */
    public static function pages(): array
    {
        return [
            'prova' => ['prova.php', ['id' => 'ZZB'], 'antes'],
            'resultado' => ['resultado.php', ['id' => '96BR_G'], 'antes'],
            'award' => ['premiacao_admin.php', ['id' => '96BR_P'], 'antes'],
            'timer settings' => ['timer_admin.php', ['id' => '1'], 'zzkey1'],
            'provas' => ['admin_provas.php', [], 'ZZB'],
            'resultados' => ['admin_resultados.php', [], '96BR_G'],
            'awards' => ['admin_premiacoes.php', [], '96BR_P'],
            'timers' => ['admin_timers.php', [], 'timer_admin.php?id=1'],
            'bracket' => ['torneio.php', ['id' => 'CHA'], 'Chave'],
            'matches' => ['tournament_entry.php', ['p' => 'CHA'], 'Chave'],
            'scores of a car' => ['entry.php', ['p' => 'ZZB', 't' => '1'], 'Carro 1'],
        ];
    }

    /** @param array<string, string> $address */
    #[DataProvider('pages')]
    public function testThePageCanStillBeRead(string $page, array $address, string $shown): void
    {
        $hidden = '.cria-no-evento { display: none !important; }';
        $running = $this->openAs('admin', self::EVENT, $page, $address)['body'];
        $this->assertStringNotContainsString('id="evento-terminou"', $running);
        $this->assertStringNotContainsString($hidden, $running);

        $this->end();
        $ended = $this->openAs('admin', self::EVENT, $page, $address);
        $this->assertSame(200, $ended['status']);
        $this->assertSame(1, substr_count($ended['body'], EventLocked::MESSAGE), 'said once');
        $this->assertStringContainsString($hidden, $ended['body']);
        $this->assertStringContainsString($shown, $ended['body']);
    }

    // ---- What programs send, and not a form ------------------------------------------

    /** @param array<string, mixed> $body */
    private function send(string $page, array $address, array $body): array
    {
        return $this->runPage(['page' => $page, 'username' => '', 'event' => self::EVENT, 'get' => $address, 'post' => [], 'input' => (string) json_encode($body)]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function spreadsheet(): array
    {
        return [
            'laps' => [['raceTime' => 60, 'cars' => [['number' => 1, 'laps' => 9, 'bestLapTime' => 1, 'lastPass' => 2], ['number' => 2, 'laps' => 8, 'bestLapTime' => 1, 'lastPass' => 2]]]],
            'the race clock' => [['raceTime' => 60]],
            'everything deleted' => [['truncate' => 'all']],
        ];
    }

    /** @param array<string, mixed> $sent */
    #[DataProvider('spreadsheet')]
    public function testTheSpreadsheetIsToldAndChangesNothing(array $sent): void
    {
        $this->end();
        $before = $this->everything();
        $refused = $this->send('remote.php', [], ['key' => self::REMOTE_KEY] + $sent);
        $this->assertSame([409, 'REFUSED: ' . EventLocked::MESSAGE], [$refused['status'], $refused['body']]);
        $this->assertSame($before, $this->everything());
        // Who has no key learns nothing about the event.
        $this->assertSame([403, ''], array_slice(array_values(array_intersect_key($this->send('remote.php', [], ['key' => 'x'] + $sent), ['status' => 0, 'body' => 0])), 0, 2));

        $this->end(false);
        // Only the clock is stored too, and answered with this for ever.
        $this->assertSame(array_keys($sent) === ['raceTime'] ? 'NO ACTION' : 'OK', $this->send('remote.php', [], ['key' => self::REMOTE_KEY] + $sent)['body']);
        $this->assertNotEquals($before, $this->everything());
    }

    public function testATimerIsStillSeenAndNotStarted(): void
    {
        $start = ['acoes' => [['id' => 'a1', 'acao' => 'iniciar', 'at' => 1000, 'state' => ['status' => 'running', 'step' => 0, 'started_at' => 1000, 'remaining_ms' => 0]]]];
        $this->end();
        $before = $this->everything();
        $refused = $this->send('timer_action.php', ['k' => 'zzkey1'], $start);
        $this->assertSame(409, $refused['status']);
        $this->assertSame(['ok' => false, 'erro' => 'evento_finalizado', 'mensagem' => EventLocked::MESSAGE], json_decode($refused['body'], true));
        $this->assertSame($before, $this->everything());
        $this->assertTrue(json_decode($this->send('timer_action.php', ['k' => 'zzkey1'], [])['body'], true)['ok']);
        $this->assertStringContainsString('"terminou":', $this->openPage(self::EVENT, 'timer.php', '', ['k' => 'zzkey1'])['body']);

        $this->end(false);
        $this->assertTrue(json_decode($this->send('timer_action.php', ['k' => 'zzkey1'], $start)['body'], true)['ok']);
        $this->assertNotEquals($before, $this->everything());
    }
}
