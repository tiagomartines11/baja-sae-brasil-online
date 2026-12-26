/*
 * Tests for heldOrder.ts: the rule "nothing changes place unless the visitor
 * asks".
 *
 * In these tests a row is named by its car number as text ("5", "12"...).
 */
import { describe, expect, it } from 'vitest';
import { isOrderOutOfDate, keepShownOrder } from './heldOrder';

describe('keepShownOrder (where rows are drawn after fresh data arrives)', () => {
	it('keeps every row where it was when one car overtakes another', () => {
		const onScreen = ['5', '12', '7'];
		const trueRankingNow = ['12', '5', '7']; // car 12 took the lead
		expect(keepShownOrder(onScreen, trueRankingNow)).toEqual(['5', '12', '7']);
	});

	it('adds a row that is new at the end, where it pushes nothing', () => {
		const onScreen = ['5', '12'];
		const trueRankingNow = ['33', '5', '12']; // car 33 appears, and is first
		expect(keepShownOrder(onScreen, trueRankingNow)).toEqual(['5', '12', '33']);
	});

	it('drops a row that the API no longer sends', () => {
		expect(keepShownOrder(['5', '12', '7'], ['5', '7'])).toEqual(['5', '7']);
	});

	it('uses the ranking as it comes when nothing was on screen yet', () => {
		expect(keepShownOrder([], ['12', '5'])).toEqual(['12', '5']);
	});
});

describe('isOrderOutOfDate (whether to offer the "Reordenar" button)', () => {
	it('is false while the screen matches the ranking', () => {
		expect(isOrderOutOfDate(['5', '12'], ['5', '12'])).toBe(false);
	});

	it('is true once two rows have swapped in the ranking', () => {
		expect(isOrderOutOfDate(['5', '12'], ['12', '5'])).toBe(true);
	});

	it('is true when the number of rows differs', () => {
		expect(isOrderOutOfDate(['5'], ['5', '12'])).toBe(true);
	});
});
