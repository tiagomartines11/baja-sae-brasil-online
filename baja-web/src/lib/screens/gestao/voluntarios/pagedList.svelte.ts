/**
 * A list of people that comes a page at a time, with filters.
 *
 * WHAT IS SEARCHED IS NOT IN THE ADDRESS. A name there would stay in the
 * browser's history and in the server's log. It is kept here, in memory, so
 * that coming back from somebody's record finds the list as it was.
 *
 * While a new page is on its way the old one stays on the screen (isLoading),
 * and nothing moves.
 */
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';

export interface ListPage<Item> {
	items: Item[];
	total: number;
	page: number;
	pages: number;
}

export class PagedList<Item, Filters extends Record<string, string>> {
	readonly address: string;
	/** What goes with the filters in every request. */
	readonly about: Record<string, unknown>;
	filters: Filters = $state.raw({} as Filters);
	/** The column they chose, as the server takes it: "name", or "-name" the other way round. Blank: the list's own order. */
	sort = $state('');
	current = $state.raw<ListPage<Item> | null>(null);
	isLoading = $state(false);
	error = $state('');
	/** What the last button did, in a sentence. */
	outcome = $state('');
	#newest = 0;

	constructor(address: string, atFirst: Filters, about: Record<string, unknown> = {}) {
		this.address = address;
		this.about = about;
		this.filters = atFirst;
	}

	/** The filters in use, as the server takes them: without the blank ones. */
	get asked(): Partial<Filters> {
		return Object.fromEntries(Object.entries(this.filters).filter(([, value]) => value.trim() !== '')) as Partial<Filters>;
	}

	async load(page = this.current?.page ?? 1): Promise<void> {
		const request = ++this.#newest;
		this.isLoading = true;
		this.error = '';
		try {
			const answer = await session.send<ListPage<Item>>('POST', this.address, { ...this.about, filters: this.asked, ...(this.sort === '' ? {} : { sort: this.sort }), page });
			if (request !== this.#newest) return; // An older search, answered late.
			// The last one of the last page is not in the list any more: that page is gone.
			if (answer.items.length === 0 && answer.page > 1) return await this.load(answer.pages);
			this.current = answer;
			this.arrived();
		} catch (cause) {
			if (request === this.#newest) this.error = cause instanceof ApiError ? cause.message : 'Não foi possível carregar a lista. Tente de novo.';
		} finally {
			if (request === this.#newest) this.isLoading = false;
		}
	}

	/** Another page is on the screen. */
	protected arrived(): void {}

	/** The list has pages, so it is the server that sorts it, and it starts again from the first. */
	sortBy(sort: string): Promise<void> {
		this.sort = sort;
		return this.load(1);
	}

	filter(change: Partial<Filters>): Promise<void> {
		this.filters = { ...this.filters, ...change };
		this.outcome = '';
		return this.load(1);
	}
}
