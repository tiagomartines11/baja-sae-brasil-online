/**
 * The list of registrations: filters, pages, and which ones are marked.
 *
 * WHAT IS SEARCHED IS NOT IN THE ADDRESS. A name there would stay in the
 * browser's history and in the server's log. It is kept here, in memory, so
 * that coming back from somebody's record finds the list as it was.
 *
 * While a new page is on its way the old one stays on the screen (isLoading),
 * and nothing moves.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import { API, type RegistrationItem } from './words.ts';

export interface Filters {
	state: string;
	text: string;
	rank: string;
	identity: string;
	cpf: string;
}
interface Page {
	items: RegistrationItem[];
	total: number;
	page: number;
	pages: number;
}
type Results = { results: { id: number; approved: boolean; problem: string | null }[] };
type Seen = components['schemas']['RegistrationSeen'];

/** Those waiting for HR: what the page is for. */
const AT_FIRST: Filters = { state: 'em_analise', text: '', rank: '', identity: '', cpf: '' };

export const canApproveWithOthers = (item: RegistrationItem) => item.state === 'em_analise' && item.to_check.length === 0;

export class RegistrationList {
	readonly program: string;
	filters = $state.raw<Filters>(AT_FIRST);
	current = $state.raw<Page | null>(null);
	/** The numbers of the marked registrations. Always of the page shown. */
	marked = $state.raw<readonly number[]>([]);
	isLoading = $state(false);
	error = $state('');
	/** What the last "Aprovar" did, in a sentence. */
	outcome = $state('');
	#newest = 0;

	constructor(program: string) {
		this.program = program;
	}

	get canBeMarked(): RegistrationItem[] {
		return this.current?.items.filter(canApproveWithOthers) ?? [];
	}

	get markedItems(): RegistrationItem[] {
		return this.canBeMarked.filter((item) => this.marked.includes(item.id));
	}

	async load(page = this.current?.page ?? 1): Promise<void> {
		const request = ++this.#newest;
		this.isLoading = true;
		this.error = '';
		try {
			const filters = Object.fromEntries(Object.entries(this.filters).filter(([, value]) => value.trim() !== ''));
			const answer = await session.send<Page>('POST', `${API}/registrations?prog=${this.program}`, { filters, page });
			if (request !== this.#newest) return; // An older search, answered late.
			// The last one of the last page was approved: that page is gone.
			if (answer.items.length === 0 && answer.page > 1) return await this.load(answer.pages);
			this.current = answer;
			this.marked = [];
		} catch (cause) {
			if (request === this.#newest) this.error = cause instanceof ApiError ? cause.message : 'Não foi possível carregar a lista. Tente de novo.';
		} finally {
			if (request === this.#newest) this.isLoading = false;
		}
	}

	filter(change: Partial<Filters>): Promise<void> {
		this.filters = { ...this.filters, ...change };
		this.outcome = '';
		return this.load(1);
	}

	mark(id: number, isMarked: boolean): void {
		const others = this.marked.filter((other) => other !== id);
		this.marked = isMarked ? [...others, id] : others;
	}

	markAll(isMarked: boolean): void {
		this.marked = isMarked ? this.canBeMarked.map((item) => item.id) : [];
	}

	/** Each with the rank it has, or the one suggested. The server looks at each one again. */
	async approveMarked(): Promise<void> {
		const items = this.markedItems;
		const { results } = await session.send<Results>('POST', `${API}/registrations/approve?prog=${this.program}`, {
			items: items.map(({ id, sent_at }) => ({ id, sent_at }))
		});
		this.outcome = outcomeOf(items, results);
		await this.load();
	}
}

/** "2 cadastros aprovados. Não aprovados: Caio, Davi. Abra cada um para ver por quê." */
export function outcomeOf(items: RegistrationItem[], results: Results['results']): string {
	const approved = results.filter((result) => result.approved).length;
	const refused = results.filter((result) => !result.approved).map((result) => items.find((item) => item.id === result.id)?.name ?? '');
	const first = approved === 0 ? 'Nenhum cadastro aprovado.' : approved === 1 ? '1 cadastro aprovado.' : `${approved} cadastros aprovados.`;
	return refused.length === 0 ? first : `${first} ${refused.length === 1 ? 'Não aprovado' : 'Não aprovados'}: ${refused.join(', ')}. Abra para ver por quê.`;
}

/** What is on the screen, to send with a decision: the server compares it with what is true now. */
export const seenOf = (item: Pick<RegistrationItem, 'state' | 'sent_at'>): Seen => ({ state: item.state, sent_at: item.sent_at });

const lists: Record<string, RegistrationList> = {};
/** The same list each time the page is opened, until the browser tab is reloaded. */
export function listOf(program: string): RegistrationList {
	return (lists[program] ??= new RegistrationList(program));
}
