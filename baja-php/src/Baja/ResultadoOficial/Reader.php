<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Premiacao\PlainText;
use RuntimeException;

/**
 * Makes today's answers from a saved text, whatever year it is from.
 *
 * Each public method opens every format there ever was. When the API gets a
 * field that old texts do not have, it is filled in here, when reading. The
 * texts in tests/Unit/ResultadoOficial/formats/ prove that the old ones still open.
 */
final class Reader
{
    /** resultado.php's answer. @return array<string, mixed> */
    public static function table(Item $item, bool $withDisplay): array
    {
        $body = self::open($item, ItemKind::Table);
        if (!$withDisplay) {
            foreach ($body['rows'] as &$row) {
                $row['cells'] = array_map(static fn(array $cell): array => ['raw' => $cell['raw']], $row['cells']);
            }
        }
        return $body;
    }

    /** torneio.php's answer. @return array<string, mixed> */
    public static function bracket(Item $item): array
    {
        return self::open($item, ItemKind::Bracket);
    }

    /**
     * The winners, as Premiacao\Resolver gives them and Premiacao\Renderer draws
     * them: what a team registered is PlainText, which Renderer escapes.
     *
     * @return list<array<string, mixed>>
     */
    public static function awards(Item $item): array
    {
        return array_map(static function (array $category) use ($item): array {
            // Without it, a team's name would be drawn as HTML.
            $plainText = $category['plain_text'] ?? throw new RuntimeException($item->key() . ' does not say which cells are plain text');
            unset($category['plain_text']);
            foreach ($category['rows'] as &$row) {
                foreach ($plainText as $header) {
                    if (is_string($row[$header] ?? null)) {
                        $row[$header] = new PlainText($row[$header]);
                    }
                }
            }
            unset($row);
            return $category;
        }, self::open($item, ItemKind::Awards)['categories']);
    }

    /** corrida.php's answer. @return array<string, mixed> */
    public static function race(Item $item, int $nowMs): array
    {
        $body = self::open($item, ItemKind::Race);
        return CorridaEndpoint::ofFeed($body, self::withClock($body['feed'], $nowMs));
    }

    /** contagem_feed.php's answer. @return array<string, mixed> */
    public static function raceFeed(Item $item, int $nowMs): array
    {
        return self::withClock(self::open($item, ItemKind::Race)['feed'], $nowMs);
    }

    /** contagem_feed.php's answer with ritmo=historico. @return array<string, mixed> */
    public static function racePaceHistory(Item $item, int $nowMs): array
    {
        return self::withClock(self::open($item, ItemKind::Race)['pace_history'], $nowMs);
    }

    /** @return array<string, mixed> */
    private static function open(Item $item, ItemKind $kind): array
    {
        if ($item->kind !== $kind) {
            throw new RuntimeException($item->key() . ' is not a ' . $kind->value);
        }
        return match ($item->format) {
            1 => $item->body(),
            default => throw new RuntimeException($item->key() . ' is in format ' . $item->format . ', which this code does not know'),
        };
    }

    /** The server's time, in its place in the answer. */
    private static function withClock(array $feed, int $nowMs): array
    {
        return ['evento_id' => $feed['evento_id'], 'prova_id' => $feed['prova_id'], 'gerado_em_ms' => $nowMs] + $feed;
    }
}
