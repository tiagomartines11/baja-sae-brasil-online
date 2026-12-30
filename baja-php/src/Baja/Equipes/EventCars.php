<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * What the screen of an event's cars shows (/gestao/carros). Only reads.
 *
 * A car to be added comes filled in from an earlier one ("filled car"): as it
 * was in the team's last event, or in the event somebody chose to start from.
 * Everything can be changed before it is added.
 */
final class EventCars
{
    private const LATEST_FIRST = 'e.ano DESC, e.data_inicio DESC, e.evento_id DESC, c.equipe_id';

    /** @return ?array{id: string, title: string, year: ?int, finished: bool, test: bool, program: string} the program at the top */
    public static function event(string $eventId): ?array
    {
        $row = Records::rows('SELECT evento_id, titulo, ano, finalizado, teste, programa_id FROM evento WHERE evento_id = ?', [$eventId])[0] ?? null;
        return $row === null ? null : [
            'id' => $row['evento_id'],
            'title' => (string) $row['titulo'],
            'year' => $row['ano'] === null ? null : (int) $row['ano'],
            'finished' => (bool) $row['finalizado'],
            'test' => (bool) $row['teste'],
            'program' => TopProgram::tree()->topOf($row['programa_id']),
        ];
    }

    /** @return list<array<string, mixed>> schema EventCar, by number */
    public static function cars(string $eventId): array
    {
        return array_map(
            static fn(array $row): array => self::car((int) $row['equipe_id'], Records::fromRow(Kind::CAR, $row)),
            Records::rows('SELECT * FROM equipe WHERE evento_id = ? ORDER BY equipe_id', [$eventId])
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed> schema EventCar
     */
    public static function car(int $number, array $fields): array
    {
        return ['number' => $number, 'version' => Records::version($fields)] + $fields;
    }

    /**
     * The program's teams, by name, each with the cars of its last event
     * (never this one), ready to be added. A team that never had one comes
     * with a car made from the registry, without a number.
     *
     * An event the public doesn't see is skipped, as in sources(), and so is a test event.
     *
     * @param \Closure(string): bool $managesCars of this event
     * @return list<array<string, mixed>> schema CarTeam
     */
    public static function teams(string $program, string $eventId, \Closure $managesCars): array
    {
        $last = [];
        $maySee = [];
        $rows = Records::rows(
            'SELECT c.*, e.ativo FROM equipe c JOIN evento e ON e.evento_id = c.evento_id
             WHERE c.equipe_permanente_id IS NOT NULL AND e.teste = 0 AND c.evento_id <> ? ORDER BY ' . self::LATEST_FIRST,
            [$eventId]
        );
        foreach ($rows as $row) {
            if (!($maySee[$row['evento_id']] ??= (bool) $row['ativo'] || $managesCars($row['evento_id']))) {
                continue;
            }
            $cars = $last[$row['equipe_permanente_id']] ?? [];
            if ($cars === [] || $cars[0]['evento_id'] === $row['evento_id']) {
                $last[$row['equipe_permanente_id']][] = $row;
            }
        }
        return array_map(static function (array $team) use ($last): array {
            $id = (int) $team['equipe_permanente_id'];
            $new = [
                'event' => null, 'number' => null,
                'name' => $team['nome'], 'short_name' => $team['nome_curto'],
                'school' => $team['school'], 'short_school' => $team['short_school'],
                'city' => $team['cidade'], 'state' => self::stateOf($team), 'team_id' => $id,
            ];
            return [
                'id' => $id,
                'name' => $team['nome'],
                'active' => (bool) $team['ativo'],
                'school' => $team['school'],
                // Said only when there is more than one to tell apart.
                'campus' => (int) $team['campuses'] > 1 ? $team['campus'] : null,
                'city' => $team['cidade'],
                'last_cars' => isset($last[$id]) ? array_map(static fn(array $row): array => self::filled($row, $team), $last[$id]) : [$new],
            ];
        }, self::teamsWithPlace($program));
    }

    /**
     * The events whose cars can be the start of this one's: of the same
     * program or its regions, and with cars. One the public doesn't see is
     * only for who manages its cars. Never a test event.
     *
     * @param \Closure(string): bool $managesCars of this event
     * @return list<array{id: string, title: string, year: ?int, cars: int}> the latest first
     */
    public static function sources(string $program, string $eventId, \Closure $managesCars): array
    {
        $programs = [$program, ...TopProgram::tree()->descendantsOf($program)];
        $rows = Records::rows(
            'SELECT e.evento_id, e.titulo, e.ano, e.ativo, COUNT(*) AS cars FROM evento e JOIN equipe c ON c.evento_id = e.evento_id
             WHERE e.evento_id <> ? AND e.teste = 0 AND e.programa_id IN (' . implode(', ', array_fill(0, count($programs), '?')) . ')
             GROUP BY e.evento_id ORDER BY e.ano DESC, e.data_inicio DESC, e.evento_id DESC',
            [$eventId, ...$programs]
        );
        return array_map(static fn(array $row): array => [
            'id' => $row['evento_id'],
            'title' => (string) $row['titulo'],
            'year' => $row['ano'] === null ? null : (int) $row['ano'],
            'cars' => (int) $row['cars'],
        ], array_values(array_filter($rows, static fn(array $row): bool => (bool) $row['ativo'] || $managesCars($row['evento_id']))));
    }

    /** @return list<array<string, mixed>> schema FilledCar: an event's cars, to be added to another, by number */
    public static function toRepeat(string $program, string $fromEvent): array
    {
        $teams = array_column(self::teamsWithPlace($program), null, 'equipe_permanente_id');
        return array_map(
            static fn(array $row): array => self::filled($row, $teams[$row['equipe_permanente_id'] ?? 0] ?? null),
            Records::rows('SELECT * FROM equipe WHERE evento_id = ? ORDER BY equipe_id', [$fromEvent])
        );
    }

    /**
     * @param array<string, mixed> $row of the table `equipe`
     * @param ?array<string, mixed> $team of teamsWithPlace()
     * @return array<string, mixed> schema FilledCar
     */
    private static function filled(array $row, ?array $team): array
    {
        $car = array_diff_key(Records::fromRow(Kind::CAR, $row), ['present' => 0, 'disqualified' => 0]);
        // Many old cars have the region in place of the state, and "SE" is both.
        // The campus knows. Without one, only a real state is repeated.
        $isState = in_array($car['state'], [...Fields::STATES, Fields::ABROAD], true);
        $car['state'] = ($team === null ? null : self::stateOf($team)) ?? ($isState ? $car['state'] : null);
        return ['event' => $row['evento_id'], 'number' => (int) $row['equipe_id']] + $car;
    }

    private static function stateOf(array $team): ?string
    {
        return $team['pais'] === 'BR' ? $team['estado'] : Fields::ABROAD;
    }

    /** @return list<array<string, mixed>> */
    private static function teamsWithPlace(string $program): array
    {
        return Records::rows(
            'SELECT t.equipe_permanente_id, t.nome, t.nome_curto, t.ativo, c.nome AS campus, c.cidade, c.estado, c.pais,
                    i.nome AS school, i.nome_curto AS short_school,
                    (SELECT COUNT(*) FROM campus other WHERE other.instituicao_id = i.instituicao_id) AS campuses
             FROM equipe_permanente t JOIN campus c ON c.campus_id = t.campus_id JOIN instituicao i ON i.instituicao_id = c.instituicao_id
             WHERE t.programa_id = ? ORDER BY t.nome, t.equipe_permanente_id',
            [$program]
        );
    }
}
