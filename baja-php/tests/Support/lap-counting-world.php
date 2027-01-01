<?php
declare(strict_types=1);

/**
 * Makes the invented races of the browser tests of the lap counting's review
 * page (baja-web/tests/browser/revisao.spec.ts), from scratch at each run.
 *
 *     baja-infra/tests/app-stack/stack.sh browser    calls it, after score-screens-world.php
 *
 * Tests run at the same time and a decision changes the race, so each test
 * has an event of its own: 15R1 to 15R3 for the phone's run and 15R4 to 15R6
 * for the computer's. They are equal: the prova LAP started 45 minutes ago,
 * cars 1 to 14 are running (but 9, which is absent from the event), with laps of
 * a little under four minutes and the last one two to three minutes ago, and three
 * counters typed every pass except for a few mistakes, which are what the
 * reviewer finds in the queue:
 *
 *   cars 2, 4, 6, 8, 10 and 12   one pass each that only one counter typed
 *   car 3                        one pass typed twice by the same counter
 *   car 11                       one pass that one counter typed and another could not read ("??")
 *
 * 15R7 (phone) and 15R8 (computer) are the same race, but over: the event has
 * ended, and car 1's published BEST is not the one the count finds.
 *
 * 15R9 (phone) and 15RA (computer) have only been started: their test types
 * every pass itself, because what it needs, all the cars late for a minute
 * or two, depends on the moment the test runs.
 *
 * 15RB (phone) and 15RC (computer) are like the first ones, for the test of
 * what each counter saw of each car.
 *
 * 15RD (phone) and 15RE (computer) go on, until their test
 * (evento-terminado.spec.ts) ends the event and opens it again.
 *
 * The invented logins revisao1 to revisao14 review one event each; the
 * password is that of everybody in the development database.
 *
 * Prints one line of JSON: event => the tokens of its three counters' phones.
 * With them a test goes on with the race: it uploads passes as phones do.
 * They are random and only good on this stack. Only for the tests' own stack.
 */

use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Service\ContagemService;
use Baja\Contagem\Service\RedisClient;
use Baja\Contagem\Service\SnapshotStore;
use Baja\Contagem\Sync\DeviceTokens;
use Baja\Model\ContagemFonte;
use Baja\Model\ProvaQuery;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Support\WritableTestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$problem = WritableTestDatabase::whyUnavailable();
if ($problem !== null) {
    fwrite(STDERR, $problem . "\n");
    exit(2);
}
// The formulas of the points mention these bare words; src/bootstrap.php defines them for a web request.
foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
    defined($constant) || define($constant, $constant);
}

const PROVA = 'LAP';
const EVENTS = 14;
/** These have ended. */
const ENDED_EVENTS = [7, 8];
/** These have no pass yet. */
const EMPTY_EVENTS = [9, 10];
/** Seconds; nobody drives a lap this fast in the invented races. */
const WRONG_BEST = 99;
const CARS = 14;
const COUNTERS = 3;
const RACE_SO_FAR_MS = 45 * 60 * 1000;
// Each world has a hundred of its own: 90100 is the config editor's, 90200 the teams'.
// The volunteers' start at 900000 (seed-volunteers.php).
const FIRST_REVIEW_FORUM_ID = 90300;

$database = WritableTestDatabase::separatePdo();
$nowMs = (int) round(microtime(true) * 1000);
$startMs = $nowMs - RACE_SO_FAR_MS;

