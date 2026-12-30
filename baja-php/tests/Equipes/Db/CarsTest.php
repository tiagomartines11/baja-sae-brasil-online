<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Equipes\CarLinks;
use Baja\Equipes\Cars;
use Baja\Equipes\EventCars;
use Baja\Equipes\History;
use Baja\Equipes\Import\Registry;
use Baja\Equipes\Records;
use Baja\Equipes\Refused;
use Baja\Evento\EventLocked;
use Baja\Tests\Support\WritableTestDatabase;

/**
 * The rules of the cars of an event (Baja\Equipes\Cars) and what a new one
 * comes filled in with (EventCars). EventCarsApiTest has who may do what.
 *
 * The event is 96BR, with cars 1 to 3 (EquipesDbTestCase). RbacDbTestCase
 * gives it a prova, ZZA.
 */
final class CarsTest extends EquipesDbTestCase
{
    /** What the form of a new car sends, with only what matters to the test changed. */
    private static function car(int $number, array $changes = []): array
    {
        return $changes + [
            'number' => $number, 'name' => "Carro $number", 'short_name' => null, 'school' => 'Universidade de Lá', 'short_school' => null,
            'city' => 'Lá', 'state' => 'SP', 'team_id' => null, 'present' => true,
        ];
    }

    /** Changes some fields of a car, as a person does who has just opened it. */
    private static function change(int $number, array $changes, string $event = '96BR'): string
    {
        $stored = Cars::find($event, $number);
        return Cars::save($event, $number, $changes + $stored, Records::version($stored), 'ana');
    }

    private function finish(string $event = '96BR'): void
    {
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '$event'");
    }

    private function score(int $car, string $values = '{"NOTA": 7}', string $prova = 'ZZA'): void
    {
        $this->con->prepare('INSERT INTO input (evento_id, prova_id, equipe_id, dados) VALUES (?, ?, ?, ?)')->execute(['96BR', $prova, $car, $values]);
    }

    /** @return list<int> */
    private function numbers(string $event = '96BR'): array
    {
        return array_column(EventCars::cars($event), 'number');
    }

    // ---- Adding --------------------------------------------------------------

    /** Two cars of one team and one without a team, together. Each one's history says who added it. */
    public function testAddingSeveralCars(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        Cars::add('96BR', [self::car(10, ['team_id' => $team]), self::car(11, ['team_id' => $team]), self::car(12, ['present' => false, 'state' => 'EX', 'city' => null])], 'ana');

        $this->assertSame([1, 2, 3, 10, 11, 12], $this->numbers());
        $this->assertSame([$team, $team, null], [$this->teamOfCar('96BR', 10), $this->teamOfCar('96BR', 11), $this->teamOfCar('96BR', 12)]);
        $last = Cars::find('96BR', 12);
        $this->assertSame(['Carro 12', 'EX', null, false, false], [$last['name'], $last['state'], $last['city'], $last['present'], $last['disqualified']]);
        $this->assertSame([['carro', '96BR/10', 'criar', 'ana'], ['carro', '96BR/10', 'vincular', 'ana']], array_slice($this->history(), -5, 2));
        // The page of the team shows the car's link, and not the rest of its life.
        $this->assertSame(['vincular', 'vincular', 'criar'], array_column(History::ofTeam($team), 'action'));
    }

    /**
     * One wrong car stops all of them, and every problem is said at once, with
     * the car's place in the list: "2.number" is the third car's number.
     */
    public function testOneWrongCarStopsAllOfThem(): void
    {
        [, $campus] = $this->newSchool();
        $ofAnotherProgram = $this->newTeam($campus, ['name' => 'Aero'], 'AERO');
        $refused = $this->assertRefused(Refused::INVALID, fn() => Cars::add('96BR', [
            self::car(20), self::car(3), self::car(20), self::car(0), self::car(1000), self::car(21, ['name' => ' ', 'state' => 'XX']), self::car(22, ['team_id' => $ofAnotherProgram]), self::car(23, ['name' => 'Bajał']),
        ], 'ana'));
        $wrong = array_keys($refused->fields);
        sort($wrong);
        $this->assertSame(['1.number', '2.number', '3.number', '4.number', '5.name', '5.state', '6.team_id', '7.name'], $wrong);
        $this->assertSame('O número 3 já é de Baja Cá neste evento.', $refused->fields['1.number']);
        $this->assertStringContainsString('ł', $refused->fields['7.name'], 'a letter the table can\'t hold is said, not replaced');
    }

    // ---- What comes filled in --------------------------------------------------

