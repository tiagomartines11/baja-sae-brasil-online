/*
 * Tests for the turns of a browser without navigator.locks: a note in
 * localStorage says which tab has the turn (oneTabAtATime.ts).
 *
 * With navigator.locks there is nothing of ours to test; bringBack.spec.ts
 * uses both with two tabs.
 */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { LONGEST_TURN_MS, oneTabAtATime } from './oneTabAtATime';

const stored = new Map<string, string>();

beforeEach(() => {
	stored.clear();
	vi.stubGlobal('navigator', {});
	vi.stubGlobal('localStorage', {
		getItem: (key: string) => stored.get(key) ?? null,
		setItem: (key: string, value: string) => stored.set(key, value),
		removeItem: (key: string) => stored.delete(key)
	});
	vi.useFakeTimers();
});
afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
});

it('the second starts when the first has finished', async () => {
	const log: string[] = [];
	const work = (tab: string) => async () => {
		log.push(`${tab} starts`);
		await new Promise((done) => setTimeout(done, 1000));
		log.push(`${tab} ends`);
		return tab;
	};
	const both = Promise.all([oneTabAtATime('turn', work('A')), oneTabAtATime('turn', work('B'))]);
	await vi.advanceTimersByTimeAsync(5000);
	expect(await both).toEqual(['A', 'B']);
	// Which goes first does not matter. That they never mix does.
	expect(log.map((line) => line.split(' ')[1])).toEqual(['starts', 'ends', 'starts', 'ends']);
	expect(stored.size, 'no note is left behind').toBe(0);
});

it('work that fails gives the turn back', async () => {
	const failing = oneTabAtATime('turn', () => Promise.reject(new Error('no connection')));
	const expected = expect(failing).rejects.toThrow('no connection');
	await vi.advanceTimersByTimeAsync(1000);
	await expected;
	expect(stored.size).toBe(0);
});

it('a tab closed in the middle does not stop the others for ever', async () => {
	stored.set('turn', JSON.stringify({ tab: 'closed', until: Date.now() + LONGEST_TURN_MS }));
	const work = vi.fn(async () => {});
	void oneTabAtATime('turn', work);
	await vi.advanceTimersByTimeAsync(LONGEST_TURN_MS - 1000);
	expect(work).not.toHaveBeenCalled();
	await vi.advanceTimersByTimeAsync(2000);
	expect(work).toHaveBeenCalledOnce();
});

it('without localStorage either, it is done all the same', async () => {
	vi.stubGlobal('localStorage', {
		getItem: () => {
			throw new Error('blocked');
		}
	});
	await expect(oneTabAtATime('turn', async () => 'done')).resolves.toBe('done');
});
