<?php
declare(strict_types=1);

namespace Baja\Rbac\Picker;

use DateTimeImmutable;

/**
 * Which events the place picker lists first, which one it picks for you,
 * and how it writes their dates (BAJAAPP-116). Pure: "today" is given, so
 * the unit tests can stand on any day.
 *
 * SHOWN BY DEFAULT (the rest only after "mostrar eventos anteriores"):
 *
 *   - events still to come (data_inicio after today);
 *   - events in progress (today between data_inicio and data_fim);
 *   - events that ended in the last 30 days (a late correction, a judge
 *     who needs to see their prova again);
 *   - events with no dates at all whose code says this year or next
 *     (26SU in 2026 or 2027): an event set up before its dates are known.
 *
 * Put together: an event with dates is shown when its last day is no more
 * than 30 days ago. An event with only one of the two dates uses it for
 * both.
 *
 * PICKED FOR YOU: the event in progress (the earliest-starting one, if two
 * are), or else the next one to start. None when neither exists.
 *
 * An event is an array as PlaceCatalog keeps it: id, data (free text),
 * inicio and fim ('Y-m-d' or null), ano.
 */
final class EventWindow
{
    /** How long after its last day an event is still listed by default. */
    public const RECENT_DAYS = 30;

    private DateTimeImmutable $today;

    public function __construct(DateTimeImmutable $now)
    {
        // Only the day matters: an event in progress is in progress all day.
        $this->today = $now->setTime(0, 0);
    }

    /** @param array{id: string, inicio: ?string, fim: ?string, ano: ?int} $evento */
    public function isShownByDefault(array $evento): bool
    {
        [$start, $end] = self::days($evento);
        if ($end === null) {
            $year = self::yearOf($evento);
            $thisYear = (int) $this->today->format('Y');
            return $year === $thisYear || $year === $thisYear + 1;
        }
        return $end >= $this->today->modify('-' . self::RECENT_DAYS . ' days');
    }

    /**
     * The event to pick when the person has not picked one.
     *
     * @param array<int, array{id: string, inicio: ?string, fim: ?string, ano: ?int}> $eventos
     * @return string|null its evento_id
     */
    public function defaultChoice(array $eventos): ?string
    {
        $inProgress = null;
        $nextUp = null;
        foreach ($eventos as $evento) {
            [$start, $end] = self::days($evento);
            if ($start === null || $end === null) {
                continue;
            }
            if ($start <= $this->today && $this->today <= $end) {
                if ($inProgress === null || $start < $inProgress[0]) {
                    $inProgress = [$start, $evento['id']];
                }
            } elseif ($start > $this->today) {
                if ($nextUp === null || $start < $nextUp[0]) {
                    $nextUp = [$start, $evento['id']];
                }
            }
        }
        return ($inProgress ?? $nextUp)[1] ?? null;
    }

    /**
     * Newest first: by first day (or last day, or 1 January of the code's
     * year when there are no dates), then by code, both descending.
     *
     * @param array<int, array{id: string, inicio: ?string, fim: ?string, ano: ?int}> $eventos
     * @return array<int, array{id: string, inicio: ?string, fim: ?string, ano: ?int}>
     */
    public static function newestFirst(array $eventos): array
    {
        $key = function (array $evento): string {
            [$start, $end] = self::days($evento);
            $day = $start ?? $end;
            if ($day !== null) {
                return $day->format('Y-m-d');
            }
            $year = self::yearOf($evento);
            return $year === null ? '0000-00-00' : sprintf('%04d-01-01', $year);
        };
        usort($eventos, fn(array $a, array $b) => [$key($b), $b['id']] <=> [$key($a), $a['id']]);
        return $eventos;
    }

    /**
     * "20–22/11/2026", "30/11–02/12/2026", "20/11/2026"; the free text
     * (evento.data) when there are no dates; '' when there is neither.
     *
     * @param array{data: string, inicio: ?string, fim: ?string} $evento
     */
    public static function datesLabel(array $evento): string
    {
        [$start, $end] = self::days($evento);
        if ($start === null || $end === null) {
            return trim($evento['data']);
        }
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $start->format('d/m/Y');
        }
        if ($start->format('Y-m') === $end->format('Y-m')) {
            return $start->format('d') . '–' . $end->format('d/m/Y');
        }
        if ($start->format('Y') === $end->format('Y')) {
            return $start->format('d/m') . '–' . $end->format('d/m/Y');
        }
        return $start->format('d/m/Y') . '–' . $end->format('d/m/Y');
    }

    /**
     * The year an event is in, from its code: 26SU is 2026. A code that
     * does not start with two digits uses evento.ano.
     *
     * @param array{id: string, ano: ?int} $evento
     */
    public static function yearOf(array $evento): ?int
    {
        if (preg_match('/^(\d\d)/', $evento['id'], $found) === 1) {
            return 2000 + (int) $found[1];
        }
        return $evento['ano'];
    }

    /**
     * The first and last day, each standing in for the other when only one
     * is set; both null when neither is.
     *
     * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable}
     */
    private static function days(array $evento): array
    {
        $parse = fn(?string $day) => $day === null ? null : (DateTimeImmutable::createFromFormat('!Y-m-d', $day) ?: null);
        $start = $parse($evento['inicio'] ?? null);
        $end = $parse($evento['fim'] ?? null);
        return [$start ?? $end, $end ?? $start];
    }
}
