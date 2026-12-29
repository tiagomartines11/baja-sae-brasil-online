/**
 * Sorting a table by the column whose header was pressed. The header itself
 * is ColumnSortHeader.svelte; README.md says which tables sort (all of them).
 *
 * A table gives its rows in its OWN order (the one it has when nobody pressed
 * anything) and says what each row has in the column:
 *
 *     const shown = $derived(sort === null ? rows : sortRows(rows, (row) => row.team, sort.direction));
 */

/** The chosen column. Null: the table's own order. */
export type ColumnSort = { column: string; direction: 'ascending' | 'descending' } | null;

/** What a row has in a column. Null: nothing. */
export type SortValue = number | string | null;

/** The order after a press: first ascending, then descending, then the table's own again. */
export function sortAfterPress(current: ColumnSort, pressed: string): ColumnSort {
	if (current?.column !== pressed) return { column: pressed, direction: 'ascending' };
	return current.direction === 'ascending' ? { column: pressed, direction: 'descending' } : null;
}

/**
 * The order of a Brazilian dictionary: "Água" comes with the A's and not after
 * the Z. "accent": capital and small letters are the same. "numeric": "Equipe
 * 9" comes before "Equipe 10".
 */
const words = new Intl.Collator('pt-BR', { sensitivity: 'accent', numeric: true });

/** Numbers come before words, so that "DNF" does not land among the times. */
function compare(one: number | string, other: number | string): number {
	if (typeof one === 'number' && typeof other === 'number') return one - other;
	if (typeof one === 'number') return -1;
	if (typeof other === 'number') return 1;
	return words.compare(one, other);
}

/**
 * The rows in the order asked for; the list given is not changed.
 *
 * Rows with nothing in the column are last in both directions: whoever sorts
 * is looking for values. Rows with the same value stay in the order given.
 */
export function sortRows<Row>(rows: readonly Row[], valueOf: (row: Row) => SortValue, direction: 'ascending' | 'descending'): Row[] {
	const sign = direction === 'ascending' ? 1 : -1;
	const isEmpty = (value: SortValue): value is null | '' => value === null || value === '' || Number.isNaN(value);
	// Each value is worked out once, and not at each comparison.
	return rows
		.map((row) => ({ row, value: valueOf(row) }))
		.sort((one, other) => {
			if (isEmpty(one.value) || isEmpty(other.value)) return Number(isEmpty(one.value)) - Number(isEmpty(other.value));
			return sign * compare(one.value, other.value);
		})
		.map(({ row }) => row);
}

/** For values that arrive as text: "4,35" and "4.35" are numbers, "10:30" and "DNF" are words, "" is nothing. */
export function sortValueOf(text: string | null | undefined): SortValue {
	const trimmed = (text ?? '').trim();
	if (trimmed === '') return null;
	return /^[-−]?\d+([.,]\d+)?$/.test(trimmed) ? Number(trimmed.replace('−', '-').replace(',', '.')) : trimmed;
}
