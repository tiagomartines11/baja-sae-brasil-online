<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Model\PremiacaoQuery;
use Baja\Premiacao\ColumnsRead;
use Baja\Results\ResultsConfig;

/**
 * The awards of the event that read a resultado, and what a change of its
 * config would break in them. Nothing here changes an award: the editor says
 * which ones somebody has to correct afterwards.
 *
 * An award that is not published yet is a draft of whoever manages the
 * awards. Others are told that there is one, never its name or its categories'.
 */
final class AwardUses
{
    /**
     * @param callable(bool): bool $maySee whether the person may open an award, given whether it is published
     * @return list<array{name: ?string, categories: list<array{title: ?string, headers: list<string>, ranking: bool}>}> schema ConfigAwardUse
     */
    public static function of(string $eventId, string $resultadoId, callable $maySee): array
    {
        $awards = [];
        foreach (PremiacaoQuery::create()->filterByEventoId($eventId)->orderByNome()->orderByPremiacaoId()->find() as $award) {
            $config = json_decode((string) json_encode($award->getCategorias()), true);
            $isSeen = $maySee((bool) $award->getStatus());
            $categories = [];
            foreach (is_array($config['categorias'] ?? null) ? $config['categorias'] : [] as $categoria) {
                $read = is_array($categoria) ? ColumnsRead::of($categoria, $resultadoId) : null;
                if ($read !== null) {
                    $title = is_scalar($categoria['titulo'] ?? null) ? (string) $categoria['titulo'] : '';
                    $categories[] = ['title' => $isSeen ? $title : null] + $read;
                }
            }
            if ($categories !== []) {
                $awards[] = ['name' => $isSeen ? (string) $award->getNome() : null, 'categories' => $categories];
            }
        }
        return $awards;
    }

    /**
     * What the awards lose with a save: columns they read that are no longer
     * there, and a ranking worked out in another way.
     *
     * @param Draft $before the config as it is stored
     * @param list<array{name: ?string, categories: list<array{title: ?string, headers: list<string>, ranking: bool}>}> $awards of()
     * @return list<array{name: ?string, lost: list<string>, categories: int, reranked: int}> schema ConfigAwardChange:
     *         how many categories lose a column, and how many follow the ranking that changes
     */
    public static function changedBy(Draft $draft, Draft $before, array $awards): array
    {
        [$old, $new] = [self::config($before), self::config($draft)];
        $lost = array_diff(self::headers($old), self::headers($new));
        $isReranked = self::ranking($old) !== self::ranking($new);
        $changed = [];
        foreach ($awards as $award) {
            $names = array_values(array_unique(array_intersect(array_merge(...array_column($award['categories'], 'headers')), $lost)));
            $losing = array_filter($award['categories'], static fn(array $category): bool => array_intersect($category['headers'], $lost) !== []);
            $reranked = $isReranked ? count(array_filter(array_column($award['categories'], 'ranking'))) : 0;
            if ($names !== [] || $reranked > 0) {
                $changed[] = ['name' => $award['name'], 'lost' => $names, 'categories' => count($losing), 'reranked' => $reranked];
            }
        }
        return $changed;
    }

    /** The awards cannot use a bracket: it has no columns for them. */
    private static function config(Draft $draft): ResultsConfig
    {
        $config = ResultsConfig::fromColunas($draft->json->value);
        return $config->type === 'tournament' ? new ResultsConfig([]) : $config;
    }

    /** @return list<string> */
    private static function headers(ResultsConfig $config): array
    {
        return array_map(static fn($column): string => (string) $column->key(), $config->columns);
    }

    /** Everything the ranking depends on. A column that only gets another title ranks the same. */
    private static function ranking(ResultsConfig $config): string
    {
        $by = $config->rankingKey();
        foreach ($config->columns as $column) {
            if ((string) $column->key() === (string) $by) {
                $by = ['column' => $column->val];
                break;
            }
        }
        return (string) json_encode([$by, $config->direction(), $config->tiebreakFormula(), $config->filter]);
    }
}
