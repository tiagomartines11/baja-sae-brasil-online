/**
 * The kitchen's pages, without a server or a browser: what the table shows,
 * and what the list looks like after a text gets its name.
 */
import { describe, expect, it } from 'vitest';
import { afterNaming, kitchenColumns, kitchenTable, listed, unconfirmedLine, waitingTexts, type KitchenList, type KitchenPeople, type KitchenText } from './kitchen.ts';

const count = (people: number, days: number[], no_day = 0) => ({ people, days, no_day });
/** Two days. Ten people, one of them with no day yet. */
const list = (changes: Partial<KitchenList> = {}): KitchenList => ({
	days: ['2027-03-18', '2027-03-19'],
	everybody: count(10, [8, 5], 1),
	restrictions: [{ name: 'Amendoim', count: count(1, [1, 0]) }],
	unnamed: count(2, [2, 1]),
	untold: count(0, [0, 0]),
	silent: count(1, [0, 0], 1),
	unconfirmed: 0,
	...changes
});

describe('the caterer’s table', () => {
	it('has the total, each day, and those with no day yet', () => {
		const table = kitchenTable(list());
		expect(table.everybody.cells).toEqual([10, 8, 5, 1]);
		expect(table.restrictions).toEqual([{ key: 'Amendoim', name: 'Amendoim', cells: [1, 1, 0, 0] }]);
	});

	it('sorts by any column, and whom we do not know about stays a group of its own', () => {
		const long = list({ restrictions: [{ name: 'Vegana', count: count(5, [1, 4]) }, { name: 'Água de coco', count: count(2, [2, 0]) }] });
		const names = (sort: string) => kitchenTable(long, sort).restrictions.map(({ name }) => name);
		expect([names('name'), names('-name'), names('')]).toEqual([['Água de coco', 'Vegana'], ['Vegana', 'Água de coco'], ['Vegana', 'Água de coco']]);
		// One day only: on the 18th there are more people with "Água de coco", and in the whole event fewer.
		expect([names('-day-2027-03-18')[0], names('-people')[0]]).toEqual(['Água de coco', 'Vegana']);
		expect(kitchenTable(long, 'people').unknown.map(({ key }) => key)).toEqual(['untold', 'silent', 'unnamed']);
	});

	it('has one header for each number, in the same order', () => {
		// If they came apart, a column would sort by its neighbour's numbers.
		const columns = kitchenColumns(list());
		expect(columns.map(({ label }) => label)).toEqual(['Restrição', 'Pessoas', 'qui., 18/03', 'sex., 19/03', 'Ainda sem dia']);
		expect(columns).toHaveLength(1 + kitchenTable(list()).everybody.cells.length);
	});

	it('has no column for "no day yet" when everybody has one', () => {
		const table = kitchenTable(list({ everybody: count(10, [8, 5]), silent: count(1, [1, 0]) }));
		expect(table.hasNoDay).toBe(false);
		expect(table.everybody.cells).toEqual([10, 8, 5]);
	});

	it('always shows whom we do not know how to feed, also when it is nobody', () => {
		// An allergy nobody read must not be missing without a word.
		expect(kitchenTable(list()).unknown.map(({ key, cells }) => [key, cells[0]])).toEqual([['unnamed', 2], ['untold', 0], ['silent', 1]]);
	});

	it('says how many have not confirmed, and says nothing for none', () => {
		expect(unconfirmedLine(0)).toBeNull();
		expect(unconfirmedLine(1)).toMatch(/^1 pessoa respondeu/);
		expect(unconfirmedLine(3)).toMatch(/^3 pessoas responderam/);
	});
});

describe('after a text gets its name', () => {
	const text = (form: number, written: string, names: string[] = []): KitchenText => ({ form, question: 5, text: written, names, suggestion: [] });
	const person = (id: number, ...texts: KitchenText[]) => ({ id, name: `Pessoa ${id}`, days: [], is_confirmed: true, ticked: [], is_untold: false, texts });
	const people: KitchenPeople = {
		names: ['Lactose', 'Vegana'],
		people: [person(1, text(11, 'amendoim')), person(2, text(12, ' Amendoim ')), person(3, text(13, 'não gosto de amendoim')), person(4, text(14, 'amendoim', ['Lactose']))]
	};
	const after = afterNaming(people, people.people[0].texts[0], ['Alergia a amendoim']);
	const textsOf = (id: number) => after.people[id - 1].texts[0];

	it('the text has its name, and what was written did not change', () => {
		expect(textsOf(1)).toMatchObject({ text: 'amendoim', names: ['Alergia a amendoim'] });
	});

	it('the very same text of somebody else gets a suggestion, not a name', () => {
		expect(textsOf(2)).toMatchObject({ names: [], suggestion: ['Alergia a amendoim'] });
		expect(waitingTexts(after.people)).toBe(2);
	});

	it('a text that only looks like it gets nothing', () => {
		// Not liking peanuts and being allergic to them are not the same to a cook.
		expect(textsOf(3)).toMatchObject({ names: [], suggestion: [] });
	});

	it('a name that somebody gave already is left alone', () => {
		expect(textsOf(4)).toMatchObject({ names: ['Lactose'], suggestion: [] });
	});

	it('the new name can be chosen for the next text, once', () => {
		expect(after.names).toEqual(['Alergia a amendoim', 'Lactose', 'Vegana']);
		expect(afterNaming(after, textsOf(2), ['alergia a AMENDOIM']).names).toHaveLength(3);
	});

	it('taking the name away leaves the text waiting again', () => {
		const again = afterNaming(after, textsOf(1), []);
		expect(again.people[0].texts[0]).toMatchObject({ names: [], suggestion: [] });
	});
});

it('writes names as people do', () => {
	expect(listed(['Camarão', 'Amendoim', 'Soja'])).toBe('Camarão, Amendoim e Soja');
});
