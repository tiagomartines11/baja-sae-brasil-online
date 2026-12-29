<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * Changes schools and their campuses.
 *
 * A school is shared by the programs. Whoever manages the teams of one program
 * may create a school, or add a campus to any. Changing or deleting one that
 * exists needs the same permission in EVERY program with a team there, because
 * it changes what all of them show.
 */
final class Schools
{
    /**
     * A school and its first campus, both or none: a school always has one.
     *
     * @param array<string, mixed> $school
     * @param array<string, mixed> $campus
     * @return int the school's id
     */
    public static function create(array $school, array $campus, Manager $by): int
    {
        $school = Fields::check(Kind::SCHOOL, $school);
        try {
            $campus = Fields::check(Kind::CAMPUS, $campus);
        } catch (Refused $problem) {
            throw Refused::invalid(self::ofCampus($problem->fields));
        }
        return Change::run(static function () use ($school, $campus, $by): int {
            $id = Change::create(Kind::SCHOOL, $school, $by->username);
            Change::create(Kind::CAMPUS, ['school_id' => $id] + $campus, $by->username);
            return $id;
        });
    }

    /**
     * @param array<string, mixed> $typed
     * @return string the new version
     */
    public static function save(int $id, array $typed, string $opened, Manager $by): string
    {
        $new = Fields::check(Kind::SCHOOL, $typed);
        return Change::run(static fn(): string => Change::save(Kind::SCHOOL, $id, self::mine(Kind::SCHOOL, $id, $by), $new, $opened, $by->username));
    }

    /** Only a school that nobody uses. Its campuses go with it. */
    public static function delete(int $id, Manager $by): void
    {
        Change::run(static function () use ($id, $by): void {
            $school = self::mine(Kind::SCHOOL, $id, $by);
            self::refuseIfUsed(Kind::SCHOOL, $id, 'Esta escola tem equipes. Em vez de apagar, desmarque "Ativa".');
            foreach (Records::rows('SELECT * FROM campus WHERE instituicao_id = ?', [$id]) as $row) {
                Change::delete(Kind::CAMPUS, (int) $row['campus_id'], Records::fromRow(Kind::CAMPUS, $row), $by->username);
            }
            Change::delete(Kind::SCHOOL, $id, $school, $by->username);
        });
    }

    /**
     * @param array<string, mixed> $typed
     * @return int the campus's id
     */
    public static function addCampus(int $schoolId, array $typed, Manager $by): int
    {
        $campus = Fields::check(Kind::CAMPUS, $typed);
        return Change::run(static function () use ($schoolId, $campus, $by): int {
            Records::locked(Kind::SCHOOL, $schoolId) ?? throw self::gone(Kind::SCHOOL);
            return Change::create(Kind::CAMPUS, ['school_id' => $schoolId] + $campus, $by->username);
        });
    }

    /**
     * @param array<string, mixed> $typed
     * @return string the new version
     */
    public static function saveCampus(int $id, array $typed, string $opened, Manager $by): string
    {
        $new = Fields::check(Kind::CAMPUS, $typed);
        return Change::run(static fn(): string => Change::save(Kind::CAMPUS, $id, self::mine(Kind::CAMPUS, $id, $by), $new, $opened, $by->username));
    }

    public static function deleteCampus(int $id, Manager $by): void
    {
        Change::run(static function () use ($id, $by): void {
            $campus = self::mine(Kind::CAMPUS, $id, $by);
            self::refuseIfUsed(Kind::CAMPUS, $id, 'Este campus tem equipes. Em vez de apagar, desmarque "Ativo".');
            if (count(Records::rows('SELECT campus_id FROM campus WHERE instituicao_id = ?', [$campus['school_id']])) === 1) {
                throw new Refused(Refused::RULE, 'Uma escola tem sempre pelo menos um campus. Mude os dados deste.');
            }
            Change::delete(Kind::CAMPUS, $id, $campus, $by->username);
        });
    }

    /** @return list<string> the programs with a team in this school (any of its campuses) or campus */
    public static function programsUsing(Kind $kind, int $id): array
    {
        return array_column(Records::rows(
            "SELECT DISTINCT t.programa_id FROM equipe_permanente t JOIN campus c ON c.campus_id = t.campus_id WHERE c.{$kind->idColumn()} = ? ORDER BY 1",
            [$id]
        ), 'programa_id');
    }

    /**
     * Keeps a campus's school as it is until the transaction ends. Every change
     * of a school, of its campuses and of who has a team there takes this lock
     * first, so "which programs use it?" can't change halfway.
     */
    public static function lockOfCampus(int $campusId): void
    {
        Records::rows('SELECT s.instituicao_id FROM instituicao s JOIN campus c ON c.instituicao_id = s.instituicao_id WHERE c.campus_id = ? FOR UPDATE', [$campusId]);
    }

    /**
     * Locks the record, and refuses whoever may not change it.
     *
     * @return array<string, mixed> the record
     */
    private static function mine(Kind $kind, int $id, Manager $by): array
    {
        if ($kind === Kind::CAMPUS) {
            self::lockOfCampus($id);
        }
        $record = Records::locked($kind, $id) ?? throw self::gone($kind);
        $programs = self::programsUsing($kind, $id);
        if (!$by->managesAll($programs)) {
            $others = array_values(array_filter($programs, static fn(string $program): bool => !$by->managesAll([$program])));
            throw new Refused(Refused::NOT_ALLOWED, 'Também há equipes de ' . implode(', ', $others) . ' aqui. Só quem cuida das equipes de todos esses programas pode mudar estes dados.');
        }
        return $record;
    }

    private static function refuseIfUsed(Kind $kind, int $id, string $message): void
    {
        if (self::programsUsing($kind, $id) !== []) {
            throw new Refused(Refused::RULE, $message);
        }
    }

    private static function gone(Kind $kind): Refused
    {
        return new Refused(Refused::NOT_FOUND, $kind === Kind::SCHOOL ? 'Esta escola não existe mais.' : 'Este campus não existe mais.');
    }

    /**
     * The new school's form has the fields of both: "campus_name" is the campus's.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private static function ofCampus(array $fields): array
    {
        return array_combine(array_map(static fn(string $field): string => "campus_$field", array_keys($fields)), $fields);
    }
}
