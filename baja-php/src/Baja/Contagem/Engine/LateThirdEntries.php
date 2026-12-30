<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine;

use Baja\Contagem\Engine\Data\Entry;
use Baja\Contagem\Engine\Data\PassGroup;
use Baja\Contagem\Engine\Data\Source;

/**
 * The third counter who saw the pass and typed it a few seconds late.
 *
 * WHY. Two counters type car 12 at 03:00 and the third one at 03:06. The
 * matcher only puts together entries within `dispersao_alerta_ms` (4 s), so
 * the third entry stood alone: the counter was blamed for a miss, and a
 * reviewer had to void an entry that was right. It happened nine times in one
 * race, 3.8 to 7 seconds late, always harmless.
 *
 * WHAT IT DOES. Such an entry JOINS the pass, in a list of its own
 * (PassGroup::$atrasados). It says one thing only: "this counter saw it too".
 * It is not one of the entries that time the pass, so it changes no pass
 * time, no best lap, no spread and no counter's typing habit, and it never
 * makes a pass count.
 *
 * WHEN. All of these must be true:
 *  - it was typed at most `entrada_tardia_ms` AFTER the others (measured
 *    from the middle of their entries). An entry typed BEFORE the others is
 *    not a late one: nobody types a car that has not come yet;
 *  - the pass already counts, on the word of two other counters. A held pass
 *    is in doubt, and one more late entry must not make it look less so;
 *  - its counter has nothing else in that pass;
 *  - nothing else is odd about it: no reviewer confirmed it as a pass of its
 *    own, it is no part of an open "repetida", its time is exact, and its
 *    source is a person (a precise system seconds away from two people is
 *    worth looking at).
 * Anything else stays as it was: a lone entry, with its alert.
 *
 * "ALREADY COUNTS" is decided by the default counting rule, whatever publish
 * mode is in force, so that the alerts are the same in every mode. And it is
 * decided BEFORE the real count, on copies: in the "todas" mode a lone entry
 * is a pass by itself, so the late one has to be out of the way by then, or
 * the car would get two passes for one crossing.
 *
 * Only the car's own entries are looked at, so recounting one car alone gives
 * the same answer as the whole race (Engine).
 */
final class LateThirdEntries
{
    /** @var array<int, true> entries of an open "repetida" => true */
    private array $repeatedEntryIds = [];

    /** The settings of the race, with the default counting rule. */
    private Settings $defaultRule;

    /**
     * @param array<int, Source> $sourcesById
     * @param array<int, true> $unclassifiedCars
     */
    private function __construct(
        private Settings $settings,
        private RaceTimeline $timeline,
        private SourceAvailability $availability,
        private array $sourcesById,
        private array $unclassifiedCars,
        DuplicateFilter $duplicates
    ) {
        $this->defaultRule = clone $settings;
        $this->defaultRule->modoPublicacao = Settings::MODO_CONFIRMADAS;
        foreach ($duplicates->flags as $flag) {
            if (!$flag->autoResolvido) {
                $this->repeatedEntryIds += array_fill_keys($flag->passagemIds, true);
            }
        }
    }

    /**
     * Call it when the pass times are set, and before PublishRule.
     *
     * @param array<int, PassGroup[]> $groupsByCar each car's groups, ordered by first entry
     * @param array<int, Source> $sourcesById
     * @param array<int, true> $unclassifiedCars
     * @return array<int, PassGroup[]> the same, with each late entry in the pass it belongs to
     */
    public static function join(
        array $groupsByCar,
        Settings $settings,
        RaceTimeline $timeline,
        SourceAvailability $availability,
        array $sourcesById,
        array $unclassifiedCars,
        DuplicateFilter $duplicates
    ): array {
        if ($settings->lateThirdEntryMs() === 0) {
            return $groupsByCar;
        }
        $rule = new self($settings, $timeline, $availability, $sourcesById, $unclassifiedCars, $duplicates);
        foreach ($groupsByCar as $carro => $groups) {
            // Nearly every car stops here: it has no late entry.
            $candidates = $rule->candidates($groups);
            if ($candidates !== []) {
                $groupsByCar[$carro] = $rule->joinOneCar($carro, $groups, $candidates);
            }
        }
        return $groupsByCar;
    }

