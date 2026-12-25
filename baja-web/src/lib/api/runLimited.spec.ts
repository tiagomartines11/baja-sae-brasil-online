/*
 * Tests for runLimited.ts: running many jobs, a few at a time.
 *
 * A "job" here is a function that, when called, starts some work and gives
 * back a promise (a value that arrives later). The tests use fake jobs that
 * only wait a moment, and count how many are running at once.
 */
import { describe, expect, it } from 'vitest';
import { runLimited } from './runLimited';

/** Waits a few thousandths of a second. */
function shortPause() {
	return new Promise((resolve) => setTimeout(resolve, 5));
}

describe('runLimited', () => {
	it('gives back every result, in the order the jobs were given', async () => {
		const jobs = [10, 20, 30].map((value) => async () => {
			await shortPause();
			return value * 2;
		});
		expect(await runLimited(jobs, 2)).toEqual([20, 40, 60]);
	});

	it('never runs more jobs at the same time than allowed', async () => {
		let runningNow = 0;
		let mostRunningAtOnce = 0;
		const jobs = Array.from({ length: 10 }, () => async () => {
			runningNow += 1;
			mostRunningAtOnce = Math.max(mostRunningAtOnce, runningNow);
			await shortPause();
			runningNow -= 1;
		});

		await runLimited(jobs, 3);

		expect(mostRunningAtOnce).toBe(3);
	});

	it('runs every job exactly once', async () => {
		let timesRun = 0;
		const jobs = Array.from({ length: 7 }, () => async () => {
			timesRun += 1;
		});
		await runLimited(jobs, 4);
		expect(timesRun).toBe(7);
	});

	it('copes with no jobs at all', async () => {
		expect(await runLimited([], 4)).toEqual([]);
	});
});
