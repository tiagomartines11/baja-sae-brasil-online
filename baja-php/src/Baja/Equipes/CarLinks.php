<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * Says which permanent team brought a car to an event. The link is optional,
 * and it is all that changes: not the car's name, not its scores. One team may
 * have several cars in the same event.
 */
final class CarLinks
{
    /**
     * Links a car to a team, moves it to another team, or takes the link away.
     *
     * @param string $program whose teams the person manages
     * @param ?int $seen the car's team on the person's screen; null for none
     * @param ?int $team the new one; null for none
     */
    public static function change(string $program, string $eventId, int $car, ?int $seen, ?int $team, string $user): void
    {
        Change::run(static function () use ($program, $eventId, $car, $seen, $team, $user): void {
            $row = Records::rows(
                'SELECT c.evento_id, c.equipe, c.equipe_permanente_id, e.programa_id
                 FROM equipe c JOIN evento e ON e.evento_id = c.evento_id WHERE c.evento_id = ? AND c.equipe_id = ? FOR UPDATE OF c FOR SHARE OF e',
                [$eventId, $car]
            )[0] ?? null;
            if ($row === null || TopProgram::tree()->topOf($row['programa_id']) !== $program) {
                throw new Refused(Refused::NOT_FOUND, "Não existe o carro $car em $eventId, ou o evento é de outro programa.");
            }
            $current = $row['equipe_permanente_id'] === null ? null : (int) $row['equipe_permanente_id'];
            if ($current === $team) {
                return;
            }
            if ($current !== $seen) {
                $last = History::last(Kind::CAR, History::carId($row['evento_id'], $car));
                throw new Refused(Refused::CONFLICT, ($last['by'] ?? 'Outra pessoa') . ' mudou a equipe deste carro enquanto a sua tela estava aberta. Nada foi mudado agora. Confira a equipe atual e tente de novo.');
            }
            // Also refuses a team of another program.
            $new = $team === null ? null : Teams::locked($program, $team);
            self::store($row['evento_id'], $car, $row['equipe'], $current, $current === null ? null : Records::find(Kind::TEAM, $current)['name'], $team, $new['name'] ?? null, $user);
        });
    }

    /**
     * Writes the link and the history: a move is two lines, one in the page of
     * each team. Call it with the car locked, and the new team checked.
     */
    public static function store(string $eventId, int $car, string $carName, ?int $from, ?string $fromName, ?int $to, ?string $toName, string $user): void
    {
        Records::rowsChanged('UPDATE equipe SET equipe_permanente_id = ? WHERE evento_id = ? AND equipe_id = ?', [$to, $eventId, $car]);
        $id = History::carId($eventId, $car);
        if ($from !== null) {
            History::add(Kind::CAR, $id, $from, History::UNLINKED, $user, self::line($carName, $from, $fromName), null);
        }
        if ($to !== null) {
            History::add(Kind::CAR, $id, $to, History::LINKED, $user, null, self::line($carName, $to, $toName));
        }
    }

    /**
     * What the history keeps of a link. The names too: they may change later.
     *
     * @return array<string, mixed>
     */
    public static function line(string $carName, int $team, ?string $teamName): array
    {
        return ['car_name' => $carName, 'team_id' => $team, 'team_name' => $teamName];
    }
}
