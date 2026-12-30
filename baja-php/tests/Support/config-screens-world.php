<?php
declare(strict_types=1);

/**
 * Makes the invented events 14NE and 14SU for the browser tests of the config
 * editor (baja-web/tests/browser/configurar*.spec.ts), from scratch at each run.
 *
 *     baja-infra/tests/app-stack/stack.sh browser    calls it, after score-screens-world.php
 *
 * Tests run at the same time, and two saves of the same prova would get in
 * each other's way. So 14NE has many equal provas, A01 to A50, and each test
 * takes its own. In each, cars 1 to 4 have a time, and the lowest time gets
 * 100 points; the resultado of the same name ranks them. 14SU is a finished
 * event with the provas A01 and A02.
 *
 * R01 to R40 are equal resultados of 14NE, for the resultado editor. They read
 * the prova RES, where each car has two times and the best one counts. The
 * award "Troféus" shows a column of R01 and of R21.
 *
 * 14L1 to 14L8 are for the links of an event's page (evento-links.spec.ts): the
 * first four for the phone's run, the others for the computer's. What each one
 * starts with is below.
 *
 * The invented logins config1 to config9 manage all of these events; the password is
 * that of everybody in the development database. notas1 to notas16 are judges
 * and may configure nothing. Only for the tests' own stack.
 */

use Baja\EventLinks\Link;
use Baja\EventLinks\LinkStore;
use Baja\EventLinks\Section;
use Baja\Model\ProvaQuery;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Support\WritableTestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$problem = WritableTestDatabase::whyUnavailable();
if ($problem !== null) {
    fwrite(STDERR, $problem . "\n");
    exit(2);
}
function makeResultados(JudgeWorld $world): void
{
    $world->addProva('RES', 'Duas tentativas', [
        'inputs' => [['repetir' => 2, 'nome' => 'Tentativa', 'inputs' => [['code' => 'T', 'name' => 'Tempo {n} [s]', 'type' => 'number', 'precision' => 2]]]],
        'vars' => ['MELHOR' => 'MENOR($T_lista)'],
        'min_max' => ['M' => '$MELHOR'],
        'pontos' => ['PTS_RES' => 'ROUND(100 * $Mmin / $MELHOR, 2)'],
    ]);
    foreach ([1 => [10, 12], 2 => [25, 20], 3 => [40, null], 4 => [50, 9999]] as $car => [$first, $second]) {
        $world->putScore('RES', $car, ['T_1' => $first, 'T_2' => $second]);
    }
    $columns = json_encode(['pos' => 'Pontos', 'colunas' => [
        ['header' => 'Pos', 'val' => 'Pos'], ['header' => 'Equipe', 'val' => 'Equipe'],
        ['header' => 'Pontos', 'val' => '$PTS_RES'], ['header' => 'Dobro', 'val' => '2 * $Pontos'],
    ]]);
    for ($number = 1; $number <= 40; $number++) {
        $id = sprintf('R%02d', $number);
        $world->execute('INSERT INTO resultado (evento_id, resultado_id, nome, inputs, colunas) VALUES (?, ?, ?, ?, ?)', ['14NE', "14NE_$id", "Página $id", '| RES |', $columns]);
    }
    $category = static fn(string $id): array => ['titulo' => "Campeões de $id", 'modo' => 'result_top', 'resultado_id' => "14NE_$id", 'mostrar' => ['Equipe', 'Pontos']];
    $world->execute('INSERT INTO premiacao (premiacao_id, evento_id, nome, status, categorias) VALUES (?, ?, ?, 1, ?)', ['14NE_TRO', '14NE', 'Troféus', json_encode(['categorias' => [$category('R01'), $category('R21')]])]);
}

