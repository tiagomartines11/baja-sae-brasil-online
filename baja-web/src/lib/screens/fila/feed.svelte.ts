/**
 * Keeps a screen up to date with a queue, by asking again every few seconds.
 *
 *   feed.answer      the newest answer
 *   feed.isCurrent   false when that answer is too old to be shown as "now"
 *   feed.refusal     the server says there is nothing to show (no such queue, no access)
 *   feed.serverNow   the server's clock, for the time left at the door
 *
 * TWO RULES:
 *
 *  1. AN OLD NUMBER IS NEVER SHOWN AS THE CURRENT ONE. Without signal, or
 *     when the phone comes out of a pocket, the last answer may be minutes
 *     old. After STALE_AFTER_MS without news, `isCurrent` is false and the
 *     screen shows no numbers.
 *  2. AN OLDER ANSWER NEVER REPLACES A NEWER ONE. Answers may arrive in
 *     another order, and Cloudflare may still hand out the queue as it was
 *     before somebody's press. The version, which goes up with every change,
 *     tells them apart.
 */
import { ApiError } from '#lib/api/client.ts';
import { ServerClock } from './serverClock.ts';

/** Three questions in a row without an answer. */
export const STALE_AFTER_MS = 15_000;
/** One question may take this long. */
const PATIENCE_MS = 8000;
/** These answers will be the same next time. */
const FINAL = [400, 403, 404];

export interface Moment {
	version: number;
	server_time_ms: number;
}

/** Rule 2. */
export function isOlder(answer: Moment, shown: Moment | null): boolean {
	if (shown === null || answer.version > shown.version) return false;
	// The same version may still have news: the queue opened by itself, say.
	return answer.version < shown.version || answer.server_time_ms < shown.server_time_ms;
}

/** Rule 1. By the phone's own clock, which goes on while it sleeps. */
export function isStillCurrent(confirmedAt: number | null, now: number): boolean {
	return confirmedAt !== null && Math.abs(now - confirmedAt) <= STALE_AFTER_MS;
}

export interface FeedOptions<Answer extends Moment> {
	/** Makes one question. `shown` is the answer on the screen. */
	ask: (signal: AbortSignal, shown: Answer | null) => Promise<{ answer: Answer; ageMs: number }>;
	everyMs: number;
	/** Whether there is a reason to ask now. Always, when left out. */
	mayAsk?: () => boolean;
}

export class Feed<Answer extends Moment> {
	answer = $state.raw<Answer | null>(null);
	refusal = $state.raw<ApiError | null>(null);
	/** Why the last question failed. Null when it did not. */
	problem = $state.raw<ApiError | null>(null);
	/** The server's clock when `answer` was last known to be right. */
	confirmedAtServer = $state<number | null>(null);
	/** Set every second, so that what depends on the time is worked out again. */
	#nowMs = $state(0);
	#nowOnPhone = $state(0);
	#confirmedAt = $state<number | null>(null);

	#clock = new ServerClock();
	#options: FeedOptions<Answer>;
	#timer: ReturnType<typeof setTimeout> | undefined;
	#stop = new AbortController();
	#isAsking = false;
	#asksAgain = false;

	constructor(options: FeedOptions<Answer>) {
		this.#options = options;
	}

	get isCurrent(): boolean {
		return this.refusal === null && this.answer !== null && isStillCurrent(this.#confirmedAt, this.#nowOnPhone);
	}

	get serverNow(): number | null {
		return this.#clock.at(this.#nowMs);
	}

	/** Starts asking. Returns how to stop. */
	start(): () => void {
		this.#stop = new AbortController();
		this.#tick();
		const ticking = setInterval(() => this.#tick(), 1000);
		const onReturn = () => {
			if (document.hidden) return;
			this.#clock.startAgain();
			this.#tick();
			this.askNow();
		};
		const signal = this.#stop.signal;
		document.addEventListener('visibilitychange', onReturn, { signal });
		window.addEventListener('pageshow', onReturn, { signal });
		window.addEventListener('online', onReturn, { signal });
		this.askNow();
		return () => {
			this.#stop.abort();
			clearInterval(ticking);
			clearTimeout(this.#timer);
		};
	}

	/** Asks without waiting for the next turn. */
	askNow(): void {
		if (this.#isAsking) {
			// The answer on its way may be from before whatever happened now.
			this.#asksAgain = true;
			return;
		}
		clearTimeout(this.#timer);
		void this.#ask();
	}

	/** Takes an answer, from a question here or together with the result of an action. */
	accept(answer: Answer, ageMs = 0): void {
		if (isOlder(answer, this.answer)) return;
		this.#clock.note(answer.server_time_ms, ageMs, performance.now());
		this.answer = answer;
		this.refusal = null;
		this.confirm(Date.now() - ageMs);
	}

	/** What is shown was right at this moment of the phone's clock. */
	confirm(at: number): void {
		this.#tick();
		this.#confirmedAt = Math.max(this.#confirmedAt ?? 0, at);
		this.confirmedAtServer = this.#clock.at(performance.now() - (Date.now() - at));
	}

	#tick(): void {
		this.#nowMs = performance.now();
		this.#nowOnPhone = Date.now();
	}

	async #ask(): Promise<void> {
		const { ask, everyMs, mayAsk } = this.#options;
		const stop = this.#stop.signal;
		// A page nobody sees does not ask; coming back to it does (onReturn).
		if (!document.hidden && (mayAsk?.() ?? true)) {
			this.#isAsking = true;
			try {
				const { answer, ageMs } = await ask(AbortSignal.any([stop, AbortSignal.timeout(PATIENCE_MS)]), this.answer);
				if (stop.aborted) return;
				this.problem = null;
				this.accept(answer, ageMs);
			} catch (cause) {
				if (stop.aborted) return;
				this.problem = cause instanceof ApiError ? cause : new ApiError('Sem conexão com o servidor.', 0, null);
				if (FINAL.includes(this.problem.httpStatus)) this.refusal = this.problem;
			} finally {
				this.#isAsking = false;
			}
		}
		const again = this.#asksAgain;
		this.#asksAgain = false;
		// Not everybody at the same instant: up to a tenth earlier or later.
		this.#timer = setTimeout(() => void this.#ask(), again ? 0 : everyMs * (0.9 + Math.random() / 5));
	}
}
