import { describe, expect, it } from 'vitest';
import type { AllocatedPerson, Allocation, AllocationLine } from './allocation.ts';
import {
	areasOf, balanceOf, busyOn, byArea, cellWords, changeTo, dayLineOf, dayTotal, dayWords, freeOn, inTheOrderOf, isInFilter, isShort, outsideWords, peopleRows, personValue, rowsOf, sectionsOf, summaryDays,
	type AllocationCell
} from './map.ts';
import { sortRows } from '#lib/components/sorting.svelte.ts';

/**
 * What "Mapa", "Dia" and "Pessoas" say. No browser and no server here: only the
 * functions that choose the words, the colours and the order.
 *
 * THE EVENT of these tests has two days, Friday and Saturday, and two areas:
 *
 *     Projeto            number 1
 *       Suspensão        number 2
 *     Final              number 3
 *
 * All names are invented.
 */
const [FRI, SAT] = ['2099-03-20', '2099-03-21'];
const ACTIVITIES = [{ id: 1, name: 'Projeto', level: 0 }, { id: 2, name: 'Suspensão', level: 1 }, { id: 3, name: 'Final', level: 0 }];

const cell = (change: Partial<AllocationCell> = {}): AllocationCell => ({ day: FRI, activity: 1, people: 4, asked: 4, default: 0, missing: [], text: '4 de 4', ...change });
const line = (change: Partial<AllocationLine> = {}): AllocationLine => ({
	id: 1, kind: 'asked', day: FRI, from: '08:00', to: '18:00', activities: [{ id: 1, name: 'Projeto' }], committee: false, rank: null, credential: null, note: null, is_closed: false, places: 2, missing: 0, placed: [], ...change
});
const on = (...people: number[]) => people.map((person) => ({ person, since: null, warnings: [], must_move: false }));
const person = (id: number, name: string, days: string[] = [], change: Partial<AllocatedPerson> = {}): AllocatedPerson => ({
	id, name, nickname: null, role: 'Assessor', photo: null, phone: null, has_confirmed: false, included: null, free: days.map((day) => ({ day, periods: [] })), ...change
});
const board = (change: Partial<Allocation>): Allocation => ({
	id: 1, name: 'Etapa', event: 1, event_name: 'Evento', is_draft: false, kind: 'presenca', from: FRI, to: SAT, linked_event: null, published_at: '2099-01-10T10:00:00-03:00', untold: 0, told: 0, may_tell: true,
	including: 'not_now', now: { day: '2099-01-10', time: '10:00' }, days: [FRI, SAT], hours: { from: '08:00', to: '18:00' }, activities: ACTIVITIES, cells: [], lines: [], people: [], ...change
});

describe('the areas', () => {
	it('what is under an activity belongs to its area, and each area has a colour by its order in the event', () => {
		const areas = areasOf(ACTIVITIES);
		expect(areas.get(2)).toEqual({ id: 1, name: 'Projeto', colour: 1 });
		expect(areas.get(3)).toEqual({ id: 3, name: 'Final', colour: 2 });
	});
	it('the ninth area has no colour of its own: one of the others, used twice, would say that they are the same', () => {
		const many = Array.from({ length: 9 }, (_, i) => ({ id: i, name: `Área ${i}`, level: 0 }));
		expect([7, 8].map((id) => areasOf(many).get(id)?.colour)).toEqual([8, 0]);
	});
});

