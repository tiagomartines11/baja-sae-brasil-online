/**
 * The allocation for who leads an activity, in words (BAJAAPP-174): who works in
 * their activities on a day, and where each one could go.
 *
 * The server decides what is possible. What is here only spares them from
 * pressing something that would be refused.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { firstName, hoursOf } from './allocation.ts';
import { counted } from './rounds.ts';

type Schemas = components['schemas'];
export type LedAllocation = Schemas['LedAllocation'];
export type LedActivity = Schemas['LedAllocationActivity'];
export type LedPerson = LedActivity['people'][number];
export type LedDay = LedAllocation['days'][number];
export type LedAllocationChange = Schemas['LedAllocationChange'];
export type LedAllocationChanged = Schemas['LedAllocationChanged'];

/** The page opens on today, or on the next day with work, or on the last one. */
export function openingDay({ days, today }: Pick<LedAllocation, 'days' | 'today'>): LedDay | null {
	return days.find(({ day }) => day === null || day >= today) ?? days[days.length - 1] ?? null;
}

/** Under the button of a day: "12 pessoas". Somebody on a place of two activities is one person. */
export const peopleOn = ({ activities }: LedDay) => counted(new Set(activities.flatMap(({ people }) => people.map(({ person }) => person))).size, 'pessoa', 'pessoas');

/** "4 de 5, mais 2 no lugar padrão". */
export const countText = ({ count, by_default }: Pick<LedActivity, 'count' | 'by_default'>) =>
	[count, by_default === 0 ? null : count === null ? `${by_default} no lugar padrão` : `mais ${by_default} no lugar padrão`].filter((part) => part !== null).join(', ');

export const nameOf = ({ activities }: Pick<LedAllocation, 'activities'>, id: number) => activities.find((one) => one.id === id)?.name ?? '';

/** The activities of the place somebody is on. Most have one. */
const activitiesOn = ({ activities }: LedDay, line: number) => activities.filter(({ people }) => people.some((one) => one.line === line)).map(({ id }) => id);

/** Where this person is: "Tenda 1, 08:00 às 18:00". */
export const whereIs = (board: LedAllocation, day: LedDay, person: LedPerson) =>
	[activitiesOn(day, person.line).map((id) => nameOf(board, id)).join(' ou '), hoursOf(person)].filter((part) => part !== '').join(', ');

export interface Destination {
	id: number;
	name: string;
	level: number;
	/** How many are there that day: "4 de 5". */
	count: string;
}
/** Every activity they lead but the one this person is in. Full ones too: an extra place opens. */
export function destinations(board: LedAllocation, day: LedDay, person: LedPerson): Destination[] {
	const here = activitiesOn(day, person.line);
	return board.activities
		.filter(({ id, is_led }) => is_led && !(here.length === 1 && here[0] === id))
		.map(({ id, name, level }) => {
			const there = day.activities.find((one) => one.id === id);
			return { id, name, level, count: there === undefined ? '' : countText(there) };
		});
}

/** Who could take the place of this person, and give them theirs: at the same hours, in another activity. */
export function partners(board: LedAllocation, day: LedDay, person: LedPerson): { person: LedPerson; where: string }[] {
	const here = activitiesOn(day, person.line).join();
	const found = new Map<number, { person: LedPerson; where: string }>();
	for (const other of day.activities.flatMap(({ people }) => people)) {
		const isPossible = other.person !== person.person && other.why_not === null && other.place_from === person.place_from && other.to === person.to && activitiesOn(day, other.line).join() !== here;
		if (isPossible) found.set(other.person, { person: other, where: whereIs(board, day, other) });
	}
	return [...found.values()].sort((a, b) => a.person.name.localeCompare(b.person.name, 'pt-BR'));
}

/** What the window says happens to one person, before it is saved. */
export function toldLine({ name, would_be_told, cannot_tell }: { name: string; would_be_told: boolean; cannot_tell: string | null }): string {
	if (cannot_tell !== null) return cannot_tell;
	return would_be_told ? `${firstName(name)} recebe um aviso agora, na página e por e-mail.` : `Nada muda no que ${firstName(name)} lê, então não há aviso.`;
}
