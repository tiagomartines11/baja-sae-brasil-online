/**
 * Sorting a table by its headers (SortHeader.svelte): up, down, and back to
 * the usual order.
 *
 * This is for a list that is all in the browser. One that comes a page at a
 * time is sorted by the server (PagedList), or only one page would be in order.
 */

/** What a header needs of its list. */
export interface Sortable {
	/** The column they chose: "name", or "-name" the other way round. Blank: the usual order. */
	readonly sort: string;
	sortBy(sort: string): unknown;
}

export class Sorting implements Sortable {
	sort = $state('');

	sortBy(sort: string): void {
		this.sort = sort;
	}
}

/**
 * The rows in the chosen order, in a new list. Equal ones stay as they usually
 * are, both ways. A total is not a row: leave it out, and draw it at the end.
 *
 * @param valueOf what this column has in this row
 */
export function sortRows<Row>(rows: Row[], sort: string, valueOf: (row: Row, column: string) => string | number): Row[] {
	if (sort === '') return [...rows];
	const [column, direction] = sort.startsWith('-') ? [sort.slice(1), -1] : [sort, 1];
	const compare = (a: string | number, b: string | number) =>
		typeof a === 'number' && typeof b === 'number' ? a - b : String(a).localeCompare(String(b), 'pt-BR', { numeric: true });
	return [...rows].sort((one, other) => direction * compare(valueOf(one, column), valueOf(other, column)));
}
