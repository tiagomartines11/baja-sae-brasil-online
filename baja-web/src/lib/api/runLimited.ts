/**
 * Runs many asynchronous jobs, but only a few at the same time.
 *
 * The team page needs every results table of an event (about twenty). Asking
 * for all of them at once could look like an attack to the API's rate
 * limiter, so they are fetched a few at a time.
 *
 * @param jobs functions that each start one piece of work when called
 * @param atOnce how many may be running at the same moment
 * @returns the jobs' results, in the same order as `jobs`
 */
export async function runLimited<Result>(jobs: (() => Promise<Result>)[], atOnce: number): Promise<Result[]> {
	const results: Result[] = new Array(jobs.length);
	let nextJobIndex = 0;

	// A "worker" takes the next job that nobody has started, runs it, and
	// repeats until none are left. Starting `atOnce` workers gives the limit.
	async function worker() {
		while (nextJobIndex < jobs.length) {
			const myJobIndex = nextJobIndex;
			nextJobIndex += 1;
			results[myJobIndex] = await jobs[myJobIndex]();
		}
	}

	const workerCount = Math.min(atOnce, jobs.length);
	await Promise.all(Array.from({ length: workerCount }, worker));
	return results;
}
