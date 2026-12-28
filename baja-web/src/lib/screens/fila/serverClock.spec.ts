/*
 * Tests for serverClock.ts: the time left at the door, the same on every screen.
 *
 * The page never asks "what time is it on the server?". Every answer about the
 * queue says when it was made. These tests hand such answers to the clock and
 * ask it for the time afterwards. The first number of each `note` is the
 * server's clock, the second how long Cloudflare kept the answer, the third
 * this browser's own stopwatch. All are in milliseconds.
 */
import { describe, expect, it } from 'vitest';
import { ServerClock } from './serverClock.ts';

describe('ServerClock', () => {
	it('does not know the time before the first answer', () => {
		expect(new ServerClock().at(500)).toBeNull();
	});

	it('goes on by itself after an answer', () => {
		const clock = new ServerClock();
		clock.note(100_000, 0, 500);
		expect(clock.at(500)).toBe(100_000);
		expect(clock.at(3500)).toBe(103_000);
	});

	it('adds the time the answer was kept by Cloudflare', () => {
		// Without it, a team would see 2 more seconds than it has.
		const clock = new ServerClock();
		clock.note(100_000, 2000, 500);
		expect(clock.at(500)).toBe(102_000);
	});

	it('is not set back by an answer that took long to arrive', () => {
		// Both answers are right about when they were made, but the second one
		// spent 3 seconds on the way. The time left must not jump up and down.
		const clock = new ServerClock();
		clock.note(100_000, 0, 0);
		clock.note(105_000, 0, 8000);
		expect(clock.at(8000)).toBe(108_000);
	});

	it('gets better with an answer that arrived faster', () => {
		const clock = new ServerClock();
		clock.note(100_000, 0, 3000);
		clock.note(105_000, 0, 5000);
		expect(clock.at(5000)).toBe(105_000);
	});

	it('believes the next answer after the phone slept', () => {
		// The stopwatch stood still for a minute of sleep: the server's clock
		// went on by 62 s and ours by 2 s.
		const clock = new ServerClock();
		clock.note(100_000, 0, 0);
		clock.startAgain();
		clock.note(162_000, 0, 2000);
		expect(clock.at(2000)).toBe(162_000);
		// The other way round: the old guess was ahead of the real time.
		clock.startAgain();
		clock.note(150_000, 0, 3000);
		expect(clock.at(3000)).toBe(150_000);
	});
});
