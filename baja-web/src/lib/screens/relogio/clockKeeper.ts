/**
 * Decides WHEN the official clock asks the server for the time.
 *
 *   on opening                                    5 questions, one after the other
 *   every 30 minutes                              3
 *   back on the screen after more than 5 minutes  3
 *   the device slept                              3
 *   no answer                                     again after 10 s, then after
 *                                                 longer and longer, up to 5 min
 *
 * Nothing is asked while the page is not on the screen. In an event 300 phones
 * have this page open, so the waits have a random part: otherwise a server that
 * comes back would get all of them in the same instant, again and again.
 *
 * The page calls tick() a few times a second. Time comes from outside
 * (Surroundings), so the tests can make hours pass in no time.
 */
import { ServerTime, type Sample } from './serverTime.ts';

export interface Surroundings {
	/** performance.now(): only counts. In some devices it stops while they sleep. */
	monotonic(): number;
	/** Date.now(): may be wrong, but goes on during sleep. Never shown. */
	phoneClock(): number;
	/** Asks the server for its time. Throws without an answer. */
	ask(): Promise<number>;
	/** Math.random() */
	random(): number;
}

const MINUTE = 60_000;
const FIRST_QUESTIONS = 5;
const QUESTIONS = 3;
const EVERY = 30 * MINUTE;
const AWAY = 5 * MINUTE;
const FIRST_RETRY = 10_000;
const LONGEST_RETRY = 5 * MINUTE;
/** A wait after a failure grows by up to half of itself, at random. */
const RANDOM_PART = 0.5;
/** The two clocks of a device never differ by this much in a moment, unless it slept. */
const SLEPT = 2000;

export class ClockKeeper {
	readonly time = new ServerTime();
	/** By the server's clock, when it last answered. */
	lastAnswerAt: number | null = null;
	/** The last question got no answer. */
	hasNoSignal = false;

	private readonly around: Surroundings;
	private nextRound: number;
	private isAsking = false;
	private failures = 0;
	private leftAt: { monotonic: number; phoneClock: number } | null = null;
	private before: { monotonic: number; phoneClock: number };
	private sleeps = 0;

	constructor(around: Surroundings) {
		this.around = around;
		this.before = { monotonic: around.monotonic(), phoneClock: around.phoneClock() };
		this.nextRound = this.before.monotonic;
	}

	/** @param isVisible whether the page is on the screen */
	tick(isVisible: boolean): void {
		this.noticeSleep();
		const now = this.around.monotonic();
		if (!isVisible) {
			this.leftAt ??= { ...this.before };
			return;
		}
		if (this.leftAt !== null) {
			const away = Math.max(now - this.leftAt.monotonic, this.around.phoneClock() - this.leftAt.phoneClock);
			if (away > AWAY) this.nextRound = now;
			this.leftAt = null;
		}
		if (!this.isAsking && now >= this.nextRound) void this.round();
	}

	/** The count stops while some devices sleep; the phone's own clock does not. */
	private noticeSleep(): void {
		const now = { monotonic: this.around.monotonic(), phoneClock: this.around.phoneClock() };
		const missed = now.phoneClock - this.before.phoneClock - (now.monotonic - this.before.monotonic);
		this.before = now;
		if (missed < SLEPT) return;
		this.sleeps++;
		this.time.doubt();
		this.failures = 0;
		this.nextRound = now.monotonic;
	}

	private async round(): Promise<void> {
		this.isAsking = true;
		const sleeps = this.sleeps;
		const samples: Sample[] = [];
		const questions = this.time.isSet ? QUESTIONS : FIRST_QUESTIONS;
		try {
			for (let question = 0; question < questions; question++) {
				const askedAt = this.around.monotonic();
				const serverTime = await this.around.ask();
				this.noticeSleep();
				// It slept with a question on its way: how long it took is not known.
				if (this.sleeps !== sleeps) return;
				samples.push({ askedAt, arrivedAt: this.around.monotonic(), serverTime });
			}
		} catch {
			// Those that were answered are still good.
		} finally {
			this.isAsking = false;
			if (this.sleeps === sleeps) this.finish(samples);
		}
	}

	private finish(samples: Sample[]): void {
		const now = this.around.monotonic();
		this.hasNoSignal = samples.length === 0;
		if (this.hasNoSignal) {
			const wait = Math.min(LONGEST_RETRY / (1 + RANDOM_PART), FIRST_RETRY * 2 ** this.failures++);
			this.nextRound = now + wait * (1 + RANDOM_PART * this.around.random());
			return;
		}
		this.failures = 0;
		this.time.set(samples);
		this.lastAnswerAt = this.time.at(now);
		this.nextRound = now + EVERY + this.around.random() * MINUTE;
	}
}
