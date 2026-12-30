<?php
declare(strict_types=1);

/**
 * Makes the invented event 13SE for the browser tests of the score screens
 * (baja-web/tests/browser/notas*.spec.ts), from scratch at each run.
 *
 *     baja-infra/tests/app-stack/stack.sh browser    calls it first
 *
 * It is the event of the PHP tests (JudgeWorld), plus a prova with attempts.
 * Whoever enters its scores are invented forum logins, notas1 to notas16,
 * copies of the development database's juiz1 with the same password: several,
 * because the API limits what one login may ask in a minute, and all the
 * tests together ask more. Only for the tests' own stack.
 */

use Baja\Tests\Prova\Db\Support\JudgeWorld;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (getenv('BAJA_TEST_DB') !== '1') {
    fwrite(STDERR, "This writes to the database. Run it through stack.sh.\n");
    exit(2);
}
$database = new PDO(
    'mysql:host=' . getenv('PHPBB_DB_HOST') . ';dbname=baja_resultados;charset=utf8mb4',
    (string)getenv('BAJA_TEST_DB_USER'),
    (string)getenv('BAJA_TEST_DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$world = new JudgeWorld($database, '13SE', 'zz_browser_judge');
$world->create();
$world->addProva('TEN', 'Provas com tentativas', [
    'inputs' => [[
        'repetir' => 3, 'nome' => 'Tentativa', 'inputs' => [
            ['code' => 'T', 'name' => 'Tempo [s]', 'type' => 'number', 'precision' => 2, 'xor' => 'A'],
            ['code' => 'D', 'name' => 'Distância [m]', 'type' => 'number', 'precision' => 1, 'xor' => 'A'],
            ['code' => 'C', 'name' => 'Cones', 'type' => 'number'],
        ],
    ]],
]);

// For ordenar-tabelas.spec.ts. OR1 and OR2 are for the list of cars, on a phone
// and on a computer: no other test may save in them, or the order would be
// another. OR3 is for its other tests.
foreach (['OR1', 'OR2', 'OR3'] as $prova) {
    $world->addProva($prova, 'Prova para ordenar', ['inputs' => [
        ['code' => 'T', 'name' => 'Tempo [s]', 'type' => 'number', 'precision' => 2, 'pass' => 1],
        ['code' => 'NOTA', 'name' => 'Nota', 'type' => 'enum', 'options' => ['Bom', 'Ótimo', 'Ruim'], 'pass' => 2],
        ['code' => 'ITENS', 'name' => 'Itens', 'type' => 'enum', 'options' => ['A', 'B', 'C'], 'multiple' => true, 'pass' => 2],
        ['code' => 'PEN', 'name' => 'Penalidade', 'type' => 'number', 'precision' => 1, 'negative' => true, 'pass' => 2],
    ]]);
    foreach ([2 => ['T' => '100', 'NOTA' => 'Ruim'], 3 => ['T' => '9.5', 'NOTA' => 'Ótimo'], 5 => ['T' => '21.25', 'NOTA' => 'Bom'], 8 => ['T' => '9.5']] as $car => $score) {
        $world->putScore($prova, $car, $score);
    }
}

const FIRST_FORUM_ID = 90000;
// With config-screens-world.php's. The volunteers' accounts start at 900000 and must stay.
const LAST_FORUM_ID = 90999;
const LOGINS = 16;
$copy = static function (string $table, array $change, string $where) use ($database): void {
    $columns = $database->query("SHOW COLUMNS FROM phpbb_baja.$table")->fetchAll(PDO::FETCH_COLUMN);
    $values = array_map(static fn(string $column): string => $change[$column] ?? "`$column`", $columns);
    $database->exec("INSERT INTO phpbb_baja.$table (`" . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $values) . " FROM phpbb_baja.$table WHERE $where");
};
$model = (int)$world->one("SELECT user_id FROM phpbb_baja.phpbb_users WHERE username = 'juiz1'", []);
$database->exec('DELETE FROM phpbb_baja.phpbb_users WHERE user_id > ' . FIRST_FORUM_ID . ' AND user_id <= ' . LAST_FORUM_ID);
$database->exec('DELETE FROM phpbb_baja.phpbb_user_group WHERE user_id > ' . FIRST_FORUM_ID . ' AND user_id <= ' . LAST_FORUM_ID);
$database->exec("DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username LIKE 'notas%'");
$database->exec("DELETE FROM user WHERE username LIKE 'notas%'");
for ($number = 1; $number <= LOGINS; $number++) {
    $id = (string)(FIRST_FORUM_ID + $number);
    $copy('phpbb_users', ['user_id' => $id, 'username' => "'notas$number'", 'username_clean' => "'notas$number'", 'user_email' => "'notas$number@example.org'"], "user_id = $model");
    $copy('phpbb_user_group', ['user_id' => $id], "user_id = $model");
    $world->execute("INSERT INTO user (username, permissions, forum_user_id) VALUES (?, '', ?)", ["notas$number", $id]);
}
$world->execute(
    "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
     SELECT u.user_id, r.role_id, 'prova', CONCAT('13SE/', p.prova_id), NOW()
     FROM user u JOIN role r ON r.code = 'judge' JOIN prova p ON p.evento_id = '13SE' WHERE u.username LIKE 'notas%'"
);
echo 'made event 13SE, for notas1 to notas', LOGINS, "\n";
