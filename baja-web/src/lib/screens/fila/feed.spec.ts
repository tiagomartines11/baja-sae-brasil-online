/*
 * Tests for feed.svelte.ts: which answers a queue's screen believes.
 *
 * The queue is asked again every few seconds. Answers can come late, in
 * another order, or not at all. A car in front of the wrong door, or a team
 * that thinks it still has time, is what a mistake here looks like.
 */
import { describe, expect, it } from 'vitest';
import { isOlder, isStillCurrent, STALE_AFTER_MS } from './feed.svelte.ts';

const answer = (version: number, server_time_ms: number) => ({ version, server_time_ms });

describe('isOlder (whether an answer is thrown away)', () => {
	it('takes the first answer', () => {
		expect(isOlder(answer(1, 1000), null)).toBe(false);
	});

	it('takes an answer from after a change', () => {
		expect(isOlder(answer(8, 2000), answer(7, 1000))).toBe(false);
	});

	it('throws away the queue as it was before a change', () => {
		// A team takes number 46 and sees it at once. Two seconds later
		// Cloudflare still hands out the queue without the 46. The team must
		// not see its number vanish.
		expect(isOlder(answer(7, 1000), answer(8, 2000))).toBe(true);
	});

	it('goes by the version, even if the clocks say otherwise', () => {
		// Two servers' clocks may differ a little; the version does not lie.
		expect(isOlder(answer(8, 900), answer(7, 1000))).toBe(false);
		expect(isOlder(answer(7, 1100), answer(8, 1000))).toBe(true);
	});

	it('of the same version, takes the later one', () => {
		// A queue opens at 8:00 by itself: nothing in it changed, so the
		// version is the same, but the newer answer says "open".
		expect(isOlder(answer(7, 2000), answer(7, 1000))).toBe(false);
		expect(isOlder(answer(7, 1000), answer(7, 2000))).toBe(true);
	});
});

describe('isStillCurrent (whether the numbers may be shown)', () => {
	it('is false before any answer', () => {
		expect(isStillCurrent(null, 1000)).toBe(false);
	});

	it('is true for a moment without news, and then false', () => {
		expect(isStillCurrent(1000, 1000 + STALE_AFTER_MS)).toBe(true);
		expect(isStillCurrent(1000, 1001 + STALE_AFTER_MS)).toBe(false);
	});

	it('is false when the clock of the phone was set back', () => {
		// Then nobody knows how old the answer is.
		expect(isStillCurrent(1_000_000, 1000)).toBe(false);
	});
});
