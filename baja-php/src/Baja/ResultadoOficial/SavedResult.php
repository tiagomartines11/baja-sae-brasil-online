<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\PublicFeed;
use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Baja\Model\Premiacao;
use Baja\Model\ProvaQuery;
use Baja\Premiacao\Resolver;
use Baja\Util\Env;

/**
 * One table, bracket, awards list or race as the public reads it: from the
 * saved result, and not calculated. The one place that decides which of the
 * two it is (docs/resultado-oficial.md, "What the public reads").
 *
 * Saved, when the switch is on, the event has ended and its version in force
 * has it. Otherwise calculated: a running event, and one that was opened
 * again, where the saved text would give away what "Spoilers" hides.
 *
 * Only what answers a request asks here. Whoever saves or checks a result
 * needs the calculation, and calls it directly (Picture).
 */
final class SavedResult
{
    /** An environment variable, from baja-infra/.env: "oficial", or "calculado" (also when empty). */
    public const SETTING = 'RESULTADO_OFICIAL';

    private function __construct(
        public readonly Item $item,
        private readonly int $version,
        private readonly int $savedAtMs,
        private readonly ?int $correctedAtMs,
    ) {
    }

    public static function isOn(): bool
    {
        return strtolower(trim((string) Env::get(self::SETTING))) === 'oficial';
    }

    /**
     * @param string $id exactly as stored
     * @param ?bool $on instead of the switch, for PublicCheck
     * @return ?self null when the answer must be calculated
     */
    public static function of(Evento $event, ItemKind $kind, string $id, ?bool $on = null): ?self
    {
        if (!($on ?? self::isOn()) || !$event->getFinalizado()) {
            return null;
        }
        $results = OfficialResults::forApp();
        $versions = $results->versionsOf((string) $event->getEventoId(), $kind, $id);
        $last = end($versions);
        if ($last === false || $last['item_id'] !== $id) {
            return null;
        }
        // Each text is opened once, and only when it is needed.
        $texts = [];
        $open = static function (array $version) use ($results, $kind, &$texts): Item {
            return $texts[$version['versao']] ??= $results->item((int) $version['oficial_id'], $kind, $version['item_id']);
        };
        return new self($open($last), (int) $last['versao'], (int) $last['criado_em_ms'], Correction::lastAtMs($versions, $open));
    }

    /**
     * The API's field "official" (docs/results-api.md).
     *
     * @return ?array{version: int, saved_at_ms: int, corrected_at_ms: ?int} null for a calculated answer
     */
    public static function official(?self $saved): ?array
    {
        return $saved === null ? null : ['version' => $saved->version, 'saved_at_ms' => $saved->savedAtMs, 'corrected_at_ms' => $saved->correctedAtMs];
    }

    /**
     * The winners of an awards list, for its page and its PDF.
     *
     * @return list<array<string, mixed>> as Resolver::resolve()
     */
    public static function awards(Premiacao $awards, ?bool $on = null): array
    {
        $saved = self::of($awards->getEvento(), ItemKind::Awards, (string) $awards->getPremiacaoId(), $on);
        return $saved === null ? Resolver::resolve($awards) : Reader::awards($saved->item);
    }

    /**
     * contagem_feed.php's answer.
     *
     * @param bool $paceHistory with ritmo=historico
     * @return ?string as JSON, or null when there is no laps prova with these ids
     */
    public static function raceFeedJson(string $eventId, string $provaId, bool $paceHistory, ?bool $on = null): ?string
    {
        $event = $on ?? self::isOn() ? EventoQuery::create()->findPk($eventId) : null;
        if ($event !== null && $event->getFinalizado()) {
            // The feed takes ids in small letters too.
            $prova = ProvaQuery::create()->filterByEventoId($eventId)->findOneByProvaId($provaId);
            $saved = $prova === null ? null : self::of($event, ItemKind::Race, (string) $prova->getProvaId(), $on);
            if ($saved !== null) {
                $feed = $paceHistory ? Reader::racePaceHistory($saved->item, Clock::nowMs()) : Reader::raceFeed($saved->item, Clock::nowMs());
                return json_encode($feed, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            }
        }
        return $paceHistory ? PublicFeed::paceHistoryJsonFor($eventId, $provaId) : PublicFeed::jsonFor($eventId, $provaId);
    }
}
