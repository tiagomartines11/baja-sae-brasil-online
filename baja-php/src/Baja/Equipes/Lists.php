<?php
declare(strict_types=1);

namespace Baja\Equipes;

/** What the registry's screens show. Only reads. The cars of a test event are in none of it. */
final class Lists
{
    /**
     * The teams of a program, by name.
     *
     * @return list<array<string, mixed>> schema TeamSummary
     */
    public static function teams(string $program): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['equipe_permanente_id'],
            'name' => $row['nome'],
            'short_name' => $row['nome_curto'],
            'campus_id' => (int) $row['campus_id'],
            'active' => (bool) $row['ativo'],
            'cars' => (int) $row['cars'],
            'events' => (int) $row['events'],
            'first_year' => $row['first_year'] === null ? null : (int) $row['first_year'],
            'last_year' => $row['last_year'] === null ? null : (int) $row['last_year'],
        ], Records::rows(
            'SELECT t.equipe_permanente_id, t.nome, t.nome_curto, t.campus_id, t.ativo,
                    COUNT(c.equipe_id) AS cars, COUNT(DISTINCT c.evento_id) AS events, MIN(e.ano) AS first_year, MAX(e.ano) AS last_year
             FROM equipe_permanente t
             LEFT JOIN (equipe c JOIN evento e ON e.evento_id = c.evento_id AND e.teste = 0) ON c.equipe_permanente_id = t.equipe_permanente_id
             WHERE t.programa_id = ?
             GROUP BY t.equipe_permanente_id ORDER BY t.nome, t.equipe_permanente_id',
            [$program]
        ));
    }

    /**
     * Every school, by name, with its campuses: they are of all the programs.
     *
     * @return list<array<string, mixed>> schema School
     */
    public static function schools(Manager $viewer): array
    {
        $programs = $teams = [];
        foreach (Records::rows('SELECT campus_id, programa_id, COUNT(*) AS teams FROM equipe_permanente GROUP BY campus_id, programa_id ORDER BY programa_id') as $row) {
            $programs[$row['campus_id']][] = $row['programa_id'];
            $teams[$row['campus_id']] = ($teams[$row['campus_id']] ?? 0) + (int) $row['teams'];
        }
        // As Schools::programsUsing(), for all of them at once.
        $use = static fn(array $programs): array => [
            'programs' => $programs,
            'can_change' => $viewer->managesAll($programs),
        ];
        $campuses = [];
        foreach (Records::rows('SELECT * FROM campus ORDER BY nome, campus_id') as $row) {
            $id = (int) $row['campus_id'];
            $campus = Records::fromRow(Kind::CAMPUS, $row);
            $campuses[$row['instituicao_id']][] = ['id' => $id, 'version' => Records::version($campus)]
                + array_diff_key($campus, ['school_id' => 0]) + ['teams' => $teams[$id] ?? 0] + $use($programs[$id] ?? []);
        }
        return array_map(static function (array $row) use ($campuses, $use): array {
            $school = Records::fromRow(Kind::SCHOOL, $row);
            $own = $campuses[$row['instituicao_id']] ?? [];
            $all = array_values(array_unique(array_merge(...array_column($own, 'programs'))));
            sort($all);
            return ['id' => (int) $row['instituicao_id'], 'version' => Records::version($school)] + $school + ['campuses' => $own] + $use($all);
        }, Records::rows('SELECT * FROM instituicao ORDER BY nome, instituicao_id'));
    }

    /**
     * One team, to be changed.
     *
     * @return ?array<string, mixed> schema Team; null when this program has none with this id
     */
    public static function team(string $program, int $id): ?array
    {
        $team = Records::find(Kind::TEAM, $id);
        return $team === null || $team['program'] !== $program ? null
            : ['id' => $id, 'version' => Records::version($team)] + array_diff_key($team, ['program' => 0]);
    }

    /** @return list<array<string, mixed>> schema TeamCar: the cars of a team, the latest event first */
    public static function carsOf(int $teamId): array
    {
        return self::cars('c.equipe_permanente_id = ?', [$teamId]);
    }

    /**
     * The cars without a team, in the events of this program and of the
     * programs under it.
     *
     * @return list<array<string, mixed>> schema TeamCar
     */
    public static function unlinkedCars(string $program): array
    {
        $programs = [$program, ...TopProgram::tree()->descendantsOf($program)];
        return self::cars('c.equipe_permanente_id IS NULL AND e.programa_id IN (' . implode(', ', array_fill(0, count($programs), '?')) . ')', $programs);
    }

    /**
     * @param list<mixed> $values
     * @return list<array<string, mixed>>
     */
    private static function cars(string $where, array $values): array
    {
        return array_map(static fn(array $row): array => [
            'event' => ['id' => $row['evento_id'], 'title' => (string) $row['titulo'], 'year' => $row['ano'] === null ? null : (int) $row['ano']],
            'car' => (int) $row['equipe_id'],
            // As they were in that event, whatever the registry says today.
            'name' => $row['equipe'],
            'school' => $row['escola'],
            'city' => $row['cidade'],
            'state' => $row['estado'],
        ], Records::rows(
            "SELECT c.evento_id, c.equipe_id, c.equipe, c.escola, c.cidade, c.estado, e.titulo, e.ano
             FROM equipe c JOIN evento e ON e.evento_id = c.evento_id AND e.teste = 0 WHERE $where
             ORDER BY e.ano DESC, e.data_inicio DESC, e.evento_id DESC, c.equipe_id",
            $values
        ));
    }
}