/** @return list<array{int, ?int, int}> the race so far as [counter 0 to 2, car or null for "??", moment], in no order */
function entriesOfTheRace(int $startMs, int $nowMs): array
{
    $entries = [];
    for ($car = 1; $car <= CARS; $car++) {
        if ($car === JudgeWorld::ABSENT) {
            continue;
        }
        // Every car a little slower than the one before it, so that they
        // spread out. Backwards from its last pass, which is long enough ago
        // for the pass a test adds now to be a believable lap.
        $lapMs = 205000 + 2500 * $car;
        for ($lap = 0; ($tsMs = $nowMs - 125000 - 4000 * $car - $lap * $lapMs) > $startMs + 15000; $lap++) {
            // Two laps ago a counter could not read car 11, and another one missed it.
            if ($lap === 2 && $car === 11) {
                array_push($entries, [0, $car, $tsMs], [1, null, $tsMs + 350]);
                continue;
            }
            // Four laps ago one counter alone saw the even cars.
            $counters = $lap === 4 && $car % 2 === 0 && $car <= 12 ? [0] : range(0, COUNTERS - 1);
            foreach ($counters as $counter) {
                $entries[] = [$counter, $car, $tsMs + 350 * $counter];
            }
            if ($lap === 3 && $car === 3) {
                $entries[] = [0, $car, $tsMs + 9000];
            }
        }
    }
    return $entries;
}

/**
 * The web server keeps a copy of each race on its own disk, which this script
 * cannot delete, and trusts it while the number of changes is the same. So
 * the count does not begin at 0 again: it begins at a number that no copy of
 * an earlier run has.
 */
function forgetInRedis(string $event): void
{
    $redis = RedisClient::get();
    $keys = $redis?->keys("contagem:$event:*");
    if (is_array($keys) && $keys !== []) {
        $redis->del($keys);
    }
    $redis?->set("contagem:$event:" . PROVA . ':mudancas', (string) (int) (microtime(true) * 1000));
}

/** What an earlier run left: its raw records do not go away with their event, on purpose. */
function removeRace(PDO $database, string $event): void
{
    foreach (['resultado_oficial', 'evento_arquivamento', 'contagem_decisao', 'contagem_ocorrencia', 'contagem_fonte', 'contagem_arquivo'] as $table) {
        $database->prepare("DELETE FROM $table WHERE evento_id = ?")->execute([$event]);
    }
    forgetInRedis($event);
    (new SnapshotStore((new \Baja\Model\Prova())->setEventoId($event)->setProvaId(PROVA)))->clear();
}

/**
 * @param list<array{int, ?int, int}> $entries what the counters typed so far (see entriesOfTheRace)
 * @return list<string> the tokens of the counters' phones
 */
function makeRace(PDO $database, string $event, array $entries, int $startMs, int $nowMs): array
{
    $tokens = [];
    $devices = [];
    for ($number = 1; $number <= COUNTERS; $number++) {
        $source = (new ContagemFonte())->setEventoId($event)->setProvaId(PROVA)->setNome("Contagem $number")
            ->setTipo('manual')->setQualidadeTempo('humana')->setAtiva(true)->setOrdem($number);
        $source->save();
        $tokens[] = DeviceTokens::issue($source, 'zz_browser_contador', 'Telefone de teste');
        $find = $database->prepare('SELECT dispositivo_id FROM contagem_dispositivo WHERE fonte_id = ?');
        $find->execute([$source->getFonteId()]);
        $devices[] = [(int) $source->getFonteId(), (int) $find->fetchColumn()];
    }

    $database->beginTransaction();
    $insert = $database->prepare(
        "INSERT INTO contagem_passagem (fonte_id, dispositivo_id, uuid_cliente, equipe_numero, ts_dispositivo_ms, ts_ms, qualidade_tempo, modo_entrada, recebido_em_ms)
         VALUES (?, ?, UUID(), ?, ?, ?, 'exato', 'teclado', ?)"
    );
    foreach ($entries as [$counter, $car, $tsMs]) {
        $insert->execute([...$devices[$counter], $car, $tsMs, $tsMs, $tsMs]);
    }
    // "I have sent everything": without it the engine would wait for the entries that are missing.
    $synced = $database->prepare('UPDATE contagem_dispositivo SET sincronizado_ate_ms = ?, visto_em_ms = ? WHERE dispositivo_id = ?');
    foreach ($devices as [, $device]) {
        $synced->execute([$nowMs, $nowMs, $device]);
    }
    $database->commit();

    JudgeWorld::asInARequest(static function () use ($event, $startMs): void {
        $_SERVER['REDIRECT_EVENT'] = $event;
        $service = ContagemService::forProva(ProvaQuery::create()->findPk([$event, PROVA]));
        // Also counts what was typed, and publishes it.
        $service->withLock(static fn() => $service->recordOcorrencia(Ocorrencia::LARGADA, $startMs, null, 'zz_browser_controle'));
    });
    return $tokens;
}

