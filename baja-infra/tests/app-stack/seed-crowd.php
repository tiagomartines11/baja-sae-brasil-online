<?php
declare(strict_types=1);

/**
 * Makes one of the made-up events as big as a real one, to see and measure the
 * pages of the allocation with it. After the browser tests, or `stack.sh volunteers`:
 *
 *     stack.sh crowd
 *
 * The event "Quadro de computador" then has 300 people more, and 36 activities
 * in six areas that ask for 252 people on each of its three days. The selection
 * runs and is published as HR would do it, for 280 people. Then one place in
 * twelve is taken away: on each day some places are empty, and some people free.
 *
 * Log in as vol-rh-computador. The next run of the browser tests starts from
 * nothing again, and it is gone.
 *
 * The people are put straight into the database: through the pages it would
 * take minutes. Nobody here is real: their surnames are parts of a car.
 */

use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli' || getenv('BAJA_APP_STACK') !== '1') {
    fwrite(STDERR, "Only for the test stack (stack.sh).\n");
    exit(2);
}
require '/var/www/html/vendor/autoload.php';
date_default_timezone_set('America/Sao_Paulo');
if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
    fwrite(STDERR, $why . "\n");
    exit(2);
}

const PROGRAM = 'BAJA';
/** 20 first names and 15 surnames: 300 people with a name each. */
const FIRST = ['Ada', 'Beto', 'Cora', 'Davi', 'Elis', 'Fabi', 'Gael', 'Hana', 'Igor', 'Jade', 'Kaio', 'Lia', 'Mila', 'Nilo', 'Olga', 'Pilar', 'Raul', 'Sara', 'Tito', 'Uma'];
const LAST = ['Amortecedor', 'Bandeja', 'Cubo', 'Diferencial', 'Embreagem', 'Farol', 'Gaiola', 'Homocinética', 'Injetor', 'Junta', 'Lanterna', 'Manga de Eixo', 'Pistão', 'Radiador', 'Volante'];
const AREAS = ['Motor', 'Freios', 'Chassi', 'Elétrica', 'Logística', 'Cronometragem'];
/** Places of each activity on each day. */
const PLACES = 7;
/** How many people the event takes. */
const LIMIT = 280;

$db = new Banco(WritableTestDatabase::propel());
$s = new Servicos($db, new Baja\Rbac\SystemClock());
$campaign = (int) $db->valor("SELECT campanha_id FROM voluntario_campanha WHERE codigo = 'teste-aloca-quadro-computador'");
$round = (int) $db->valor("SELECT rodada_id FROM voluntario_rodada WHERE campanha_id = ?", [$campaign]);
$event = $db->valor('SELECT evento_id FROM voluntario_rodada WHERE rodada_id = ?', [$round]);
if ($round === 0 || (int) $db->valor("SELECT COUNT(*) FROM pessoa_email WHERE email LIKE 'multidao%'") > 0) {
    fwrite(STDERR, "The event is not there, or has its crowd already. Run the browser tests, or `stack.sh volunteers`, first.\n");
    exit(2);
}
$now = date('Y-m-d H:i:s');
$days = array_map(static fn(int $n): string => (new DateTimeImmutable("+$n days"))->format('Y-m-d'), [60, 61, 62]);
$rank = (int) $db->valor("SELECT cargo_id FROM cargo WHERE programa_id = ? AND codigo = 'assessor'", [PROGRAM]);
$hr = UserQuery::create()->findOneByUsername('superadmin');