describe('a cell, which is an activity on a day', () => {
	const words = (change: Partial<AllocationCell>) => {
		const { main, rest, fullness } = cellWords(cell(change));
		return [main, rest, fullness];
	};
	it('says in words how many are missing or too many. The colour only repeats it', () => {
		expect(words({})).toEqual(['✓', '4/4', 'full']);
		expect(words({ people: 4, asked: 6 })).toEqual(['−2', '4/6', 'third']);
		expect(words({ people: 5 })).toEqual(['+1', '5/4', 'over']);
	});
	it('is redder the larger the part that is missing, and not the number: 2 of 20 is little, and 2 of 6 is a lot', () => {
		expect(words({ people: 18, asked: 20 })[2]).toBe('few');
		expect(words({ people: 3, asked: 4 })[2]).toBe('quarter');
		expect(words({ people: 2, asked: 3 })[2]).toBe('third');
	});
	// João: "If the number is right but a rank that was asked for is missing, the cell shows it as not complete".
	it('with the right number, and without the judge that was asked for, is not complete', () => {
		const missing = [{ count: 1, what: 'juiz' }];
		expect(words({ missing })).toEqual(['4/4', 'falta 1 juiz', 'few']);
		expect(isShort(cell({ missing }))).toBe(true);
		expect(words({ people: 3, missing })).toEqual(['−1', '3/4, falta 1 juiz', 'quarter']);
	});
	it('shows the people of the default activity apart, and never as too many', () => {
		expect(words({ people: 0, asked: 0, default: 12, text: null })).toEqual(['12', 'no padrão', 'none']);
		expect(words({ default: 3 })).toEqual(['✓', '4/4 · 3 no padrão', 'full']);
	});
	it('says so when nobody asked for people there', () => {
		expect(cellWords(undefined)).toMatchObject({ main: '–', spoken: 'nada pedido', fullness: 'none' });
		expect(words({ people: 1, asked: 0 })).toEqual(['+1', 'sem pedido', 'over']);
	});
	it('is read to a screen reader with the sentence of the server', () => {
		expect(cellWords(cell({ default: 2, text: '4 de 4, falta 1 juiz' })).spoken).toBe('4 de 4, falta 1 juiz, 2 no padrão');
	});
});

describe('the rows of the map', () => {
	const cells = [cell({ activity: 3, people: 1 }), cell({ activity: 2, people: 2 }), cell({ activity: 2, day: SAT })];
	it('are the activities with something on some day, under their area, in the order of the event', () => {
		expect(byArea(rowsOf({ activities: ACTIVITIES, cells })).map(({ area, rows }) => [area.name, rows.map(({ name }) => name)])).toEqual([['Projeto', ['Suspensão']], ['Final', ['Final']]]);
	});
	it('sorted by a day, the one that needs the most people comes first, and the one that asked for nobody is last both ways', () => {
		const rows = rowsOf({ activities: ACTIVITIES, cells: [...cells, cell({ activity: 1, day: SAT })] });
		const order = (sort: string) => sortRows(rows, sort, (row, day) => balanceOf(row.cells.get(day))).map(({ name }) => name);
		expect(order(FRI)).toEqual(['Final', 'Suspensão', 'Projeto']);
		expect(order(`-${FRI}`)).toEqual(['Suspensão', 'Final', 'Projeto']);
	});
});

