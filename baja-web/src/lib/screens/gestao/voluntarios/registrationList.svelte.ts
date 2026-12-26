/**
 * The list of registrations: a PagedList in which some can be marked, to
 * approve them together. Filtered by what they answered about teams, it is
 * for reading those answers, and marking is to say "Sem impedimento".
 */
import type { components } from '#lib/api/app-api.d.ts';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import { PagedList } from './pagedList.svelte.ts';
import { API, type RegistrationItem } from './words.ts';

type Filters = {
	state: string;
	text: string;
	rank: string;
	identity: string;
	cpf: string;
	/** aguarda: nobody of HR read what they wrote about teams. */
	relation: string;
	/** Something for HR to look at: ATTENTION in words.ts. */
	attention: string;
};
type Results = { results: { id: number; approved: boolean; problem: string | null }[] };
type Cleared = { results: { id: number; marked: boolean; problem: string | null }[] };
type Seen = components['schemas']['RegistrationSeen'];

/** Those waiting for HR: what the page is for. */
const AT_FIRST: Filters = { state: 'em_analise', text: '', rank: '', identity: '', cpf: '', relation: '', attention: '' };

export const canApproveWithOthers = (item: RegistrationItem) => item.state === 'em_analise' && item.to_check.length === 0;

export const isWaitingForEvaluation = (item: RegistrationItem) => item.relation !== null && item.relation.result === null;

export class RegistrationList extends PagedList<RegistrationItem, Filters> {
	readonly program: string;
	/** The numbers of the marked registrations. Always of the page shown. */
	marked = $state.raw<readonly number[]>([]);
	/** Whether the page SHOWN is of answers about teams. The filter changes before the answer comes. */
	isAboutRelations = $state(false);

	constructor(program: string) {
		super(`${API}/registrations?prog=${program}`, AT_FIRST);
		this.program = program;
	}

	protected override arrived(): void {
		this.marked = [];
		this.isAboutRelations = this.filters.relation !== '' && this.filters.relation !== 'nenhuma';
	}

	/** Somebody already approved may have answered something else since, so these are looked for in every state. */
	filterRelation(relation: string): Promise<void> {
		return this.filter({ relation, state: relation === '' ? AT_FIRST.state : '' });
	}

	/** Most of these people were approved long ago. */
	filterAttention(attention: string): Promise<void> {
		return this.filter({ attention, state: attention === '' ? AT_FIRST.state : '' });
	}

	get canBeMarked(): RegistrationItem[] {
		return this.current?.items.filter(this.isAboutRelations ? isWaitingForEvaluation : canApproveWithOthers) ?? [];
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

	/** "Sem impedimento" for the marked ones. Each goes with the number of the answer that was read here. */
	async clearMarked(): Promise<void> {
		const items = this.markedItems;
		try {
			const { results } = await session.send<Cleared>('POST', `${API}/relations/clear?prog=${this.program}`, {
				items: items.map(({ id, relation }) => ({ id, relation: relation?.id }))
			});
			this.outcome = clearedOf(items, results);
			await this.load();
		} catch (cause) {
			this.error = cause instanceof ApiError ? cause.message : 'Não foi possível guardar. Tente de novo.';
		}
	}
}

/** "2 respostas sem impedimento. Ficou de fora: Bia (mudou a resposta)." */
export function clearedOf(items: RegistrationItem[], results: Cleared['results']): string {
	const count = results.filter((result) => result.marked).length;
	const skipped = results.filter((result) => !result.marked).map((result) => `${items.find((item) => item.id === result.id)?.name ?? ''} (${result.problem})`);
	const first = count === 0 ? 'Nada foi marcado.' : count === 1 ? '1 resposta sem impedimento.' : `${count} respostas sem impedimento.`;
	return skipped.length === 0 ? first : `${first} ${skipped.length === 1 ? 'Ficou' : 'Ficaram'} de fora: ${skipped.join(', ')}.`;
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
