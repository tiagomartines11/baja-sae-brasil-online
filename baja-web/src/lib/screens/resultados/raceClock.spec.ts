/*
 * Tests for raceClock.ts.
 *
 * Times here are in milliseconds: 1000 is one second. `answerArrivedAtMs`
 * and `now` are readings of the visitor's own clock; only the difference
 * between them matters, so small made-up numbers are fine.
 */
import { describe, expect, it } from 'vitest';
import { currentRaceTimeMs } from './raceClock';

describe('currentRaceTimeMs', () => {
	it('keeps counting between answers while the race is running', () => {
		const reading = { state: 'running', elapsedMsAtAnswer: 600_000, answerArrivedAtMs: 50_000 };
		const threeSecondsLater = 53_000;
		expect(currentRaceTimeMs(reading, threeSecondsLater)).toBe(603_000);
	});

	it('stands still under a red flag', () => {
		const reading = { state: 'red_flag', elapsedMsAtAnswer: 600_000, answerArrivedAtMs: 50_000 };
		expect(currentRaceTimeMs(reading, 53_000)).toBe(600_000);
	});

	it('stands still once the race is finished', () => {
		const reading = { state: 'finished', elapsedMsAtAnswer: 14_400_000, answerArrivedAtMs: 50_000 };
		expect(currentRaceTimeMs(reading, 99_000)).toBe(14_400_000);
	});

	it('has no time to show before the start', () => {
		const reading = { state: 'waiting', elapsedMsAtAnswer: null, answerArrivedAtMs: 50_000 };
		expect(currentRaceTimeMs(reading, 53_000)).toBeNull();
	});

	it('never goes backwards if the visitor\'s clock is adjusted', () => {
		const reading = { state: 'running', elapsedMsAtAnswer: 600_000, answerArrivedAtMs: 50_000 };
		const clockWasSetBack = 40_000;
		expect(currentRaceTimeMs(reading, clockWasSetBack)).toBe(600_000);
	});
});