/**
 * Ends the race and the event, with a published value that differs from the
 * count. Redis forgets the race, as after a restart, so that whoever opens
 * the review page makes it count everything again.
 */
function endEvent(PDO $database, string $event, int $nowMs): void
{
    JudgeWorld::asInARequest(static function () use ($event, $nowMs): void {
        $_SERVER['REDIRECT_EVENT'] = $event;
        $service = ContagemService::forProva(ProvaQuery::create()->findPk([$event, PROVA]));
        $service->withLock(static fn() => $service->recordOcorrencia(Ocorrencia::ENCERRAMENTO, $nowMs, null, 'zz_browser_controle'));
    });
    $database->prepare("UPDATE input SET dados = JSON_SET(dados, '$.BEST', ?) WHERE evento_id = ? AND prova_id = ? AND equipe_id = 1")
        ->execute([WRONG_BEST, $event, PROVA]);
    $database->prepare('UPDATE evento SET finalizado = 1 WHERE evento_id = ?')->execute([$event]);
    forgetInRedis($event);
}

/** A forum login that is a copy of the judge notas1, made by score-screens-world.php. */
function makeReviewer(PDO $database, int $number, string $event): void
{
    $name = "revisao$number";
    $id = (string) (FIRST_REVIEW_FORUM_ID + $number);
    foreach (['phpbb_users', 'phpbb_user_group'] as $table) {
        $database->exec("DELETE FROM phpbb_baja.$table WHERE user_id = $id");
        $change = ['user_id' => $id, 'username' => "'$name'", 'username_clean' => "'$name'", 'user_email' => "'$name@example.org'"];
        $columns = $database->query("SHOW COLUMNS FROM phpbb_baja.$table")->fetchAll(PDO::FETCH_COLUMN);
        $values = array_map(static fn(string $column): string => $change[$column] ?? "`$column`", $columns);
        $database->exec("INSERT INTO phpbb_baja.$table (`" . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $values) . " FROM phpbb_baja.$table WHERE user_id = 90001");
    }
    $database->prepare('DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username = ?')->execute([$name]);
    $database->prepare('DELETE FROM user WHERE username = ?')->execute([$name]);
    $database->prepare("INSERT INTO user (username, permissions, forum_user_id) VALUES (?, '', ?)")->execute([$name, $id]);
    $database->prepare(
        "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
         SELECT u.user_id, r.role_id, 'prova', ?, NOW() FROM user u JOIN role r ON r.code = 'judge' WHERE u.username = ?"
    )->execute([$event . '/' . PROVA, $name]);
}

$tokensByEvent = [];
for ($number = 1; $number <= EVENTS; $number++) {
    // An event's id has four characters: the tenth is 15RA.
    $event = '15R' . strtoupper(dechex($number));
    removeRace($database, $event);
    (new JudgeWorld($database, $event, "zz_browser_revisao$number"))->create();
    $tokensByEvent[$event] = makeRace($database, $event, in_array($number, EMPTY_EVENTS, true) ? [] : entriesOfTheRace($startMs, $nowMs), $startMs, $nowMs);
    if (in_array($number, ENDED_EVENTS, true)) {
        endEvent($database, $event, $nowMs);
    }
    makeReviewer($database, $number, $event);
}
echo json_encode($tokensByEvent), "\n";