    /**
     * @param PassGroup[] $groups one car's groups, ordered by first entry
     * @return array<int, int[]> index of a lone group => indexes of the passes it may belong to, the nearest first
     */
    private function candidates(array $groups): array
    {
        $candidates = [];
        foreach ($groups as $index => $lone) {
            if ($index === 0 || !$this->mayBeLate($lone)) {
                continue;
            }
            $entry = $lone->entries[0];
            $earliestMs = $entry->tsMs - $this->settings->lateThirdEntryMs() - $this->settings->agreementSpreadMs();
            $passes = [];
            for ($before = $index - 1; $before >= 0 && $groups[$before]->primeiroTsMs >= $earliestMs; $before--) {
                $delayMs = $entry->tsMs - self::middleMs($groups[$before]);
                if ($delayMs > 0 && $delayMs <= $this->settings->lateThirdEntryMs() && self::isAgreedByOthers($groups[$before], $entry->fonteId)) {
                    $passes[$before] = $delayMs;
                }
            }
            if ($passes !== []) {
                asort($passes);
                $candidates[$index] = array_keys($passes);
            }
        }
        return $candidates;
    }

    /** A lone entry of a person, with nothing odd about it. */
    private function mayBeLate(PassGroup $group): bool
    {
        if (!$group->isUnconfirmedSingleSource() || $group->marcaSensor !== null) {
            return false;
        }
        $entry = $group->entries[0];
        $source = $this->sourcesById[$entry->fonteId] ?? null;
        return $entry->qualidadeTempo === Entry::TEMPO_EXATO
            && $source !== null && !$source->hasPreciseTime()
            && !isset($this->repeatedEntryIds[$entry->id]);
    }

    private static function isAgreedByOthers(PassGroup $group, int $fonteId): bool
    {
        return !$group->dispersa && !$group->hasSource($fonteId) && count($group->realSourceIds()) >= 2;
    }

    /** Halfway between the first and the last entry: when the others typed it. */
    private static function middleMs(PassGroup $group): int
    {
        $last = $group->entries[count($group->entries) - 1];
        return intdiv($group->primeiroTsMs + $last->tsMs, 2);
    }

    /**
     * @param PassGroup[] $groups
     * @param array<int, int[]> $candidates what candidates() found
     * @return PassGroup[]
     */
    private function joinOneCar(int $carro, array $groups, array $candidates): array
    {
        $counts = $this->countsByTheDefaultRule($carro, $groups);
        foreach ($candidates as $loneIndex => $passIndexes) {
            $entry = $groups[$loneIndex]->entries[0];
            if ($counts[$loneIndex]) {
                // The only counter at work then: the entry is a pass by itself.
                continue;
            }
            foreach ($passIndexes as $passIndex) {
                // Asked again: an earlier late entry of this counter may be there by now.
                if ($counts[$passIndex] && !$groups[$passIndex]->hasSource($entry->fonteId)) {
                    $groups[$passIndex]->atrasados[] = $entry;
                    unset($groups[$loneIndex]);
                    break;
                }
            }
        }
        return array_values($groups);
    }

    /**
     * Which groups are official passes under the default rule. Worked out on
     * copies, of the timeline too: HoldRule may write an assumed exit in it.
     *
     * @param PassGroup[] $groups
     * @return bool[] in the order of $groups
     */
    private function countsByTheDefaultRule(int $carro, array $groups): array
    {
        $copies = [$carro => array_map(fn(PassGroup $group): PassGroup => clone $group, $groups)];
        $rule = PublishRule::decide($copies, $this->defaultRule, $this->availability, $this->unclassifiedCars);
        PassRoles::assign($copies, clone $this->timeline, $this->defaultRule, $rule);
        return array_map(fn(PassGroup $group): bool => $group->referencia, $copies[$carro]);
    }
}
