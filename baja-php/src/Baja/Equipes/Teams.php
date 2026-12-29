<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * Changes the permanent teams of one program. Whether the person manages that
 * program is the caller's to check.
 *
 * A name changed here never changes the name that a car has in its event.
 */
final class Teams
{
    /**
     * @param string $program at the top of the tree (TopProgram)
     * @param array<string, mixed> $typed
     * @return int the team's id
     */
    public static function create(string $program, array $typed, Manager $by): int
    {
        $team = Fields::check(Kind::TEAM, $typed);
        return Change::run(static function () use ($program, $team, $by): int {
            self::lockCampus($team['campus_id']);
            if (TopProgram::tree()->topOf($program) !== $program) {
                throw new \LogicException("$program is not at the top.");
            }
            return Change::create(Kind::TEAM, ['program' => $program] + $team, $by->username);
        });
    }

    /**
     * @param array<string, mixed> $typed
     * @return string the new version
     */
    public static function save(string $program, int $id, array $typed, string $opened, Manager $by): string
    {
        $new = Fields::check(Kind::TEAM, $typed);
        return Change::run(static function () use ($program, $id, $new, $opened, $by): string {
            self::lockCampus($new['campus_id']);
            return Change::save(Kind::TEAM, $id, self::locked($program, $id), $new, $opened, $by->username);
        });
    }

    /** Only a team without cars. One that is over is made inactive. */
    public static function delete(string $program, int $id, Manager $by): void
    {
        Change::run(static function () use ($program, $id, $by): void {
            $team = self::locked($program, $id);
            if (Records::rows('SELECT 1 FROM equipe WHERE equipe_permanente_id = ? LIMIT 1', [$id]) !== []) {
                throw new Refused(Refused::RULE, 'Esta equipe tem carros. Em vez de apagar, desmarque "Ativa".');
            }
            Change::delete(Kind::TEAM, $id, $team, $by->username);
        });
    }

    /**
     * Locks a team of this program. One of another program is, for this
     * person, as if it did not exist.
     *
     * @return array<string, mixed>
     */
    public static function locked(string $program, int $id): array
    {
        $team = Records::locked(Kind::TEAM, $id);
        return $team !== null && $team['program'] === $program ? $team : throw new Refused(Refused::NOT_FOUND, 'Esta equipe não existe neste programa.');
    }

    private static function lockCampus(int $campusId): void
    {
        Schools::lockOfCampus($campusId);
        Records::locked(Kind::CAMPUS, $campusId) ?? throw Refused::invalid(['campus_id' => 'Este campus não existe mais.']);
    }
}
