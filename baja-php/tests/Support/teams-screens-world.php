<?php
declare(strict_types=1);

/**
 * The invented worlds that the screens of the permanent teams are tested in
 * (baja-web/tests/browser/equipes.spec.ts), made anew before each run by
 * baja-infra/tests/app-stack/stack.sh. Never on staging or in production.
 *
 *   event 13EP, of BAJA    cars 1 to 6 for the test on the phone, 11 to 16 for
 *                          the computer's; without a team, but for 1 and 11
 *   "Escola Teste Uma"     one campus; "Baja Uma" and "Baja Outra" of each device
 *   "Escola Teste Duas"    two campuses; "Baja Duas" in the second
 *   "Escola Teste Comum"   a team of BAJA and one of AERO
 *   equipes1 to equipes4   manage the program BAJA, with the seed's password
 *
 * And the one of the cars of an event (tests/browser/carros.spec.ts). The phone
 * has the events that end in 1, and the computer those that end in 2:
 *
 *   event 13B0         the latest, so it stays each team's last event whatever
 *                      the tests add to the others. Its cars: 1 and 2 of
 *                      "Baja Volta", 3 of "Baja Sozinha", and 4 without a team
 *   event 13C1, 13C2   car 1 with a score, and 12, 13 and 14 with nothing
 *   event 13M1, 13M2   to add many: cars 1, without a team, and 30 of "Baja Sozinha"
 *   event 13F1, 13F2   finished, with car 1
 * And the public pages (tests/browser/equipes-publicas.spec.ts), in events
 * everybody sees. What changes no result: only links are added to their cars.
 *
 *   "Baja Pública"         cars 1 and 2 of 26BR, and 1 of 98BT
 *   "Fórmula Pública"      cars 1 and 2 of 98FO, and 1 of 98FT
 *   "Baja do Exterior", "Fórmula do Exterior"   inactive; car 2 of 98BT, of 98FT
 *
 *   carros1, carros2   manage the program BAJA
 *   carros3, carros4   manage only the event 13C1, and only 13C2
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
$database->exec("DELETE FROM evento WHERE evento_id IN ('13EP', '13B0', '13C1', '13C2', '13M1', '13M2', '13F1', '13F2')");
$database->exec("DELETE FROM equipe_historico WHERE tipo = 'carro' AND registro_id REGEXP '^13(B0|[CMF][12])/'"); // these cars are new ones
$database->exec("UPDATE equipe e JOIN equipe_permanente t USING (equipe_permanente_id) JOIN campus USING (campus_id) JOIN instituicao i USING (instituicao_id) SET e.equipe_permanente_id = NULL WHERE i.nome LIKE 'Escola Teste %'");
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

// The cars' events. None is public: "ativo" is 0.
$event = $database->prepare("INSERT INTO evento (evento_id, titulo, nome, tipo, ano, ativo, finalizado, spoilers, programa_id, data, local) VALUES (?, ?, ?, 0, ?, 0, ?, 0, 'BAJA', '3 a 6 de junho', 'Cidade de teste')");
$carOf = $database->prepare("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, cidade, estado, equipe_permanente_id) VALUES (?, ?, 'ESCOLA COMO ERA NO EVENTO', ?, 'Cidade', 'S', ?)");
$place = $firstCampus(Schools::create($school('Escola Teste Carros'), $campus('Vila dos Carros'), $by));
$comesBack = Teams::create('BAJA', $team($place, 'Baja Volta'), $by);
$alone = Teams::create('BAJA', $team($place, 'Baja Sozinha'), $by);
$worlds = [['13B0', 2001, 0, [[1, 'Volta Um', $comesBack], [2, 'Volta Dois', $comesBack], [3, 'Sozinha', $alone], [4, 'Avulso', null]]]];
foreach ([1, 2] as $device) {
    $worlds[] = ["13C$device", 2000, 0, [[1, 'Da Casa', null], [12, 'Enganado', null], [13, 'Disputado', null], [14, 'Marcado', null]]];
    $worlds[] = ["13M$device", 2000, 0, [[1, 'Da Casa', null], [30, 'Sozinha Aqui', $alone]]];
    $worlds[] = ["13F$device", 2000, 1, [[1, 'Do Passado', null]]];
}
foreach ($worlds as [$id, $year, $isFinished, $itsCars]) {
    $event->execute([$id, "Evento de teste (carros) $id", "Evento de teste (carros) $id", $year, $isFinished]);
    foreach ($itsCars as [$number, $name, $itsTeam]) {
        $carOf->execute([$id, $number, $name, $itsTeam]);
    }
}
foreach (['13C1', '13C2'] as $id) {
    $database->exec("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('$id', 'ZZN', 'Prova Inventada', '{\"inputs\": [{\"code\": \"NOTA\", \"name\": \"Nota\", \"type\": \"number\"}]}')");
    $database->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados) VALUES ('$id', 'ZZN', 1, '{\"NOTA\": 7}')");
}

// The public pages. A school with two campuses, and one of another country.
$public = Schools::create($school('Escola Teste Pública'), $campus('Vila Pública'), $by);
Schools::addCampus($public, $campus('Vila Distante'), $by);
$public = $firstCampus($public);
$abroad = $firstCampus(Schools::create($school('Escola Teste do Exterior'), ['state' => null, 'country' => 'AR'] + $campus('Córdoba'), $by));
foreach (['BAJA' => ['Baja', '26BR', '98BT'], 'FORMULA' => ['Fórmula', '98FO', '98FT']] as $program => [$word, $event1, $event2]) {
    $known = Teams::create($program, ['founded' => 1995, 'text' => "Uma equipe inventada.\nEsta é a segunda linha.", 'site' => 'https://example.org/equipe', 'social' => ['instagram' => 'https://example.org/instagram']] + $team($public, "$word Pública"), $by);
    $foreign = Teams::create($program, ['active' => false] + $team($abroad, "$word do Exterior"), $by);
    foreach ([[$event1, 1, $known], [$event1, 2, $known], [$event2, 1, $known], [$event2, 2, $foreign]] as [$id, $number, $itsTeam]) {
        CarLinks::change($program, $id, $number, null, $itsTeam, 'teste');
    }
}

// The forum logins: copies of the judge notas1, which score-screens-world.php makes.
const FIRST_FORUM_ID = 90200;
const MODEL_FORUM_ID = 90001;
$manages = array_fill_keys(['equipes1', 'equipes2', 'equipes3', 'equipes4', 'carros1', 'carros2'], ['program_manager', 'programa', 'BAJA'])
    + ['carros3' => ['event_manager', 'evento', '13C1'], 'carros4' => ['event_manager', 'evento', '13C2']];
$database->exec("DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username REGEXP '^(equipes|carros).$'");
$database->exec("DELETE FROM user WHERE username REGEXP '^(equipes|carros).$'");
foreach (array_keys($manages) as $order => $name) {
    $forumId = FIRST_FORUM_ID + $order + 1;
    foreach (['phpbb_users', 'phpbb_user_group'] as $table) {
        $change = ['user_id' => (string) $forumId, 'username' => "'$name'", 'username_clean' => "'$name'", 'user_email' => "'$name@example.org'"];
        $columns = $database->query("SHOW COLUMNS FROM phpbb_baja.$table")->fetchAll(PDO::FETCH_COLUMN);
        $values = array_map(static fn(string $column): string => $change[$column] ?? "`$column`", $columns);
        $database->exec("DELETE FROM phpbb_baja.$table WHERE user_id = $forumId");
        $database->exec("INSERT INTO phpbb_baja.$table (`" . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $values) . " FROM phpbb_baja.$table WHERE user_id = " . MODEL_FORUM_ID);
    }
    $database->exec("INSERT INTO user (username, permissions, forum_user_id) VALUES ('$name', '', $forumId)");
    $database->prepare(
        'INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
         SELECT u.user_id, r.role_id, ?, ?, NOW() FROM user u JOIN role r ON r.code = ? WHERE u.username = ?'
    )->execute([$manages[$name][1], $manages[$name][2], $manages[$name][0], $name]);
}
echo 'made the events 13EP, 13B0, 13C1, 13M1, 13F1 and so on, for ' . implode(', ', array_keys($manages)) . "\n";
