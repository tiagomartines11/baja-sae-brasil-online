<?php
declare(strict_types=1);

namespace Baja\Premiacao;

/**
 * What a category of an award reads of a resultado, as Resolver reads it:
 *
 *   mostrar       the columns it shows. One that the resultado does not have
 *                 gives empty cells, with no error; but for the five names
 *                 Resolver fills in from the team itself (OF_THE_TEAM)
 *   sort_header   with "column_top": the column it ranks by. Without it the
 *                 category shows an error
 *   the resultado's own ranking, for any other category
 *
 * For the config editor, which warns before a column that an award uses gets
 * another name. The names are kept as they are written.
 */
final class ColumnsRead
{
    private const OF_THE_TEAM = ['#', 'Equipe', 'Escola', 'UF', 'Pos'];

    /**
     * @param array<string, mixed> $categoria one entry of the "categorias" of an award
     * @return ?array{headers: list<string>, ranking: bool} null when it does not read this resultado
     */
    public static function of(array $categoria, string $resultadoId): ?array
    {
        $modo = is_scalar($categoria['modo'] ?? null) ? strtolower(trim((string) $categoria['modo'])) : 'result_top';
        $read = is_scalar($categoria['resultado_id'] ?? null) ? trim((string) $categoria['resultado_id']) : '';
        if ($modo === 'manual' || $read !== $resultadoId) {
            return null;
        }
        $shown = is_array($categoria['mostrar'] ?? null) ? array_filter($categoria['mostrar'], is_scalar(...)) : [];
        $headers = array_diff(array_map('strval', $shown), self::OF_THE_TEAM);
        if ($modo === 'column_top' && is_scalar($categoria['sort_header'] ?? null)) {
            $headers[] = (string) $categoria['sort_header'];
        }
        return ['headers' => array_values(array_unique($headers)), 'ranking' => $modo !== 'column_top'];
    }
}
