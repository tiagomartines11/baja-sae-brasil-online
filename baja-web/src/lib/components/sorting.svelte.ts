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

/** What a column has in a row. null: nothing, so the row is at the end both ways. */
export type ValueOf<Row> = (row: Row, column: string) => string | number | null;

/**
 * The rows in the chosen order, in a new list. Equal ones stay as they usually
 * are, both ways. A total is not a row: leave it out, and draw it at the end.
 */
export function sortRows<Row>(rows: Row[], sort: string, valueOf: ValueOf<Row>): Row[] {
	if (sort === '') return [...rows];
	const [column, direction] = sort.startsWith('-') ? [sort.slice(1), -1] : [sort, 1];
	const compare = (a: string | number, b: string | number) =>
		typeof a === 'number' && typeof b === 'number' ? a - b : String(a).localeCompare(String(b), 'pt-BR', { numeric: true });
	return [...rows].sort((one, other) => {
		const [a, b] = [valueOf(one, column), valueOf(other, column)];
		if (a === null || b === null) return Number(a === null) - Number(b === null);
		return direction * compare(a, b);
	});
}

/**
 * For a table whose rows are changed right there. The order is worked out when
 * the person asks for it, and not when a row changes: whoever writes "12" in
 * the third row still finds that row third. A row that is new since then is at
 * the end.
 */
export class KeptSorting<Row> implements Sortable {
	readonly #chosen: Sorting;
	readonly #all: () => Row[];
	readonly #keyOf: (row: Row) => number;
	readonly #valueOf: ValueOf<Row>;
	/** The place of each row, by its key. null: the usual order. */
	#places = $state.raw<Record<number, number> | null>(null);

	/**
	 * @param chosen of the page, so that the choice is still there when the table is drawn again
	 * @param all every row there is, also those that a filter hides now
	 */
	constructor(chosen: Sorting, all: () => Row[], keyOf: (row: Row) => number, valueOf: ValueOf<Row>) {
		this.#chosen = chosen;
		this.#all = all;
		this.#keyOf = keyOf;
		this.#valueOf = valueOf;
		this.sortBy(chosen.sort);
	}

	get sort(): string {
		return this.#chosen.sort;
	}

	sortBy(sort: string): void {
		this.#chosen.sortBy(sort);
		this.#places = sort === '' ? null : Object.fromEntries(sortRows(this.#all(), sort, this.#valueOf).map((row, place) => [this.#keyOf(row), place]));
	}

	/** These rows, each in its place. */
	arrange(rows: Row[]): Row[] {
		const places = this.#places;
		if (places === null) return rows;
		const placeOf = (row: Row) => places[this.#keyOf(row)] ?? Infinity;
		return [...rows].sort((one, other) => (placeOf(one) < placeOf(other) ? -1 : placeOf(one) > placeOf(other) ? 1 : 0));
	}
}
