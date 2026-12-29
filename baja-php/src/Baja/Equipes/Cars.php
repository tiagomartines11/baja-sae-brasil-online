<?php
declare(strict_types=1);

namespace Baja\Equipes;

use Baja\Model\ProvaQuery;
use Baja\Notas\Recalculations;
use Baja\Posicoes\DerivedEntries;

/**
 * Adds, changes and deletes the cars of an event: rows of the table `equipe`
 * (see Kind for the words). Whether the person manages the event's cars is the
 * caller's to check.
 *
 *   - In a finished event, a change asks for a reason. Linking a car to its
 *     team doesn't: it changes no result.
 *   - A car that has anything in the event is not deleted, by anybody:
 *     keptBy() says what it has. It can be marked as absent.
 *   - Its number never changes: scores, queues and laps are kept by it.
 *   - Disqualifying works no points out. The next calculation of each prova
 *     leaves the car out.
 */
final class Cars
{
    public const HIGHEST_NUMBER = 999;
    /** At once. The biggest event had 80. */
    public const MOST = 200;

    /**
     * Adds these cars: all of them, or none.
     *
     * @param list<array<string, mixed>> $cars each with "number" and every field of a car but "disqualified"
     * @throws Refused with INVALID, fields named "3.number": the fourth car's number
     */
    public static function add(string $eventId, array $cars, ?string $reason, string $user): void
    {
        $wrong = $clean = $places = [];
        foreach ($cars as $place => $typed) {
            $number = $typed['number'] ?? null;
            if (!is_int($number) || $number < 1 || $number > self::HIGHEST_NUMBER) {
                $wrong["$place.number"] = 'Use um número de 1 a ' . self::HIGHEST_NUMBER . '.';
            } elseif (isset($places[$number])) {
                $wrong["$place.number"] = "O número $number está repetido nesta lista.";
            } else {
                $places[$number] = $place;
            }
            try {
                $clean[$place] = Fields::check(Kind::CAR, array_diff_key($typed, ['number' => 0]) + ['disqualified' => false]);
            } catch (Refused $problem) {
                foreach ($problem->fields as $field => $message) {
                    $wrong["$place.$field"] = $message;
                }
            }
        }
        Change::run(static function () use ($eventId, $cars, $clean, $places, $wrong, $reason, $user): void {
            $event = self::event($eventId);
            $wrong += self::reasonMissing($event, $reason);
            foreach (Records::rows('SELECT equipe_id, equipe FROM equipe WHERE evento_id = ? FOR SHARE', [$event['id']]) as $row) {
                if (isset($places[(int) $row['equipe_id']])) {
                    $wrong["{$places[(int) $row['equipe_id']]}.number"] = "O número {$row['equipe_id']} já é de {$row['equipe']} neste evento.";
                }
            }
            $teams = [];
            foreach ($clean as $place => $car) {
                try {
                    $teams[$place] = $car['team_id'] === null ? null : Teams::locked($event['program'], $car['team_id']);
                } catch (Refused $problem) {
                    $wrong["$place.team_id"] = $problem->getMessage();
                }
            }
            if ($wrong !== []) {
                throw Refused::invalid($wrong);
            }
            foreach ($clean as $place => $car) {
                $number = $cars[$place]['number'];
                $own = array_diff_key($car, ['team_id' => 0]);
                $columns = self::columns($own);
                Records::rowsChanged(
                    'INSERT INTO equipe (evento_id, equipe_id, ' . implode(', ', array_keys($columns)) . ') VALUES (?, ?' . str_repeat(', ?', count($columns)) . ')',
                    [$event['id'], $number, ...array_values($columns)]
                );
                History::add(Kind::CAR, History::carId($event['id'], $number), null, History::CREATED, $user, null, $own, $reason);
                if ($teams[$place] !== null) {
                    CarLinks::store($event['id'], $number, $car['name'], null, null, $car['team_id'], $teams[$place]['name'], $user);
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $typed every field of a car
     * @param string $opened Records::version() of what the person had on the screen
     * @return string the new version
     */
    public static function save(string $eventId, int $number, array $typed, string $opened, ?string $reason, string $user): string
    {
        return Change::run(static function () use ($eventId, $number, $typed, $opened, $reason, $user): string {
            $event = self::event($eventId);
            $stored = self::locked($event['id'], $number);
            $after = array_merge($stored, Fields::check(Kind::CAR, $typed, $stored));
            if ($after === $stored) {
                return Records::version($stored); // also when somebody else saved exactly the same
            }
            if (Records::version($stored) !== $opened) {
                $last = History::last(Kind::CAR, History::carId($event['id'], $number));
                throw new Refused(Refused::CONFLICT, ($last['by'] ?? 'Outra pessoa') . ' salvou este carro enquanto a sua tela estava aberta. Nada seu foi salvo ainda. Confira: salvar de novo grava o que está na sua tela por cima.', stored: $stored);
            }
            [$ownBefore, $ownAfter] = [array_diff_key($stored, ['team_id' => 0]), array_diff_key($after, ['team_id' => 0])];
            if ($ownBefore !== $ownAfter) {
                $missing = self::reasonMissing($event, $reason);
                if ($missing !== []) {
                    throw Refused::invalid($missing);
                }
                $columns = self::columns(array_filter($ownAfter, static fn(mixed $value, string $field): bool => $value !== $ownBefore[$field], ARRAY_FILTER_USE_BOTH));
                Records::rowsChanged(
                    'UPDATE equipe SET ' . implode(', ', array_map(static fn(string $column): string => "$column = ?", array_keys($columns))) . ' WHERE evento_id = ? AND equipe_id = ?',
                    [...array_values($columns), $event['id'], $number]
                );
                History::add(Kind::CAR, History::carId($event['id'], $number), null, History::SAVED, $user, $ownBefore, $ownAfter, $reason);
            }
            if ($after['team_id'] !== $stored['team_id']) {
                try {
                    $team = $after['team_id'] === null ? null : Teams::locked($event['program'], $after['team_id']);
                } catch (Refused $problem) {
                    throw Refused::invalid(['team_id' => $problem->getMessage()]);
                }
                self::storeLink($event['id'], $number, $after['name'], $stored['team_id'], $after['team_id'], $team['name'] ?? null, $user);
            }
            return Records::version($after);
        });
    }

    /**
     * Only a car that has nothing in the event: one added by mistake.
     *
     * @return list<string> the provas whose points have to be worked out again (Recalculations::afterAnswer())
     */
    public static function delete(string $eventId, int $number, ?string $reason, string $user): array
    {
        return Change::run(static function () use ($eventId, $number, $reason, $user): array {
            $event = self::event($eventId);
            // A judge saving this car's first score waits here for us, or we for them.
            $stored = self::locked($event['id'], $number);
            $keptBy = self::keptBy($event['id'], $number, ' FOR SHARE');
            if ($keptBy !== []) {
                throw new Refused(Refused::RULE, 'Este carro não pode ser apagado, porque tem ' . implode('; ', $keptBy) . '. Se ele não veio, marque como ausente.');
            }
            $missing = self::reasonMissing($event, $reason);
            if ($missing !== []) {
                throw Refused::invalid($missing);
            }
            // What is left are the empty entries that a derived prova makes for every car.
            $provas = array_column(Records::rows('SELECT prova_id FROM input WHERE evento_id = ? AND equipe_id = ?', [$event['id'], $number]), 'prova_id');
            if ($stored['team_id'] !== null) {
                self::storeLink($event['id'], $number, (string) $stored['name'], $stored['team_id'], null, null, $user);
            }
            Records::rowsChanged('DELETE FROM equipe WHERE evento_id = ? AND equipe_id = ?', [$event['id'], $number]);
            History::add(Kind::CAR, History::carId($event['id'], $number), null, History::DELETED, $user, array_diff_key($stored, ['team_id' => 0]), null, $reason);
            foreach ($provas as $provaId) {
                Recalculations::request($event['id'], $provaId);
            }
            return $provas;
        });
    }

    /**
     * What a car has in the event, for a person to read: with any of these it
     * is not deleted. The database would delete its scores with it, and every
     * bracket match it won, and leave its queue numbers and laps behind.
     *
     * @param string $lock " FOR SHARE" when the car is about to be deleted
     * @return list<string>
     */
    public static function keptBy(string $eventId, int $number, string $lock = ''): array
    {
        $keptBy = [];
        $scores = Records::rows(
            "SELECT i.prova_id, p.nome, i.versao, JSON_LENGTH(i.dados) AS size FROM input i JOIN prova p ON p.evento_id = i.evento_id AND p.prova_id = i.prova_id
             WHERE i.evento_id = ? AND i.equipe_id = ? ORDER BY p.nome$lock",
            [$eventId, $number]
        );
        if ($scores !== []) {
            $derived = [];
            foreach (ProvaQuery::create()->findByEventoId($eventId) as $prova) {
                $derived[$prova->getProvaId()] = DerivedEntries::isDerived($prova);
            }
            // A derived prova makes an empty entry for every car: nobody typed it.
            $typed = array_filter($scores, static fn(array $score): bool => !($derived[$score['prova_id']] ?? false) || (int) $score['versao'] > 0 || (int) $score['size'] > 0);
            if ($typed !== []) {
                $keptBy[] = 'notas em ' . implode(', ', array_column($typed, 'nome'));
            }
        }
        $has = [
            'partidas em chaves' => ['SELECT 1 FROM tournament WHERE evento_id = ? AND ? IN (winner, equipe1_id, equipe2_id)', [$eventId, (string) $number]],
            'senhas de fila' => ['SELECT 1 FROM senha WHERE evento_id = ? AND equipe_id = ?', [$eventId, $number]],
            'passagens na contagem de voltas' => ['SELECT 1 FROM contagem_passagem p JOIN contagem_fonte f ON f.fonte_id = p.fonte_id WHERE f.evento_id = ? AND p.equipe_numero = ?', [$eventId, $number]],
            'voltas contadas' => ['SELECT 1 FROM contagem_volta WHERE evento_id = ? AND equipe_numero = ?', [$eventId, $number]],
            'ocorrências na contagem de voltas' => ['SELECT 1 FROM contagem_ocorrencia WHERE evento_id = ? AND equipe_numero = ?', [$eventId, $number]],
        ];
        foreach ($has as $what => [$sql, $values]) {
            if (Records::rows("$sql LIMIT 1$lock", $values) !== []) {
                $keptBy[] = $what;
            }
        }
        return $keptBy;
    }

    /** @return ?array<string, mixed> its fields; null when the event has no such car */
    public static function find(string $eventId, int $number, string $lock = ''): ?array
    {
        $rows = Records::rows("SELECT * FROM equipe WHERE evento_id = ? AND equipe_id = ?$lock", [$eventId, $number]);
        return $rows === [] ? null : Records::fromRow(Kind::CAR, $rows[0]);
    }

    /** @return array<string, mixed> */
    private static function locked(string $eventId, int $number): array
    {
        return self::find($eventId, $number, ' FOR UPDATE') ?? throw new Refused(Refused::NOT_FOUND, "Não existe o carro $number neste evento.");
    }

    /**
     * The event, which nobody moves to another program or finishes until the transaction ends.
     *
     * @return array{id: string, program: string, finished: bool} the program at the top
     */
    private static function event(string $eventId): array
    {
        $row = Records::rows('SELECT evento_id, programa_id, finalizado FROM evento WHERE evento_id = ? FOR SHARE', [$eventId])[0]
            ?? throw new Refused(Refused::NOT_FOUND, 'Este evento não existe.');
        return ['id' => $row['evento_id'], 'program' => TopProgram::tree()->topOf($row['programa_id']), 'finished' => (bool) $row['finalizado']];
    }

    /** @return array<string, string> what is wrong, if anything */
    private static function reasonMissing(array $event, ?string $reason): array
    {
        return $event['finished'] && $reason === null ? ['reason' => 'Este evento terminou. Diga por que está mudando.'] : [];
    }

    private static function storeLink(string $eventId, int $number, string $carName, ?int $from, ?int $to, ?string $toName, string $user): void
    {
        CarLinks::store($eventId, $number, $carName, $from, $from === null ? null : Records::find(Kind::TEAM, $from)['name'], $to, $toName, $user);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed> column => what to store. Nothing typed is an empty text, as always in this table, but for the state
     */
    private static function columns(array $fields): array
    {
        $columns = [];
        foreach ($fields as $field => $value) {
            $columns[Kind::CAR->columns()[$field]] = match (true) {
                is_bool($value) => (int) $value,
                $value === null && $field !== 'state' => '',
                default => $value,
            };
        }
        return $columns;
    }
}
