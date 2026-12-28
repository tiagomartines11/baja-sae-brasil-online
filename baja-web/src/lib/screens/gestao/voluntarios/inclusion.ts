/**
 * Somebody who never signed up gets a place, at the event's desk. The page is
 * IncludeDialog.svelte. The steps after choosing are those of any change
 * (allocationChange.svelte.ts), and this is what differs: other addresses, and a
 * person who has no number yet. The window calls them number zero from beginning
 * to end, also once they have a real one: it asks "was zero told?".
 */
import type { components } from '#lib/api/app-api.d.ts';
import type { Inclusion, Post } from './allocationChange.svelte.ts';

type Schemas = components['schemas'];
export type Found = Schemas['FoundToInclude'];
export type Included = Schemas['AllocationIncluded'];
export type By = 'cpf' | 'email' | 'phone';
export interface Search {
	by: By;
	typed: string;
}

export const WHO_INCLUDES = 'Quem pode incluir alguém que não se inscreveu é quem tem o papel “Inclusão de última hora”.';
export const BY: { value: By; text: string }[] = [
	{ value: 'cpf', text: 'CPF' },
	{ value: 'email', text: 'E-mail' },
	{ value: 'phone', text: 'Celular' }
];
/** Under a name that the search found. */
export const foundText = ({ state, why, must_complete }: Pick<Found, 'state' | 'why' | 'must_complete'>): string =>
	({ can_include: must_complete ? 'Tem registro, e falta completar o cadastro.' : 'Já tem cadastro.', has_place: 'Já tem lugar nesta parte do evento. Procure pelo nome em “Pessoas”.', signed_up: 'Já se inscreveu. Chame pela lista de espera.', cannot: why ?? 'Não pode ser incluída.' })[state];

/** Sends to an address under round/allocation/, with what is typed in the body and never in the address. */
type Send = <Answer>(path: string, body: Record<string, unknown>) => Promise<Answer>;

/**
 * What Change sends, for an inclusion.
 *
 * After a lost connection it looks for the person again: only somebody who was
 * saved has a number to ask about.
 */
export function inclusionPost(send: Send, search: () => Search): Post {
	return async <Answer>(path: 'change' | 'was-saved', body: Record<string, unknown>): Promise<Answer> => {
		if (path === 'change') {
			const { who, teams, to } = body.change as Inclusion;
			const { rehearsal, mark, tell, reason, confirmed } = body;
			const message = (body.messages as Record<number, string> | undefined)?.[0];
			const answer = await send<Included>('include', { who, teams, to, rehearsal, mark, tell, reason, confirmed, message });
			return { ...answer, people: answer.people.map((one) => ({ ...one, person: 0 })) } as Answer;
		}
		const { people } = await send<{ people: Found[] }>('include/find', { ...search() });
		// A family may share an e-mail: it may be any of those who have a place.
		for (const { state, person } of people) {
			if (state !== 'has_place' || person === null) continue;
			const answer = await send<Schemas['AllocationWasSaved']>('was-saved', { since: body.since, people: [person] });
			if (answer.saved) return { ...answer, told_people: answer.told_people.map(() => 0) } as Answer;
		}
		return { saved: false, told_people: [], board: null } as Answer;
	};
}
