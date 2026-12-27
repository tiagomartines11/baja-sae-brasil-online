/**
 * The table of a whole event. The made-up event has two days, Friday and
 * Saturday, and three lines:
 *
 *   Friday    Projeto and then Final   4 people, only Juiz        3 already there
 *   Friday    Projeto                  2 people, Comitê           2 already there
 *   Saturday  Final                    5 people, Juiz or above    nobody yet
 */
import { describe, expect, it } from 'vitest';
import { eventTable, missingLine, sumOf, type EventDemand } from './eventDemand.ts';

const [FRI, SAT] = ['2099-03-20', '2099-03-21'];
const [four, two, five] = [{ needed: 4, filled: 3, or_above: 0 }, { needed: 2, filled: 2, or_above: 0 }, { needed: 5, filled: 0, or_above: 5 }];
const event: EventDemand = {
	name: 'Nacional', sees_all: true, rounds: [],
	roles: [{ key: 'comite', name: 'Comitê' }, { key: 'juiz', name: 'Juiz' }, { key: 'assessor', name: 'Assessor' }, { key: 'nada', name: null }],
	activities: [
		{ id: 1, name: 'Projeto', by_day: { [FRI]: { comite: two, juiz: four } }, total: { comite: two, juiz: four } },
		{ id: 2, name: 'Final', by_day: { [FRI]: { juiz: four }, [SAT]: { juiz: five } }, total: { juiz: { needed: 9, filled: 3, or_above: 5 } } }
	],
	by_day: { [FRI]: { comite: two, juiz: four }, [SAT]: { juiz: five } },
	total: { comite: two, juiz: { needed: 9, filled: 3, or_above: 5 } }
};
const needed = (cells: { needed: number }[]) => cells.map((cell) => cell.needed);

describe('the table of an event', () => {
	// Nobody asked for an Assessor, and the column says so. No line is for "anybody", which gets no column.
	it('has a column for the committee and each rank, and their sum at the end', () => {
		const { columns, rows, total } = eventTable(event, null);
		expect(columns.map(({ name }) => name)).toEqual(['Comitê', 'Juiz', 'Assessor']);
		expect(rows.map(({ name, cells }) => [name, ...needed(cells)])).toEqual([['Projeto', 2, 4, 0, 6], ['Final', 0, 9, 0, 9]]);
		// Not 6 + 9 = 15: the four who do Projeto and then Final are the same people.
		expect(needed(total)).toEqual([2, 9, 0, 11]);
	});

	// Otherwise the table would jump when going from one day to the other.
	it('keeps its rows and columns on a day with less', () => {
		const { columns, rows, total } = eventTable(event, SAT);
		expect(columns).toHaveLength(3);
		expect(rows.map(({ name, cells }) => [name, ...needed(cells)])).toEqual([['Projeto', 0, 0, 0, 0], ['Final', 0, 5, 0, 5]]);
		expect(needed(total)).toEqual([0, 5, 0, 5]);
	});

	it('gives lines that ask for nothing a name', () => {
		const anybody = { ...event, total: { nada: two } };
		expect(eventTable(anybody, null).columns.at(-1)).toEqual({ key: 'nada', name: 'Qualquer pessoa' });
	});
});

it('says how many are missing, and nothing to who may not know yet', () => {
	expect(missingLine(four)).toBe('falta 1');
	expect(missingLine(five)).toBe('faltam 5');
	expect(missingLine(two)).toBe('completo');
	expect(missingLine({ needed: 0, filled: 0, or_above: 0 })).toBe('');
	// Who leads an activity, before every result of the event is out.
	const hidden = { ...four, filled: null };
	expect(missingLine(hidden)).toBe('');
	expect(sumOf([two, hidden]).filled).toBeNull();
});
