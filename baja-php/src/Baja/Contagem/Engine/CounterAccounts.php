<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine;

use Baja\Contagem\Engine\Data\Lap;
use Baja\Contagem\Engine\Data\PassGroup;

/**
 * What became of each official pass of a car, counter by counter, so that
 * the numbers on the review screen add up:
 *
 *     52 seen + 2 missed + 1 out of its period + 1 only the reviewer's + 1 still to arrive = 57
 *
 * For one counter, each official pass (the pass zero included) is exactly
 * one of these, the first that fits:
 *
 *   vistas            the counter has an entry in it (typed late or moved to
 *                     this car by a reviewer: it saw the pass)
 *   so_revisor        no counter at all has it: a reviewer added it
 *   fora_do_periodo   the counter was not counting then: switched off, an
 *                     observer, or excluded by a reviewer. Never a miss
 *   aguardando        its phone has not uploaded that far: the entry may
 *                     still arrive
 *   perdidas          it was counting, it uploaded, and it has nothing
 *
 * Because each pass is in one place and one only, the sum is always the
 * number of official passes. Apart from the sum:
 *
 *   nao_oficiais      its entries for the car that are in no official pass
 *                     (a wrong number, a lone entry, a held pass)
 *
 * Passes in a row are kept as one stretch: a phone offline for an hour is
 * one stretch per car, not twenty passes, and this is sent to every
 * reviewer's screen.
 */
final class CounterAccounts
{
    public const SO_REVISOR = 'so_revisor';
    public const FORA_DO_PERIODO = 'fora_do_periodo';
    public const AGUARDANDO = 'aguardando';
    public const PERDIDAS = 'perdidas';

    /**
     * @param Lap[] $laps one car's rows, as LapBuilder made them: they, and nothing else, say what is official
     * @param PassGroup[] $groups all of the car's groups
     * @return array<int, array<string, mixed>> fonteId => {vistas: int, and only when there are any:
     *   perdidas, fora_do_periodo, so_revisor, aguardando: stretches [first number, last number, first ts, last ts],
     *   nao_oficiais: ts[]}
     */
    public static function ofCar(array $laps, array $groups, SourceAvailability $availability): array
    {
        $accounts = [];
        $sourceIds = $availability->passSourceIds();
        foreach ($sourceIds as $fonteId) {
            $accounts[$fonteId] = ['vistas' => 0];
        }
        $isOfficial = [];
        foreach ($laps as $lap) {
            if (!$lap->isOfficialPass()) {
                continue;
            }
            $isOfficial[spl_object_id($lap->grupo)] = true;
            $sawIt = array_fill_keys($lap->grupo->witnessIds(), true);
            foreach ($sourceIds as $fonteId) {
                if (isset($sawIt[$fonteId])) {
                    $accounts[$fonteId]['vistas']++;
                    continue;
                }
                self::addPass($accounts[$fonteId], self::whyNotSeen($fonteId, $lap->grupo, $sawIt === [], $availability), $lap);
            }
        }
        foreach ($groups as $group) {
            if (isset($isOfficial[spl_object_id($group)]) || $group->antesDaLargada) {
                // (Before the start it is warm-up, not a pass of the race.)
                continue;
            }
            foreach ($group->entries as $entry) {
                if (isset($accounts[$entry->fonteId])) {
                    $accounts[$entry->fonteId]['nao_oficiais'][] = $entry->tsMs;
                }
            }
        }
        return $accounts;
    }

    /**
     * The official passes that rest on a reviewer alone: no counter has them.
     *
     * @param Lap[] $laps one car's rows
     * @return array<int, array{numero_volta: int, ts_ms: int}>
     */
    public static function seenByNobody(array $laps): array
    {
        $passes = [];
        foreach ($laps as $lap) {
            if ($lap->isOfficialPass() && $lap->grupo->witnessIds() === []) {
                $passes[] = ['numero_volta' => $lap->numeroVolta, 'ts_ms' => $lap->tsMs];
            }
        }
        return $passes;
    }

    private static function whyNotSeen(int $fonteId, PassGroup $group, bool $nobodySawIt, SourceAvailability $availability): string
    {
        if ($nobodySawIt) {
            return self::SO_REVISOR;
        }
        if (!$availability->wasSupposedToCountAt($fonteId, $group->primeiroTsMs)) {
            return self::FORA_DO_PERIODO;
        }
        return $availability->isSourceKnownAt($fonteId, $group->primeiroTsMs) ? self::PERDIDAS : self::AGUARDANDO;
    }

    /**
     * Adds the pass to the last stretch when it is the next one, or begins another.
     *
     * @param array<string, mixed> $account
     */
    private static function addPass(array &$account, string $reason, Lap $lap): void
    {
        $last = count($account[$reason] ?? []) - 1;
        if ($last >= 0 && $account[$reason][$last][1] === $lap->numeroVolta - 1) {
            $account[$reason][$last][1] = $lap->numeroVolta;
            $account[$reason][$last][3] = $lap->tsMs;
            return;
        }
        $account[$reason][] = [$lap->numeroVolta, $lap->numeroVolta, $lap->tsMs, $lap->tsMs];
    }
}