$database = WritableTestDatabase::separatePdo();
foreach (['14NE' => 50, '14SU' => 2] as $event => $provas) {
    $world = new JudgeWorld($database, (string)$event, 'zz_browser_' . strtolower((string)$event));
    $world->create();
    $database->beginTransaction();
    for ($number = 1; $number <= $provas; $number++) {
        $prova = sprintf('A%02d', $number);
        $world->addProva($prova, "Prova $prova", [
            'inputs' => [['code' => 'T', 'name' => 'Tempo [s]', 'type' => 'number', 'precision' => 2, 'pass' => 1]],
            'min_max' => ['T' => '$T'],
            'pontos' => ["PTS_$prova" => 'ROUND(100 * $Tmin / $T, 2)'],
        ]);
        $world->addResultado($prova, "Resultado $prova", [$prova], '$PTS_' . $prova);
        foreach ([1 => 10, 2 => 20, 3 => 30, 4 => 40] as $car => $time) {
            $world->putScore($prova, $car, ['T' => $time]);
        }
    }
    if ($event === '14NE') {
        makeResultados($world);
    }
    $database->commit();
    JudgeWorld::asInARequest(static function () use ($event): void {
        foreach (ProvaQuery::create()->filterByEventoId((string)$event)->find() as $prova) {
            $prova->refreshVarsAndPontos();
        }
    });
}
$database->exec("UPDATE evento SET titulo = 'Evento de teste (configurar)' WHERE evento_id = '14NE'");
$database->exec("UPDATE evento SET titulo = 'Evento de teste (finalizado)', finalizado = 1 WHERE evento_id = '14SU'");

$links = [
    new Link(Section::Regulation, 'Regulamento', 'https://www.example.org/regulamento.pdf'),
    new Link(Section::Bulletins, 'Informativo 1', 'https://example.org/1.pdf'),
    new Link(Section::Bulletins, 'Informativo 2', 'https://example.org/2.pdf'),
    new Link(Section::Maps, 'Mapa que ainda muda', 'https://example.org/rascunho.pdf', visible: false),
    new Link(Section::Other, '<b>Hotéis</b> & "camping"', 'https://hoteis.example.com/lista?a=1&b=2'),
];
$database->exec("DELETE FROM evento WHERE evento_id LIKE '14L_'");
for ($number = 1; $number <= 8; $number++) {
    $event = "14L$number";
    $database->exec("INSERT INTO evento (evento_id, titulo, nome, tipo, ano, ativo, finalizado, spoilers, programa_id, data, local) VALUES ('$event', 'Evento de teste ($event)', 'Evento de teste ($event)', 0, 2004, 0, 0, 0, 'BAJA', '3 a 6 de junho', 'Cidade de teste')");
    match (($number - 1) % 4) {
        0 => null,  // none yet
        1, 3 => LinkStore::import($event, $links, 'teste'),
        2 => LinkStore::copy($number === 3 ? '14L2' : '14L6', $event, 'teste'),
    };
}
// On Fórmula's site too. Its event is made by baja-infra/tests/app-stack/formula-event.sql.
LinkStore::import('98FO', [$links[0]], 'teste');

// The forum logins: copies of the judge notas1, which score-screens-world.php just made.
const FIRST_CONFIG_FORUM_ID = 90100;
$model = 90001;
for ($number = 1; $number <= 9; $number++) {
    foreach (['phpbb_users', 'phpbb_user_group'] as $table) {
        $change = ['user_id' => (string)(FIRST_CONFIG_FORUM_ID + $number), 'username' => "'config$number'", 'username_clean' => "'config$number'", 'user_email' => "'config$number@example.org'"];
        $columns = $database->query("SHOW COLUMNS FROM phpbb_baja.$table")->fetchAll(PDO::FETCH_COLUMN);
        $values = array_map(static fn(string $column): string => $change[$column] ?? "`$column`", $columns);
        $database->exec("INSERT INTO phpbb_baja.$table (`" . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $values) . " FROM phpbb_baja.$table WHERE user_id = $model");
    }
}
$database->exec("DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username LIKE 'config_'");
$database->exec("DELETE FROM user WHERE username LIKE 'config_'");
$database->exec("INSERT INTO user (username, permissions) VALUES ('config1', ''), ('config2', ''), ('config3', ''), ('config4', ''), ('config5', ''), ('config6', ''), ('config7', ''), ('config8', ''), ('config9', '')");
$database->exec(
    "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
     SELECT u.user_id, r.role_id, 'evento', e.evento_id, NOW()
     FROM user u JOIN role r ON r.code = 'event_manager' JOIN evento e ON (e.evento_id IN ('14NE', '14SU') OR e.evento_id LIKE '14L_') WHERE u.username LIKE 'config_'"
);
echo "made events 14NE, 14SU and 14L1 to 14L8, for config1 to config9\n";
