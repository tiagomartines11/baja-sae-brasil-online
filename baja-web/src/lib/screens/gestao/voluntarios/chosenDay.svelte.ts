/**
 * The day on the screen of "Mapa" and of "Dia". It is in the address too
 * (&dia=2099-03-20), so that a link from one page opens the other on the same
 * day, and a page that is loaded again is still on it.
 */
import { goto } from '$app/navigation';
import { page } from '$app/state';
import { openingDay, type Allocation } from './allocation.ts';

/** @param address of the page, which already has its "?" */
export const withDay = (address: string, day: string | null) => (day === null ? address : `${address}&dia=${day}`);

export class ChosenDay {
	readonly #address: string;
	#asked = $state<string | null>(null);

	constructor(address: string) {
		this.#address = address;
		this.#asked = page.url.searchParams.get('dia');
	}

	/** The one HR chose. Without one, or with a day this event does not have: today during the event, or the first. */
	on(board: Pick<Allocation, 'days' | 'now'>): string | null {
		return this.#asked !== null && board.days.includes(this.#asked) ? this.#asked : openingDay(board);
	}

	choose(day: string): void {
		this.#asked = day;
		void goto(withDay(this.#address, day), { replace: true, shallow: true });
	}
}
