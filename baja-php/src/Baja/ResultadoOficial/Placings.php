<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Results\Rules\Numbers;

/** One small row per car of a saved table: resultado_oficial_linha, an index of the texts. */
final class Placings
{
    /** @return list<array{linha: int, equipe_id: int, posicao: ?int, valor: ?float}> */
    public static function of(Item $item): array
    {
        if ($item->kind !== ItemKind::Table) {
            return [];
        }
        $table = Reader::table($item, false);
        $ranking = array_search(true, array_column($table['columns'], 'ranking'), true);
        $rows = [];
        foreach ($table['rows'] as $index => $row) {
            $car = $row['team']['number'];
            // A formula can give a row any "number"; the index is only of cars.
            if (filter_var($car, FILTER_VALIDATE_INT) === false) {
                continue;
            }
            $value = $ranking === false ? null : $row['cells'][$ranking]['raw'];
            $rows[] = [
                'linha' => $index + 1,
                'equipe_id' => (int) $car,
                'posicao' => $row['position'],
                'valor' => is_scalar($value) && !is_bool($value) ? Numbers::read($value) : null,
            ];
        }
        return $rows;
    }
}