$db->transacao(static function () use ($db, $s, $campaign, $round, $event, $now, $days, $rank, $hr): void {
    // ---- 6 areas, with 5 activities under each, and the places of each day
    $activities = [];
    foreach (AREAS as $a => $area) {
        $above = [null, null];
        foreach ([$area, ...array_map(static fn(int $n): string => "$area, posto $n", range(1, 5))] as $n => $name) {
            $catalogue = $db->inserir('atividade_catalogo', ['programa_id' => PROGRAM, 'parent_id' => $above[0], 'codigo' => "multidao-$a-$n", 'nome' => $name, 'ordem' => 100 + $a * 10 + $n]);
            $activities[] = $activity = $db->inserir('voluntario_atividade', ['rodada_id' => $round, 'evento_id' => $event, 'parent_id' => $above[1], 'atividade_catalogo_id' => $catalogue, 'ordem' => 100 + $a * 10 + $n]);
            $above = $n === 0 ? [$catalogue, $activity] : $above;
        }
    }
    foreach ($days as $day) {
        foreach ($activities as $activity) {
            $line = $db->inserir('voluntario_demanda', ['rodada_id' => $round, 'dia' => $day, 'quantidade' => PLACES, 'criado_em' => $now]);
            $db->inserir('voluntario_demanda_atividade', ['demanda_id' => $line, 'ordem' => 1, 'atividade_id' => $activity]);
        }
    }

    // ---- 300 people who asked for two activities. One in five cannot come on one of the days
    for ($i = 0; $i < count(FIRST) * count(LAST); $i++) {
        $name = FIRST[$i % count(FIRST)] . ' ' . LAST[intdiv($i, count(FIRST))];
        $person = $s->pessoas->criar(['nome' => $name, 'telefone' => sprintf('11 90000-%04d', $i)], 'manual');
        $db->inserir('pessoa_email', ['pessoa_id' => $person, 'email' => "multidao$i@exemplo.invalid", 'principal' => 1, 'criado_em' => $now]);
        $db->inserir('pessoa_cargo', ['pessoa_id' => $person, 'cargo_id' => $rank, 'inicio' => '2020-01-01', 'motivo' => 'Teste', 'criado_em' => $now]);
        $db->inserir('voluntario_cadastro', ['pessoa_id' => $person, 'programa_id' => PROGRAM, 'estado' => 'aprovado', 'origem' => 'pessoa', 'enviado_em' => $now, 'criado_em' => $now]);
        $signup = $db->inserir('voluntario_inscricao', ['campanha_id' => $campaign, 'pessoa_id' => $person, 'estado' => 'enviada', 'origem' => 'inscricao', 'enviada_em' => $now, 'criado_em' => $now]);
        $candidacy = $db->inserir('voluntario_candidatura', ['inscricao_id' => $signup, 'rodada_id' => $round, 'estado' => 'inscrito', 'criado_em' => $now]);
        foreach ($i % 5 === 0 ? array_diff_key($days, [intdiv($i, 5) % 3 => 0]) : $days as $day) {
            $db->inserir('voluntario_disponibilidade', ['candidatura_id' => $candidacy, 'inicio' => "$day 00:00:00", 'fim' => (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d 00:00:00')]);
        }
        foreach ([1, 2] as $order) {
            $db->inserir('voluntario_preferencia', ['candidatura_id' => $candidacy, 'atividade_id' => $activities[($i * 7 + $order * 13) % count($activities)], 'ordem' => $order]);
        }
    }

    // ---- As if its result had never been published: the selection runs with everybody
    $db->executar('DELETE a FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ?', [$round]);
    $db->executar("UPDATE voluntario_candidatura SET estado = 'inscrito' WHERE rodada_id = ?", [$round]);
    $db->executar('UPDATE voluntario_rodada SET resultado_publicado_em = NULL, resultado_publicado_por = NULL, limite_pessoas = ? WHERE rodada_id = ?', [LIMIT, $round]);
    $selection = $s->selecoes->rodar($round, $hr);
    $s->selecoes->aprovar($selection, $hr, $s->selecoes->ler($selection, $hr)['impressao']);
    $s->publicacao->publicar($round, $hr);
    $db->executar('DELETE a FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND MOD(a.alocacao_id, 12) = 0', [$round]);
});
echo json_encode(['round' => $round, 'day' => $days[0], 'login' => 'vol-rh-computador']), "\n";
