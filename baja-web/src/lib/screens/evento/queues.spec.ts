/*
 * Which queues the page of an event shows.
 *
 * At an event, cars wait for an inspection in a queue: a team takes a number
 * on the phone and is called later. An event has several queues, open at
 * different times, and the page shows only those that matter now.
 *
 * Each "it" below makes up a queue, asks the function under test, and compares
 * the answer with the one it should give. Run them with: npm test
 */
import { describe, expect, it } from 'vitest';
import type { ListedQueue } from '#lib/api/types.ts';
import { lineText, queuesToShow } from './queues.ts';

/** A closed queue that nobody is in. Each test changes what it is about. */
function queue(changes: Partial<ListedQueue> = {}): ListedQueue {
	return {
		event: { id: '98FL', title: 'Evento das filas', finished: false, test: false },
		id: 1,
		name: 'Inspeção',
		open: false,
		opens_at_ms: null,
		closes_at_ms: null,
		allows_swap: true,
		allows_multiple: false,
		calls_while_waiting: true,
		wait_seconds: 120,
		waiting_count: 0,
		at_door_count: 0,
		...changes
	};
}

describe('queuesToShow', () => {
	it('shows a queue that is open, will open, or still has cars', () => {
		const queues = [
			queue({ id: 1, open: true }),
			queue({ id: 2, opens_at_ms: 1_806_498_600_000 }),
			queue({ id: 3, waiting_count: 2 }),
			queue({ id: 4, at_door_count: 1 })
		];
		expect(queuesToShow(queues)).toEqual(queues);
	});

	it('leaves out a closed one that nobody is in', () => {
		expect(queuesToShow([queue()])).toEqual([]);
	});

	it('keeps one that was on the screen and has just closed', () => {
		expect(queuesToShow([queue({ id: 1 }), queue({ id: 2 })], [2]).map(({ id }) => id)).toEqual([2]);
	});

	it('shows none of an event that is over, not even with cars left in it', () => {
		const finished = { id: '98FL', title: 'Evento das filas', finished: true, test: false };
		expect(queuesToShow([queue({ event: finished, waiting_count: 3 })], [1])).toEqual([]);
	});
});

describe('lineText', () => {
	it.each([
		[0, 0, null],
		[1, 0, '1 carro na fila'],
		[3, 1, '3 carros na fila, 1 na porta'],
		[0, 2, '2 carros na porta']
	])('%i in line and %i at the door: %s', (waiting_count, at_door_count, text) => {
		expect(lineText(queue({ waiting_count, at_door_count }))).toBe(text);
	});
});