    /**
     * A team comes back with the names, the school and the number of its last
     * event, whatever the registry calls it. When it brought two cars, both
     * are offered.
     */
    public function testATeamComesFilledInFromItsLastEvent(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus, ['name' => 'Nome no Cadastro']);
        $new = $this->newTeam($campus, ['name' => 'Nunca Veio', 'short_name' => 'NV']);
        // 96SU is older than 96BR here.
        $this->con->exec("UPDATE evento SET ano = 2098 WHERE evento_id = '96SU'");
        foreach ([['96BR', 1], ['96BR', 2], ['96SU', 1]] as [$event, $car]) {
            CarLinks::change('BAJA', $event, $car, null, $team, 'ana');
        }

        $teams = array_column(EventCars::teams('BAJA', '96SE', static fn(): bool => true), 'last_cars', 'id');
        $this->assertSame([['96BR', 1, 'Baja Lá'], ['96BR', 2, 'Baja Lá 2']], array_map(static fn(array $car): array => [$car['event'], $car['number'], $car['name']], $teams[$team]));
        // The cars of 96BR are "S", a region. The campus knows the state.
        $this->assertSame(['Escola do evento', 'SP'], [$teams[$team][0]['school'], $teams[$team][0]['state']]);
        // In 96BR itself, "the last event" is the one before.
        $this->assertSame(['96SU'], array_column(array_column(EventCars::teams('BAJA', '96BR', static fn(): bool => true), 'last_cars', 'id')[$team], 'event'));
        // Without any event, from the registry, and somebody has to choose the number.
        $this->assertSame([['event' => null, 'number' => null, 'name' => 'Nunca Veio', 'short_name' => 'NV', 'school' => 'Universidade de Lá', 'short_school' => null, 'city' => 'Lá', 'state' => 'SP', 'team_id' => $new]], $teams[$new]);
    }

    /** All the cars of another event, with a team or without. A region in place of the state is left out. */
    public function testRepeatingAnotherEvent(): void
    {
        [, $campus] = $this->newSchool();
        CarLinks::change('BAJA', '96BR', 1, null, $team = $this->newTeam($campus), 'ana');
        $cars = EventCars::toRepeat('BAJA', '96BR');
        $this->assertSame([[1, $team, 'SP'], [2, null, null], [3, null, null]], array_map(static fn(array $car): array => [$car['number'], $car['team_id'], $car['state']], $cars));

        // They can be added as they came: to an event where the numbers are free.
        Cars::add('96SE', array_map(static fn(array $car): array => array_diff_key($car, ['event' => 0]) + ['present' => true], $cars), 'ana');
        $this->assertSame([1, 2, 3], $this->numbers('96SE'));
        $this->assertSame($team, $this->teamOfCar('96SE', 1));
    }

    /** The events offered: of the program and its regions, never of another one. A hidden one only for who manages it. */
    public function testWhichEventsCanBeRepeated(): void
    {
        $this->con->exec("UPDATE evento SET ativo = 1 WHERE evento_id IN ('96BR', '96AR')");
        $this->con->exec("UPDATE evento SET ativo = 0 WHERE evento_id = '96SU'");
        $offered = static fn(bool $managesAll): array => array_values(array_intersect(['96BR', '96SU', '96SE', '96AR'], array_column(EventCars::sources('BAJA', '96SE', static fn(): bool => $managesAll), 'id')));
        $this->assertSame(['96BR'], $offered(false));
        $this->assertSame(['96BR', '96SU'], $offered(true));
    }

    // ---- Changing --------------------------------------------------------------

    public function testChangingACarAndItsHistory(): void
    {
        self::change(1, ['name' => 'Baja Lá 1', 'present' => false]);
        self::change(1, ['disqualified' => true]);
        $history = History::ofCar('96BR', 1);
        $this->assertSame([['field' => 'disqualified', 'before' => 'não', 'after' => 'sim']], $history[0]['changes']);
        $this->assertSame([['field' => 'name', 'before' => 'Baja Lá', 'after' => 'Baja Lá 1'], ['field' => 'present', 'before' => 'sim', 'after' => 'não']], $history[1]['changes']);
        // Saving what is already there is not a change.
        self::change(1, []);
        $this->assertCount(2, History::ofCar('96BR', 1));
    }

    /**
     * SITUATION: an old car has "S" for a state and two spaces in its name.
     * EXPECTED: it can be marked as absent, and both stay as they are. Only
     * what the person types is checked.
     */
    public function testWhatWasNotTouchedIsNotChecked(): void
    {
        $this->con->exec("UPDATE equipe SET equipe = 'Baja  Lá ', estado = 'T1' WHERE evento_id = '96BR' AND equipe_id = 1");
        self::change(1, ['present' => false]);
        $row = $this->rows("SELECT equipe, estado, presente, equipe_curto FROM equipe WHERE evento_id = '96BR' AND equipe_id = 1")[0];
        $this->assertSame(['Baja  Lá ', 'T1', 0, null], [$row['equipe'], $row['estado'], (int) $row['presente'], $row['equipe_curto']]);
        $this->assertRefused(Refused::INVALID, static fn() => self::change(1, ['state' => 'T2']));
    }

    /** The team can be chosen here too. The name in the event stays, and both teams' pages say what happened. */
    public function testChangingTheTeam(): void
    {
        [, $campus] = $this->newSchool();
        [$one, $other] = [$this->newTeam($campus), $this->newTeam($campus, ['name' => 'Baja Outra'])];
        self::change(1, ['team_id' => $one]);
        self::change(1, ['team_id' => $other]);
        $this->assertSame('Baja Lá', Cars::find('96BR', 1)['name']);
        $this->assertSame(['desvincular', 'vincular', 'criar'], array_column(History::ofTeam($one), 'action'));
        $this->assertSame([['vincular', 'Baja Outra'], ['desvincular', 'Baja Lá'], ['vincular', 'Baja Lá']], array_map(static fn(array $line): array => [$line['action'], $line['team']], History::ofCar('96BR', 1)));

        $aero = $this->newTeam($campus, ['name' => 'Aero'], 'AERO');
        $this->assertSame(['team_id'], array_keys($this->assertRefused(Refused::INVALID, static fn() => self::change(1, ['team_id' => $aero]))->fields));
    }

    /** Two people have the same car open. The second is told, and saves over it only by saving again. */
    public function testTwoPeopleAtOnce(): void
    {
        $opened = Cars::find('96BR', 1);
        self::change(1, ['city' => 'Outra']);
        $refused = $this->assertRefused(Refused::CONFLICT, static fn() => Cars::save('96BR', 1, ['name' => 'Nome'] + $opened, Records::version($opened), 'bia'));
        $this->assertStringContainsString('ana', $refused->getMessage());
        Cars::save('96BR', 1, ['name' => 'Nome'] + $opened, Records::version($refused->stored), 'bia');
        $this->assertSame(['Nome', 'Cidade'], [Cars::find('96BR', 1)['name'], Cars::find('96BR', 1)['city']]);
    }

    // ---- A finished event --------------------------------------------------------

    /** Nothing of a car changes any more. Choosing its team still does: it changes no result. */
    public function testAfterTheEventEndsOnlyTheTeamChanges(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        $this->con->exec("INSERT INTO equipe_historico (tipo, registro_id, acao, user, antes, depois, motivo) VALUES ('carro', '96BR/1', 'salvar', 'ana', '{}', '{}', 'Recurso negado')");
        $this->finish();
        $before = Cars::find('96BR', 1);
        foreach ([
            static fn() => Cars::add('96BR', [self::car(9)], 'ana'),
            static fn() => self::change(1, ['disqualified' => true]),
            static fn() => self::change(1, ['name' => 'Outro', 'team_id' => $team]),
            static fn() => Cars::delete('96BR', 3, 'ana'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('it was allowed');
            } catch (EventLocked) {
                $this->assertSame($before, Cars::find('96BR', 1));
            }
        }
        $this->assertNull(Cars::find('96BR', 9));
        $this->assertNotNull(Cars::find('96BR', 3));

        self::change(1, ['team_id' => $team]);
        $this->assertSame($team, Cars::find('96BR', 1)['team_id']);
        $this->assertSame([null, 'Recurso negado'], array_column(History::ofCar('96BR', 1), 'reason'), 'the old lines keep why');
    }

    // ---- Deleting ----------------------------------------------------------------

    /** Each thing that a car can have in an event keeps it there, and is said. */
    public function testACarWithAnythingInTheEventIsNotDeleted(): void
    {
        $this->score(1);
        $this->con->exec("INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, equipe2_id, winner) VALUES ('96BR', 'ZZA', 1, 'F', '2', '1', NULL)");
        $this->con->exec("INSERT INTO senha (evento_id, fila_id, senha, equipe_id) VALUES ('96BR', 1, 1, 3)");
        try {
            foreach ([[1, 'notas em Prova de teste; partidas em chaves'], [2, 'partidas em chaves'], [3, 'senhas de fila']] as [$car, $has]) {
                $refused = $this->assertRefused(Refused::RULE, static fn() => Cars::delete('96BR', $car, 'ana'));
                $this->assertSame("Este carro não pode ser apagado, porque tem $has. Se ele não veio, marque como ausente.", $refused->getMessage());
            }
            $this->con->exec("DELETE FROM tournament WHERE evento_id = '96BR'");
            $this->con->exec("INSERT INTO contagem_volta (evento_id, prova_id, equipe_numero, numero_volta, ts_ms) VALUES ('96BR', 'ZZA', 2, 1, 1)");
            $this->con->exec("INSERT INTO contagem_ocorrencia (evento_id, prova_id, tipo, equipe_numero, ts_ms, criado_em_ms) VALUES ('96BR', 'ZZA', 'nota', 2, 1, 1)");
            $this->assertSame(['voltas contadas', 'ocorrências na contagem de voltas'], Cars::keptBy('96BR', 2));
        } finally {
            foreach (['senha', 'contagem_ocorrencia', 'contagem_volta'] as $table) {
                $this->con->exec("DELETE FROM $table WHERE evento_id = '96BR'");
            }
        }
        // Marking it as absent is always possible, and its scores stay.
        self::change(1, ['present' => false]);
        $this->assertCount(1, $this->rows("SELECT 1 FROM input WHERE evento_id = '96BR' AND equipe_id = 1"));
    }

    /** One added by mistake goes away. Its number is free again, for a car that starts from nothing. */
    public function testDeletingACarAddedByMistake(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        self::change(3, ['team_id' => $team]);
        $this->assertSame([], Cars::delete('96BR', 3, 'ana'));
        $this->assertSame([1, 2], $this->numbers());
        $this->assertSame('desvincular', History::ofTeam($team)[0]['action']);

        // The import leaves alone a car whose team a person took away. This is another car.
        Cars::add('96BR', [self::car(3)], 'ana');
        self::change(3, ['city' => 'Outra']);
        $this->assertArrayNotHasKey('96BR/3', Registry::read(toChange: false)->lastActions);
    }

    /** The import still knows that a person took the team away, after the car changed in other ways. */
    public function testTheImportStillSeesAnUnlinkedCar(): void
    {
        [, $campus] = $this->newSchool();
        self::change(1, ['team_id' => $this->newTeam($campus)]);
        self::change(1, ['team_id' => null]);
        self::change(1, ['present' => false]);
        $this->assertSame(History::UNLINKED, Registry::read(toChange: false)->lastActions['96BR/1']);
    }

    /**
     * SITUATION: a prova made only of other provas' positions stores an empty
     * entry for every car, by itself.
     * EXPECTED: that is not a score. The car can be deleted, and the prova is
     * to be worked out again without it. With something typed, it is a score.
     */
    public function testAnEntryNobodyTypedIsNotAScore(): void
    {
        $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96BR', 'ZZD', 'Derivada', '{\"posicoes\": {\"P\": {\"prova\": \"ZZA\", \"var\": \"X\"}}, \"pontos\": {\"D\": \"\$P\"}}')");
        $this->score(1, '{}', 'ZZD');
        $this->score(2, '{"X": 1}', 'ZZD');
        $this->assertSame([], Cars::keptBy('96BR', 1));
        $this->assertSame(['notas em Derivada'], Cars::keptBy('96BR', 2));
        $this->assertSame(['ZZD'], Cars::delete('96BR', 1, 'ana'));
        $this->assertSame(1, (int) $this->rows("SELECT pedido - feito AS waiting FROM recalculo WHERE evento_id = '96BR' AND prova_id = 'ZZD'")[0]['waiting']);
        // The same empty entry in a normal prova is one that a judge, or the lap counting, made.
        $this->score(3, '{}');
        $this->assertSame(['notas em Prova de teste'], Cars::keptBy('96BR', 3));
    }

    /**
     * SITUATION: a judge saves car 1's first score at the moment somebody
     * deletes the car.
     * EXPECTED: the deletion waits for the judge, sees the score and is
     * refused. No score is ever lost with its car.
     *
     * The deletion is another PHP process with its own connection
     * (Support/delete-car.php), because this one is busy being the judge.
     */
    public function testDeletingWhileAJudgeSaves(): void
    {
        $judge = WritableTestDatabase::separatePdo();
        $judge->beginTransaction();
        $judge->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados) VALUES ('96BR', 'ZZA', 1, '{\"NOTA\": 7}')");
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/Support/delete-car.php', '96BR', '1'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertSame("ready\n", fgets($pipes[1]), (string) (feof($pipes[1]) ? stream_get_contents($pipes[2]) : ''));
        usleep(300_000); // it is waiting now, or, were there no lock, it would be done
        stream_set_blocking($pipes[1], false);
        $this->assertSame('', (string) stream_get_contents($pipes[1]), 'it did not wait for the judge');
        stream_set_blocking($pipes[1], true);
        $judge->commit();
        $this->assertSame('rule', stream_get_contents($pipes[1]));
        proc_close($process);
        $this->assertContains(1, $this->numbers());
    }
}
