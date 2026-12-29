/**
 * How the person left the list of cars: its order, and how far it slid
 * sideways. Kept by the page of the prova and not by the table, which goes away
 * while a car is open.
 *
 * The order is worked out when a header is pressed, and then kept: a judge
 * about to press a car must not find another one there because somebody else
 * saved. The next press works it out again.
 */
import type { ColumnSort } from '#lib/components/columnSort.ts';
import { keepShownOrder } from '#lib/components/heldOrder.ts';

export class CarList {
	sort = $state.raw<ColumnSort>(null);
	/** Pixels hidden past the left edge. */
	scrolledBy = $state(0);
	/** The cars as they were put in order at the last press. */
	#order = $state.raw<number[]>([]);

	/** A header was pressed. `order`: the cars' numbers, sorted by it. */
	choose(sort: ColumnSort, order: number[]): void {
		this.sort = sort;
		this.#order = order;
	}

	/** The order to draw `numbers` in, which come in the list's own order. A new car goes to the end. */
	arrange(numbers: number[]): number[] {
		return this.sort === null ? numbers : keepShownOrder(this.#order, numbers);
	}
}
