<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Api\Resultados\TorneioEndpoint;
use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\PublicFeed;
use Baja\Contagem\Service\SnapshotStore;
use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Baja\Model\Input;
use Baja\Model\Premiacao;
use Baja\Model\PremiacaoQuery;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\ResultadoQuery;
use Baja\Premiacao\PlainText;
use Baja\Premiacao\Resolver;
use Baja\Results\ResultsConfig;
use InvalidArgumentException;
use Throwable;

/**
 * Everything an event's official result is made of, as the code shows it now:
 * what is saved when the event ends, and what a saved one is compared with.
 *
 * Tables and brackets are the public API's own answers, with the shown texts,
 * for an event that has ended: whatever "Spoilers" hides is there. All the
 * event's resultados and premiações, on its menu or not.
 *
 * Build it inside FrozenView. It writes nothing.
 */
final class Picture
{
    /**
     * @param array<string, Item> $items by key()
     * @param list<string> $lostRaces ids of the lap-counted provas whose count is nowhere now (Redis and its file are lost); the review page makes it again
     */
    private function __construct(public readonly array $items, public readonly array $lostRaces)
    {
    }

    /**
     * @param array<string, list<Input>> $workedOut points worked out in memory
     *        (Configuracao\EventCalculation::entries()), instead of the stored ones
     * @throws CannotBuild naming what could not be made
     */
    public static function of(string $eventId, array $workedOut = []): self
    {
        $stored = EventoQuery::create()->findPk($eventId) ?? throw new InvalidArgumentException('No such event: ' . $eventId);
        // A copy, never saved: what the public sees once the event has ended.
        $event = clone $stored;
        $event->setFinalizado(true);

        $items = [];
        $lost = [];
        Resolver::forget();
        // Formulas are PHP: what one prints is not ours.
        ob_start();
        try {
            foreach (ResultadoQuery::create()->filterByEventoId($eventId)->orderByResultadoId()->find() as $resultado) {
                $id = (string) $resultado->getResultadoId();
                $isBracket = ResultsConfig::fromColunas($resultado->getColunas())->type == 'tournament';
                $items[] = $isBracket
                    ? self::item(ItemKind::Bracket, $id, (string) $resultado->getNome(), static fn(): array => TorneioEndpoint::forEvento($event, ['id' => $id])->body)
                    : self::item(ItemKind::Table, $id, (string) $resultado->getNome(), static fn(): array => ResultadoEndpoint::forEvento($event, ['id' => $id, 'display' => '1'], $workedOut)->body);
            }
            foreach (PremiacaoQuery::create()->filterByEventoId($eventId)->orderByPremiacaoId()->find() as $awards) {
                $items[] = self::item(ItemKind::Awards, (string) $awards->getPremiacaoId(), (string) $awards->getNome(), static fn(): array => self::awards($awards, $workedOut));
            }
            foreach (ProvaQuery::create()->filterByEventoId($eventId)->orderByProvaId()->find() as $prova) {
                if ($prova->getType() === 'laps') {
                    $race = self::race($event, $prova);
                    if ($race === null) {
                        $lost[] = (string) $prova->getProvaId();
                    } else {
                        $items[] = Item::of(ItemKind::Race, (string) $prova->getProvaId(), (string) $prova->getNome(), $race);
                    }
                }
            }
        } finally {
            ob_end_clean();
            Resolver::forget();
        }

        $byKey = [];
        foreach ($items as $item) {
            $byKey[$item->key()] = $item;
        }
        return new self($byKey, $lost);
    }

    /**
     * Whether the event has anything to save: a table, a bracket, an awards
     * list or a lap-counted race, worked out or not.
     */
    public static function hasResults(string $eventId): bool
    {
        if (ResultadoQuery::create()->filterByEventoId($eventId)->exists() || PremiacaoQuery::create()->filterByEventoId($eventId)->exists()) {
            return true;
        }
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->find() as $prova) {
            if ($prova->getType() === 'laps') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param callable(): array<string, mixed> $body
     * @throws CannotBuild
     */
    private static function item(ItemKind $kind, string $id, string $name, callable $body): Item
    {
        try {
            return Item::of($kind, $id, $name, $body());
        } catch (Throwable $error) {
            throw new CannotBuild($kind, $id, $name, $error);
        }
    }

    /** @return array<string, mixed> */
    private static function awards(Premiacao $awards, array $workedOut): array
    {
        $changed = $awards->getModificado();
        return [
            'event_id' => $awards->getEventoId(),
            'premiacao_id' => $awards->getPremiacaoId(),
            'name' => $awards->getNome(),
            // A draft is saved too: only whoever manages the awards sees it.
            'published' => (bool) $awards->getStatus(),
            'updated_at_ms' => $changed instanceof \DateTimeInterface ? $changed->getTimestamp() * 1000 : null,
            // As Resolver gives them and Renderer draws them.
            'categories' => array_map(self::withPlainText(...), Resolver::resolve($awards, $workedOut)),
        ];
    }

    /**
     * An awards category, also saying which of its columns are text and not
     * HTML: in JSON a PlainText is a string like any other. By column, because
     * Resolver decides it by column. Reader::awards() makes them PlainText again.
     */
    private static function withPlainText(array $category): array
    {
        $isText = static fn(string|int $header): bool => array_filter(array_column($category['rows'], $header), static fn(mixed $cell): bool => $cell instanceof PlainText) !== [];
        return $category + ['plain_text' => array_values(array_filter($category['headers'], $isText))];
    }

    /**
     * Both answers that show the race (corrida.php and contagem_feed.php) are
     * made from this one text.
     *
     * @return ?array<string, mixed> null when there is no count to save
     */
    private static function race(Evento $event, Prova $prova): ?array
    {
        $snapshot = (new SnapshotStore($prova))->getFeedPart();
        if ($snapshot === null) {
            return null;
        }
        $nowMs = Clock::nowMs();
        // The server's time belongs to the answer, not to the result.
        $withoutClock = static fn(array $feed): array => array_diff_key($feed, ['gerado_em_ms' => 0]);
        return ['event_id' => $event->getEventoId()] + CorridaEndpoint::about($prova) + [
            'feed' => $withoutClock(PublicFeed::feedOf($prova, $snapshot, $nowMs)),
            'pace_history' => $withoutClock(PublicFeed::paceHistoryOf($prova, $snapshot, $nowMs)),
        ];
    }
}