describe('a whole day', () => {
	it('an extra person fills an empty place of the same activity, and of no other', () => {
		const lines = [
			line({ id: 1, places: 4, missing: 1, placed: on(1, 2, 3) }),
			line({ id: 2, kind: 'extra', places: 1, placed: on(4) }),
			line({ id: 3, places: 2, missing: 2, activities: [{ id: 3, name: 'Final' }] })
		];
		const total = dayTotal(board({ lines }), FRI);
		expect([total.asked, total.missing]).toEqual([6, 2]);
		expect(dayWords(total)).toEqual({ main: '−2', rest: '4/6' });
		expect(dayLineOf(total)).toBe('faltam 2');
	});
	it('a place for "Projeto ou Final" counts in both rows, and is one place in the day', () => {
		const both = line({ places: 2, missing: 2, activities: [{ id: 1, name: 'Projeto' }, { id: 3, name: 'Final' }] });
		expect(dayTotal(board({ lines: [both] }), FRI)).toMatchObject({ asked: 2, missing: 2 });
	});
	it('with the right number and without the judge, is not complete', () => {
		const total = dayTotal(board({ lines: [line({ placed: on(1, 2) })], cells: [cell({ people: 2, asked: 2, missing: [{ count: 1, what: 'juiz' }] })] }), FRI);
		expect(dayWords(total)).toEqual({ main: '2/2', rest: 'falta 1 pessoa certa' });
		expect(dayLineOf(total)).toBe('falta a pessoa certa');
	});
	it('is complete, or asks for nobody', () => {
		expect(dayWords(dayTotal(board({ lines: [line({ placed: on(1, 2) })] }), FRI))).toEqual({ main: '✓', rest: '2/2' });
		expect(dayWords(dayTotal(board({}), FRI))).toEqual({ main: '–', rest: 'nada pedido' });
	});
	it('who is free can come, and has nothing to do that day', () => {
		const people = [person(1, 'Ana', [FRI]), person(2, 'Bia', [SAT]), person(3, 'Caio', [FRI])];
		expect(freeOn(board({ people, lines: [line({ placed: on(3) })] }), FRI).map(({ name }) => name)).toEqual(['Ana']);
	});
	it('whoever has a place on the day is busy on that day only', () => {
		const lines = [line({ placed: on(3) }), line({ id: 2, kind: 'default', placed: on(4) }), line({ id: 3, day: SAT, placed: on(5) })];
		expect([...busyOn({ lines }, FRI)]).toEqual([3, 4]);
	});
	// HR fills one place after the other. The server would put 9 first now, and that would push the name they are about to press.
	it('a newer list of who could go keeps the order HR is reading, and whoever is new goes to the end', () => {
		const list = (...people: number[]) => people.map((person) => ({ person }));
		expect(inTheOrderOf(list(7, 8, 6), list(9, 6, 8))).toEqual(list(8, 6, 9));
		expect(inTheOrderOf([], list(9, 6, 8))).toEqual(list(9, 6, 8));
	});
});

describe('what somebody asked for', () => {
	const areas = areasOf(ACTIVITIES);
	it('"pediu Projeto" is beside whoever works outside every area they asked for', () => {
		const final = line({ activities: [{ id: 3, name: 'Final' }] });
		expect(outsideWords(final, [2], areas)).toBe('pediu Projeto'); // they asked for Suspensão, which is in Projeto
		expect(outsideWords(final, [1, 3], areas)).toBe(''); // their second choice is a choice too
		expect(outsideWords(line(), [2], areas)).toBe('');
	});
	it('nothing is said of who asked for nothing, nor of who waits on the default activity', () => {
		expect(outsideWords(line(), undefined, areas)).toBe('');
		expect(outsideWords(line({ kind: 'default' }), [3], areas)).toBe('');
	});
});

/*
 * Ana works in Final on Friday, asked for Projeto, and is free on Saturday.
 * Bia has nothing at all and can come on both days. Caio was included by HR,
 * and nobody asked him when he can come.
 */
describe('"Pessoas"', () => {
	const people = [
		person(1, 'Ana', [SAT]),
		person(2, 'Bia', [FRI, SAT], { role: null }),
		person(3, 'Caio', [], { included: { at: '2099-01-10T10:00:00-03:00', must_complete: true } as AllocatedPerson['included'] })
	];
	const lines = [line({ activities: [{ id: 3, name: 'Final' }], placed: on(1) })];
	const rows = peopleRows({ board: board({ people, lines }), asked: [{ person: 1, activities: [1] }] });
	const names = (filter: Parameters<typeof isInFilter>[1]) => rows.filter((row) => isInFilter(row, filter)).map((row) => row.person.name);
	const sorted = (sort: string) => sortRows(rows, sort, personValue).map((row) => row.person.name);

	it('each filter has who it says', () => {
		expect(names('todos')).toEqual(['Ana', 'Bia', 'Caio']);
		expect(names('livres')).toEqual(['Ana', 'Bia']);
		expect(names('sem_lugar')).toEqual(['Bia', 'Caio']);
		expect(names('fora')).toEqual(['Ana']);
		expect(names('incompletos')).toEqual(['Caio']);
	});
	it('every column sorts, and whoever has nothing in it is at the end both ways', () => {
		expect([sorted('name'), sorted('-name')]).toEqual([['Ana', 'Bia', 'Caio'], ['Caio', 'Bia', 'Ana']]);
		expect([sorted('role').at(-1), sorted('-role').at(-1)]).toEqual(['Bia', 'Bia']);
		expect([sorted('asked')[0], sorted('-asked')[0]]).toEqual(['Ana', 'Ana']);
		expect(sorted('-busy')[0]).toBe('Ana');
		expect([sorted(FRI), sorted(`-${FRI}`)]).toEqual([['Ana', 'Bia', 'Caio'], ['Bia', 'Ana', 'Caio']]); // Final, Livre, and nobody knows
	});
});

