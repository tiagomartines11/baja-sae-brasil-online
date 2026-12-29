/** Sorting a list that is all in the browser: what each press on a header does to its order. */
import { describe, expect, it } from 'vitest';
import { KeptSorting, Sorting, sortRows } from './sorting.svelte.ts';

// In the usual order, which is no order that a computer would guess.
const rows = [{ name: 'Vegana', people: 3 }, { name: 'Água de coco', people: 12 }, { name: 'Lactose', people: 3 }, { name: 'banana', people: 1 }];
const sorted = (sort: string) => sortRows(rows, sort, (row, column) => (column === 'name' ? row.name : row.people)).map(({ name }) => name);

describe('sorting', () => {
	it('names as people order them: accents and capitals do not matter', () => {
		// Letter by letter, as a computer does, "Água" would come after "Vegana", and "banana" too.
		expect(sorted('name')).toEqual(['Água de coco', 'banana', 'Lactose', 'Vegana']);
		expect(sorted('-name')).toEqual(['Vegana', 'Lactose', 'banana', 'Água de coco']);
	});

	it('numbers by size, and not as words', () => {
		// As words, "12" comes before "3".
		expect(sorted('people')).toEqual(['banana', 'Vegana', 'Lactose', 'Água de coco']);
	});

	it('equal ones stay in the usual order, both ways', () => {
		// Vegana and Lactose have 3 each, and Vegana usually comes first.
		expect(sorted('-people')).toEqual(['Água de coco', 'Vegana', 'Lactose', 'banana']);
	});

	it('a row with nothing in that column is at the end, both ways', () => {
		const notes = [{ note: null }, { note: 'b' }, { note: 'a' }];
		const inOrder = (sort: string) => sortRows(notes, sort, ({ note }) => note).map(({ note }) => note);
		expect(inOrder('note')).toEqual(['a', 'b', null]);
		expect(inOrder('-note')).toEqual(['b', 'a', null]);
	});

	it('without a column it is the usual order, and the list it was given did not change', () => {
		expect(sorted('')).toEqual(['Vegana', 'Água de coco', 'Lactose', 'banana']);
	});
});

/*
 * A table where people write in the rows. Three lines, sorted by how many
 * people each asks for. Then somebody changes a number.
 */
describe('sorting rows that are changed right there', () => {
	interface Line {
		id: number;
		people: number;
	}
	function table(chosen = new Sorting()) {
		const page = { lines: [{ id: 1, people: 5 }, { id: 2, people: 9 }, { id: 3, people: 2 }] as Line[] };
		const sorting = new KeptSorting<Line>(chosen, () => page.lines, ({ id }) => id, ({ people }) => people);
		/** The lines on the screen, by their numbers. */
		const shown = () => sorting.arrange(page.lines).map(({ id }) => id);
		const write = (id: number, people: number) => (page.lines = page.lines.map((line) => (line.id === id ? { ...line, people } : line)));
		return { page, sorting, shown, write };
	}

	it('up, down, and back to the usual order', () => {
		const { sorting, shown } = table();
		expect(shown()).toEqual([1, 2, 3]);
		sorting.sortBy('people');
		expect(shown()).toEqual([3, 1, 2]);
		sorting.sortBy('-people');
		expect(shown()).toEqual([2, 1, 3]);
		sorting.sortBy('');
		expect(shown()).toEqual([1, 2, 3]);
	});

	it('a changed row stays under the finger, until they sort again', () => {
		const { sorting, shown, write } = table();
		sorting.sortBy('people');
		// Line 3 was the smallest, and is the largest now.
		write(3, 50);
		expect(shown()).toEqual([3, 1, 2]);
		sorting.sortBy('people');
		expect(shown()).toEqual([1, 2, 3]);
	});

	it('a new row is at the end, whatever it says', () => {
		const { page, sorting, shown } = table();
		sorting.sortBy('people');
		page.lines = [{ id: 4, people: 1 }, ...page.lines];
		expect(shown()).toEqual([3, 1, 2, 4]);
	});

	it('a row that a filter hid comes back to its place', () => {
		const { page, sorting } = table();
		sorting.sortBy('people');
		const without3 = page.lines.filter(({ id }) => id !== 3);
		expect(sorting.arrange(without3).map(({ id }) => id)).toEqual([1, 2]);
		expect(sorting.arrange(page.lines).map(({ id }) => id)).toEqual([3, 1, 2]);
	});

	it('the table drawn again is in the order that was chosen', () => {
		// "Atualizar" draws the table anew. The page has the choice, so it is not lost.
		const chosen = new Sorting();
		table(chosen).sorting.sortBy('-people');
		expect(table(chosen).shown()).toEqual([2, 1, 3]);
	});
});
