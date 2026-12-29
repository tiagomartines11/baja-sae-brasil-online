<?php
declare(strict_types=1);

/**
 * The invented world that the screens of the permanent teams are tested in
 * (baja-web/tests/browser/equipes.spec.ts), made anew before each run by
 * baja-infra/tests/app-stack/stack.sh. Never on staging or in production.
 *
 *   event 13EP, of BAJA    cars 1 to 6 for the test on the phone, 11 to 16 for
 *                          the computer's; without a team, but for 1 and 11
 *   "Escola Teste Uma"     one campus; "Baja Uma" and "Baja Outra" of each device
 *   "Escola Teste Duas"    two campuses; "Baja Duas" in the second
 *   "Escola Teste Comum"   a team of BAJA and one of AERO
 *   equipes1 to equipes4   manage the program BAJA, with the seed's password
 */

use Baja\Equipes\CarLinks;
use Baja\Equipes\Manager;
use Baja\Equipes\Records;
use Baja\Equipes\Schools;
use Baja\Equipes\Teams;
use Baja\Tests\Support\WritableTestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$problem = WritableTestDatabase::whyUnavailable();
if ($problem !== null) {
    fwrite(STDERR, $problem . "\n");
    exit(2);
}
$database = WritableTestDatabase::separatePdo();

// What the last run made. Its schools all have the same beginning.
$database->exec("DELETE FROM evento WHERE evento_id = '13EP'");
$database->exec("DELETE t FROM equipe_permanente t JOIN campus USING (campus_id) JOIN instituicao i USING (instituicao_id) WHERE i.nome LIKE 'Escola Teste %'");
$database->exec("DELETE c FROM campus c JOIN instituicao i USING (instituicao_id) WHERE i.nome LIKE 'Escola Teste %'");
$database->exec("DELETE FROM instituicao WHERE nome LIKE 'Escola Teste %'");

$database->exec("INSERT INTO evento (evento_id, titulo, nome, tipo, ano, ativo, finalizado, spoilers, programa_id, data, local) VALUES ('13EP', 'Evento de teste (equipes)', 'Evento de teste (equipes)', 0, 2003, 0, 0, 0, 'BAJA', '3 a 6 de junho', 'Cidade de teste')");
$car = $database->prepare("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, cidade, estado) VALUES ('13EP', ?, 'ESCOLA COMO ERA NO EVENTO', ?, 'Cidade', 'SP')");
foreach ([0, 10] as $first) {
    for ($number = $first + 1; $number <= $first + 6; $number++) {
        $car->execute([$number, "Carro $number"]);
    }
}

$by = new Manager('teste', static fn(): bool => true);
$school = static fn(string $name): array => ['name' => $name, 'short_name' => null, 'initials' => null, 'site' => null, 'active' => true];
$campus = static fn(string $city): array => ['name' => $city, 'short_name' => null, 'city' => $city, 'state' => 'SP', 'country' => 'BR', 'active' => true];
$team = static fn(int $campus, string $name): array => ['campus_id' => $campus, 'name' => $name, 'short_name' => null, 'founded' => null, 'text' => null, 'site' => null, 'social' => [], 'active' => true];
$firstCampus = static fn(int $school): int => (int) Records::rows('SELECT MIN(campus_id) AS id FROM campus WHERE instituicao_id = ?', [$school])[0]['id'];

$one = $firstCampus(Schools::create($school('Escola Teste Uma'), $campus('São Inventado'), $by));
$two = Schools::create($school('Escola Teste Duas'), $campus('Norte'), $by);
$south = Schools::addCampus($two, $campus('Sul'), $by);
$shared = $firstCampus(Schools::create($school('Escola Teste Comum'), $campus('Comum'), $by));
foreach (['celular' => 1, 'computador' => 11] as $device => $firstCar) {
    $first = Teams::create('BAJA', $team($one, "Baja Uma $device"), $by);
    Teams::create('BAJA', $team($one, "Baja Outra $device"), $by);
    CarLinks::change('BAJA', '13EP', $firstCar, null, $first, 'teste');
}
Teams::create('BAJA', $team($south, 'Baja Duas'), $by);
Teams::create('BAJA', $team($shared, 'Baja Comum'), $by);
Teams::create('AERO', $team($shared, 'Aero Comum'), $by);

// The forum logins: copies of the judge notas1, which score-screens-world.php makes.
const FIRST_FORUM_ID = 90200;
const MODEL_FORUM_ID = 90001;
const LOGINS = 4;
$database->exec("DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username LIKE 'equipes_'");
$database->exec("DELETE FROM user WHERE username LIKE 'equipes_'");
for ($number = 1; $number <= LOGINS; $number++) {
    $forumId = FIRST_FORUM_ID + $number;
    foreach (['phpbb_users', 'phpbb_user_group'] as $table) {
        $change = ['user_id' => (string) $forumId, 'username' => "'equipes$number'", 'username_clean' => "'equipes$number'", 'user_email' => "'equipes$number@example.org'"];
        $columns = $database->query("SHOW COLUMNS FROM phpbb_baja.$table")->fetchAll(PDO::FETCH_COLUMN);
        $values = array_map(static fn(string $column): string => $change[$column] ?? "`$column`", $columns);
        $database->exec("DELETE FROM phpbb_baja.$table WHERE user_id = $forumId");
        $database->exec("INSERT INTO phpbb_baja.$table (`" . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $values) . " FROM phpbb_baja.$table WHERE user_id = " . MODEL_FORUM_ID);
    }
    $database->exec("INSERT INTO user (username, permissions) VALUES ('equipes$number', '')");
}
$database->exec(
    "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
     SELECT u.user_id, r.role_id, 'programa', 'BAJA', NOW() FROM user u JOIN role r ON r.code = 'program_manager' WHERE u.username LIKE 'equipes_'"
);
echo "made event 13EP and three schools, for equipes1 to equipes" . LOGINS . "\n";
