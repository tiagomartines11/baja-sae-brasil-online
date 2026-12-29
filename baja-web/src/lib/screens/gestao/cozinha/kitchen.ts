/**
 * The kitchen's two pages: the caterer's list, with nobody's name, and the
 * one where the free texts get a name.
 *
 * It is health data. Nothing here goes into an address or stays in the
 * browser: closing the page is enough to forget it.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { sortRows } from '#lib/components/sorting.svelte.ts';
import { dayLabel } from '#lib/screens/voluntarios/dates.ts';

type Schemas = components['schemas'];
export type Kitchens = Schemas['Kitchens'];
export type Kitchen = Kitchens['rounds'][number];
export type KitchenCount = Schemas['KitchenCount'];
export type KitchenList = Schemas['KitchenList'];
export type KitchenPeople = Schemas['KitchenPeople'];
export type KitchenPerson = KitchenPeople['people'][number];
export type KitchenText = KitchenPerson['texts'][number];

export const API = '/manage/volunteers/kitchen';

/** The columns: the name, and then the same as in Row's cells. */
export function kitchenColumns({ days, everybody }: KitchenList): { code: string; label: string }[] {
	return [
		{ code: 'name', label: 'Restrição' },
		{ code: 'people', label: 'Pessoas' },
		...days.map((day) => ({ code: `day-${day}`, label: dayLabel(day) })),
		...(everybody.no_day > 0 ? [{ code: 'no-day', label: 'Ainda sem dia' }] : [])
	];
}

export interface Row {
	key: string;
	name: string;
	/** The total, each day, and those with no day yet when there is any. */
	cells: number[];
}

/**
 * The kitchen's table. People nobody knows how to feed yet are rows like the
 * others, also with zero: a zero says that nobody was forgotten.
 *
 * @param sort the chosen column, by its code in kitchenColumns(). Each of the two
 *   groups is sorted by itself: whom we do not know about never gets lost among
 *   the restrictions. "everybody" is the total, and stays at the end
 */
export function kitchenTable(list: KitchenList, sort = ''): { hasNoDay: boolean; everybody: Row; restrictions: Row[]; unknown: Row[] } {
	const hasNoDay = list.everybody.no_day > 0;
	const row = (key: string, name: string, { people, days, no_day }: KitchenCount): Row => ({ key, name, cells: [people, ...days, ...(hasNoDay ? [no_day] : [])] });
	const codes = kitchenColumns(list).map(({ code }) => code);
	const inOrder = (rows: Row[]) => sortRows(rows, sort, ({ name, cells }, column) => (column === 'name' ? name : cells[codes.indexOf(column) - 1]));
	return {
		hasNoDay,
		everybody: row('everybody', 'Todas as pessoas', list.everybody),
		restrictions: inOrder(list.restrictions.map(({ name, count }) => row(name, name, count))),
		unknown: inOrder([
			row('unnamed', 'Escreveu algo que a organização ainda vai conferir', list.unnamed),
			row('untold', 'Marcou “Outra” e não escreveu qual', list.untold),
			row('silent', 'Não respondeu', list.silent)
		])
	};
}

/** "3 pessoas ainda não confirmaram…", or null when all did. */
export function unconfirmedLine(people: number): string | null {
	if (people === 0) return null;
	return people === 1
		? '1 pessoa respondeu ao se inscrever e ainda não confirmou. Ela já está na conta.'
		: `${people} pessoas responderam ao se inscrever e ainda não confirmaram. Elas já estão na conta.`;
}

/** How many texts still have no name. */
export const waitingTexts = (people: KitchenPerson[]): number => people.flatMap(({ texts }) => texts).filter(({ names }) => names.length === 0).length;

/** As the server compares two texts: only capitals and spaces make no difference. */
const sameText = (text: string) => text.trim().replace(/\s+/g, ' ').toLowerCase();

/**
 * The list after one text got its names, without asking for everybody's
 * answers again. Whoever wrote the very same gets the names as a suggestion:
 * a person still has to confirm it.
 */
export function afterNaming(list: KitchenPeople, named: KitchenText, names: string[]): KitchenPeople {
	const isIt = ({ form, question }: KitchenText) => form === named.form && question === named.question;
	const known = new Set(list.names.map(sameText));
	const added = names.filter((name) => !known.has(sameText(name)));
	return {
		names: added.length === 0 ? list.names : [...list.names, ...added].sort((a, b) => a.localeCompare(b, 'pt-BR')),
		people: list.people.map((person) => ({
			...person,
			texts: person.texts.map((text) => {
				if (isIt(text)) return { ...text, names, suggestion: [] };
				const learns = names.length > 0 && text.names.length === 0 && sameText(text.text) === sameText(named.text);
				return learns ? { ...text, suggestion: names } : text;
			})
		}))
	};
}

/** "Camarão", "Camarão e Amendoim", "Camarão, Amendoim e Soja". */
export const listed = (names: string[]): string => new Intl.ListFormat('pt-BR', { type: 'conjunction' }).format(names);