describe('"Dia"', () => {
	it('has a box for each activity, by area, and the default one last', () => {
		const lines = [
			line({ id: 1, kind: 'default', activities: [{ id: 1, name: 'Projeto' }], places: null }),
			line({ id: 2, activities: [{ id: 3, name: 'Final' }] }),
			line({ id: 3, activities: [{ id: 2, name: 'Suspensão' }] }),
			line({ id: 4, activities: [{ id: 2, name: 'Suspensão' }], from: '13:00' })
		];
		expect(sectionsOf(board({ lines }), FRI).map(({ name, lines: its }) => [name, its.length])).toEqual([['Suspensão', 2], ['Final', 1], ['Projeto', 1]]);
	});
	it('has no empty place left when somebody extra is there', () => {
		const lines = [line({ id: 1, places: 4, missing: 2, placed: on(1, 2) }), line({ id: 2, kind: 'extra', placed: on(3) })];
		const emptyWith = (extra: number) => [...sectionsOf(board({ lines, cells: [cell({ people: 2 + extra, asked: 4 })] }), FRI)[0].empty.values()];
		expect([emptyWith(0), emptyWith(1), emptyWith(3)]).toEqual([[2, 0], [1, 0], [0, 0]]);
	});
	it('putting somebody down places them, or moves them from where they are. On their own place, nothing happens', () => {
		const [project, final] = [line({ id: 1, missing: 1, placed: on(1) }), line({ id: 2, missing: 1, activities: [{ id: 3, name: 'Final' }] })];
		const now = board({ lines: [project, final] });
		expect(changeTo(now, 1, final)).toEqual({ kind: 'move', person: 1, line: 1, to: { kind: 'line', line: 2 } });
		expect(changeTo(now, 9, final)).toEqual({ kind: 'place', person: 9, to: { kind: 'line', line: 2 } });
		expect(changeTo(now, 1, project)).toBeNull();
	});
	it('a full place still takes somebody, on an extra place beside it', () => {
		const full = line({ id: 2, missing: 0, activities: [{ id: 3, name: 'Final' }] });
		expect(changeTo(board({ lines: [full] }), 1, full)).toMatchObject({ to: { kind: 'activity', activity: 3, day: FRI, hours: null } });
	});
});

describe('the card of a person', () => {
	const place = { day: FRI, from: '08:00', to: '18:00', activities: ['Projeto'], is_default: false };
	it('says what they do on each day, or that they are free, or cannot come', () => {
		expect(summaryDays({ days: [FRI, SAT], places: [place], free: [] })).toEqual([{ day: FRI, text: 'Projeto', hours: '08:00 às 18:00' }, { day: SAT, text: 'Não pode vir', hours: '' }]);
		expect(summaryDays({ days: [SAT], places: [], free: [{ day: SAT, periods: [] }] })[0].text).toBe('Livre');
	});
	it('of somebody nobody asked, does not say that they cannot', () => {
		expect(summaryDays({ days: [FRI], places: [], free: [] })[0].text).toBe('Não disse se pode');
		// HR included them for Friday. About Saturday nobody asked.
		expect(summaryDays({ days: [FRI, SAT], places: [place], free: [] }, true).map(({ text }) => text)).toEqual(['Projeto', 'Não disse se pode']);
	});
	it('of reports, which have no day, has only the places', () => {
		expect(summaryDays({ days: [], places: [{ ...place, day: null, from: null, to: null }], free: [] })).toEqual([{ day: null, text: 'Projeto', hours: '' }]);
	});
});
