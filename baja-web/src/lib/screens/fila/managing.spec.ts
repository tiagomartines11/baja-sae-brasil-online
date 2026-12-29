/*
 * Tests for managing.ts: what is on the manager's screen while the queue
 * changes under it.
 *
 * Two managers stand at the door of a test, each with a phone. Between
 * looking at a button and pressing it, half a second passes, and in it the
 * other manager may have called that car. If the screen simply followed the
 * queue, the press would land on another car. These tests change the queue
 * and look at what stays where it was.
 */
import { describe, expect, it } from 'vitest';
import type { QueueChange, QueueStatus } from '#lib/api/appClient.ts';
import { corrections, find, keepPlaces, keepRows, lastDeed, nextPanel, outdatedRows, whyNotNext, type ManagedNumber } from './managing.ts';

/** A number of the queue. Its car is 100 + the number, so the two are not confused. */
const number = (value: number, status: QueueStatus = 'waiting', team = `Equipe ${value}`): ManagedNumber => ({
	number: value, car: 100 + value, team, status, seen: 1, taken_at_ms: 0, called_at_ms: null, until_ms: null
});
let lastId = 0;
const change = (who: string, value: number, to: QueueStatus, action: QueueChange['action'] = 'status'): QueueChange => ({
	id: ++lastId, at_ms: 0, who, action, number: value, car: 100 + value, from: 'waiting', to, new_number: null
});

describe('nextPanel (the car that "Atender" will call)', () => {
	it('starts with the first in line', () => {
		expect(nextPanel(null, [number(1, 'attended'), number(2), number(3)])).toMatchObject({ shown: { number: 2 }, isNext: true });
	});

	it('is empty when nobody waits', () => {
		expect(nextPanel(null, [number(1, 'attended')])).toEqual({ shown: null, isNext: false });
	});

	it('does not jump to another car when the other manager calls this one', () => {
		// The finger was going to call 2. If the panel showed 3 now, the press
		// would call 3, whose team is not at the door.
		expect(nextPanel(2, [number(2, 'attended'), number(3)])).toMatchObject({ shown: { number: 2 }, isNext: false });
	});

	it('notices when a number before it came back to the line', () => {
		expect(nextPanel(3, [number(2), number(3)])).toMatchObject({ shown: { number: 3 }, isNext: false });
	});

	it('stays on when others join the end of the line', () => {
		expect(nextPanel(2, [number(2), number(3), number(4)])).toMatchObject({ shown: { number: 2 }, isNext: true });
	});
});

describe('whyNotNext (what the panel says when its buttons turned off)', () => {
	const rest = { notices: [], teams: [] };

	it('is what happened to the number on the panel', () => {
		const called = change('ana', 2, 'attended');
		const content = { ...rest, numbers: [number(2, 'attended'), number(3)], history: [called, change('bia', 2, 'waiting', 'taken')] };
		expect(whyNotNext(content.numbers[0], content)).toBe(called);
	});

	it('is what brought another number before it', () => {
		const back = change('ana', 1, 'waiting', 'undone');
		const content = { ...rest, numbers: [number(1), number(2)], history: [change('bia', 9, 'attended'), back] };
		expect(whyNotNext(content.numbers[1], content)).toBe(back);
	});
});

describe('keepPlaces (the cards of the cars at the door)', () => {
	it('gives the first cars the first places', () => {
		expect(keepPlaces([], [5])).toEqual([5, null]);
		expect(keepPlaces([5, null], [5, 6])).toEqual([5, 6]);
	});

	it('leaves the second card where it is when the first car goes in', () => {
		// Otherwise "Chegou" of car 6 would move up, under a finger that
		// wanted the button of car 5.
		expect(keepPlaces([5, 6], [6])).toEqual([5, 6]);
	});

	it('gives the free place to the next car called', () => {
		expect(keepPlaces([5, 6], [6, 7])).toEqual([7, 6]);
	});

	it('makes room when all places are taken', () => {
		expect(keepPlaces([5, 6], [5, 6, 7])).toEqual([5, 6, 7]);
	});

	it('gives a car that comes back its own place, if it is still free', () => {
		expect(keepPlaces([5, 6], [5, 6])).toEqual([5, 6]);
	});
});

describe('the list of numbers', () => {
	const numbers = [number(1, 'attended', 'São João'), number(2, 'at_door', 'Minas'), number(3, 'waiting', 'São Carlos')];
	const found = (search: string, onlyOpen: boolean) => find(numbers, search, onlyOpen).map((row) => row.number);

	it('shows those still in the queue, or all', () => {
		expect(found('', true)).toEqual([2, 3]);
		expect(found('', false)).toEqual([1, 2, 3]);
	});

	it('is searched by team, car or number', () => {
		expect(found('sao', false)).toEqual([1, 3]);
		expect(found(' SÃO c', false)).toEqual([3]);
		expect(found('102', false)).toEqual([2]);
		expect(found('2', false)).toEqual([2]);
	});

	it('keeps the rows in place when one leaves the queue', () => {
		expect(keepRows([2, 3], [3, 4])).toEqual([2, 3, 4]);
	});

	it('says how many rows are out of date', () => {
		expect(outdatedRows([2, 3, 4], [3, 4])).toBe(1);
		expect(outdatedRows([3, 4], [3, 4])).toBe(0);
		// 2 came back and was put at the end: all three belong elsewhere.
		expect(outdatedRows([3, 4, 2], [2, 3, 4])).toBe(3);
	});
});

describe('lastDeed (the button "Desfazer")', () => {
	it('offers the last thing this person did', () => {
		const mine = change('ana', 2, 'attended');
		expect(lastDeed([change('bia', 3, 'attended'), mine], 'ana')).toEqual({ change: mine, canUndo: true });
	});

	it('is off once somebody else changed the same number', () => {
		// Undoing now would undo what the other person did.
		const mine = change('ana', 2, 'attended');
		expect(lastDeed([change('bia', 2, 'absent'), mine], 'ana')).toEqual({ change: mine, canUndo: false });
	});

	it('does not go further back with a second press', () => {
		const undone = change('ana', 2, 'waiting', 'undone');
		expect(lastDeed([undone, change('ana', 2, 'attended'), change('ana', 1, 'attended')], 'ana')).toEqual({ change: undone, canUndo: false });
	});

	it('has nothing to offer to somebody who did nothing yet', () => {
		expect(lastDeed([change('bia', 2, 'attended')], 'ana')).toBeNull();
		expect(lastDeed([change('bia', 2, 'attended')], null)).toBeNull();
	});
});

describe('corrections', () => {
	const possible = (from: QueueStatus) => corrections(from).map(({ to }) => to);

	it('lets a number in the queue become anything else', () => {
		expect(possible('waiting')).toEqual(['at_door', 'attended', 'absent', 'gave_up', 'cancelled']);
	});

	it('sends one that ended back to the line before it is called again', () => {
		// Its team thinks it is out. In the line, everybody sees it again.
		expect(possible('absent')).toEqual(['waiting', 'attended', 'gave_up', 'cancelled']);
	});
});
