/**
 * The roles of the judge area that come with an activity: what the page says
 * (always "acesso": "papel" was read as somebody's rank),
 * and sending a long list in parts. Nothing is given or taken away by itself.
 */
import type { components } from '#lib/api/app-api.d.ts';

type Schemas = components['schemas'];
export type JudgeRoles = Schemas['JudgeRoles'];
export type JudgeRolesDone = Schemas['JudgeRolesDone'];
export type RoleToGive = JudgeRoles['give'][number];
export type RoleToTake = JudgeRoles['take'][number];
export type ActivityRole = JudgeRoles['activities'][number];

/** How many the server takes at once. */
export const AT_ONCE = 20;

/** Somebody may need two roles, for two activities: this tells them apart. */
export const keyOf = ({ person, activity }: Pick<RoleToGive, 'person' | 'activity'>): string => `${person}-${activity}`;

export interface Outcome {
	done: number;
	refused: { name: string; reason: string }[];
	/** The page as it is now, or null when nothing was sent. */
	now: JudgeRoles | null;
}

/**
 * Sends the list in parts, one after the other. If one part fails, the ones
 * before it are done, and `onpart` already has the page as they left it.
 */
export async function inParts<One extends { name: string }>(all: One[], send: (part: One[]) => Promise<JudgeRolesDone>, onpart: (now: JudgeRolesDone) => void): Promise<Outcome> {
	const outcome: Outcome = { done: 0, refused: [], now: null };
	for (let start = 0; start < all.length; start += AT_ONCE) {
		const part = all.slice(start, start + AT_ONCE);
		const answer = await send(part);
		outcome.done += answer.done;
		outcome.refused.push(...answer.refused.map(({ index, reason }) => ({ name: part[index].name, reason })));
		outcome.now = answer;
		onpart(answer);
	}
	return outcome;
}

/** "3 acessos dados. Ana Teste: a pessoa ainda não conectou a conta do fórum." */
export function outcomeLine({ done, refused }: Outcome, what: 'give' | 'take'): string {
	const word = what === 'give' ? ['acesso dado', 'acessos dados'] : ['acesso tirado', 'acessos tirados'];
	const first = done === 0 ? `Nenhum ${word[0]}.` : `${done} ${done === 1 ? word[0] : word[1]}.`;
	return [first, ...refused.map(({ name, reason }) => `${name}: ${reason}`)].join(' ');
}

/** What one activity needs, in words. */
export function needLine({ role, roles, place }: ActivityRole): string {
	if (role === null) return 'Não precisa de acesso';
	const name = roles.find(({ code }) => code === role)?.name ?? role;
	return place === null ? `${name}, mas não há onde dar: ligue a rodada ao evento e a atividade à prova` : `${name} em ${place}`;
}
