import { expect, it } from 'vitest';
import { CarList } from './carList.svelte.ts';

it('keeps the order of the last press: new cars go to the end, and one that left goes away', () => {
	const list = new CarList();
	expect(list.arrange([1, 2, 3])).toEqual([1, 2, 3]);
	list.choose({ column: 'team', direction: 'ascending' }, [3, 1, 2]);
	expect(list.arrange([1, 2, 3])).toEqual([3, 1, 2]);
	expect(list.arrange([0, 2, 3, 5])).toEqual([3, 2, 0, 5]);
	list.choose(null, []);
	expect(list.arrange([0, 2, 3, 5])).toEqual([0, 2, 3, 5]);
});
