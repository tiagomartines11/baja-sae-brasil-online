<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/**
 * Whether a resultado's config has the shape its table needs before anything
 * can be worked out: a list of columns, and names that are names. The rules
 * of the results take the rest as it comes, but {"filter": {...}} would stop
 * them with a PHP error, and somebody who is typing gets there easily.
 */
final class ResultadoShape
{
    /** @return list<array{list<string|int>, string}> where, and what to say; none when the table can be worked out */
    public static function mistakes(object $colunas): array
    {
        if (!is_array($colunas->colunas ?? null)) {
            return [[['colunas'], '"colunas" deve ser uma lista: [ ... ].']];
        }
        $mistakes = [];
        foreach ($colunas->colunas as $index => $column) {
            if (!is_object($column)) {
                $mistakes[] = [['colunas', $index], 'Cada coluna deve ser um objeto: {"header": ..., "val": ...}.'];
            } elseif (!is_scalar($column->header ?? '')) {
                $mistakes[] = [['colunas', $index, 'header'], 'O título da coluna deve ser um texto entre aspas.'];
            }
        }
        foreach (['pos', 'pos_order', 'filter'] as $key) {
            if (!is_scalar($colunas->$key ?? '')) {
                $mistakes[] = [[$key], '"' . $key . '" deve ser um texto entre aspas.'];
            }
        }
        return $mistakes;
    }
}
