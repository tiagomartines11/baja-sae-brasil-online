/**
 * The list of registrations: a PagedList in which some can be marked, to
 * approve them together.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { session } from '#lib/session/session.svelte.ts';
import { PagedList } from './pagedList.svelte.ts';
import { API, type RegistrationItem } from './words.ts';

type Filters = {
	state: string;
	text: string;
	rank: string;
	identity: string;
	cpf: string;
};
type Results = { results: { id: number; approved: boolean; problem: string | null }[] };
type Seen = components['schemas']['RegistrationSeen'];

/** Those waiting for HR: what the page is for. */
const AT_FIRST: Filters = { state: 'em_analise', text: '', rank: '', identity: '', cpf: '' };

export const canApproveWithOthers = (item: RegistrationItem) => item.state === 'em_analise' && item.to_check.length === 0;

export class RegistrationList extends PagedList<RegistrationItem, Filters> {
	readonly program: string;
	/** The numbers of the marked registrations. Always of the page shown. */
	marked = $state.raw<readonly number[]>([]);

	constructor(program: string) {
		super(`${API}/registrations?prog=${program}`, AT_FIRST);
		this.program = program;
	}

	protected override arrived(): void {
		this.marked = [];
	}

	get canBeMarked(): RegistrationItem[] {
		return this.current?.items.filter(canApproveWithOthers) ?? [];
	}

	get markedItems(): RegistrationItem[] {
		return this.canBeMarked.filter((item) => this.marked.includes(item.id));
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
