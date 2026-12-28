/*
 * Tests for the official clock: serverTime.ts, clockKeeper.ts and texts.ts.
 *
 * How to read a test file, if you have never seen one: `describe` names the
 * thing being tested, each `it` states one behaviour in plain words, and
 * `expect(a).toBe(b)` fails the test if a is not exactly b. Run: npm test
 *
 * THE INVENTED WORLD
 *
 * Nothing here waits for real time. `World` is a made-up phone, a made-up
 * network and a made-up server. The test says "20 minutes pass" and they have
 * passed. Three clocks are in it:
 *
 *   the server's   the right one. What the page must show
 *   the phone's    may be hours wrong, and the page must not care
 *   the count      performance.now(): milliseconds since the page opened. Nobody
 *                  can set it, but on some phones it stops while they sleep
 */
import { describe, expect, it } from 'vitest';
import { ClockKeeper } from './clockKeeper';
import { marginText, shownAt, timeOfDay } from './texts';

const SECOND = 1000;
const MINUTE = 60 * SECOND;
const HOUR = 60 * MINUTE;
/** 10:00:00 in Brasília, on 31 March 2027. */
const TEN = Date.UTC(2027, 2, 31, 13, 0, 0);

class World {
	/** The real time, which is the server's. */
	server = TEN;
	count = 5000;
	/** How wrong the phone's own clock is. */
	phoneError = 0;
	/** 1.00005: the phone counts 50 parts in a million too fast. */
	speed = 1;
	/** Milliseconds the next questions take to arrive, and their answers to come back. The last one repeats. */
	trips: [there: number, back: number][] = [[20, 20]];
	hasSignal = true;
	isVisible = true;
	questions: number[] = [];
	keeper: ClockKeeper;

	constructor() {
		this.keeper = new ClockKeeper({
			monotonic: () => this.count,
			phoneClock: () => this.server + this.phoneError,
			ask: async () => {
				this.questions.push(this.server);
				if (!this.hasSignal) throw new Error('no signal');
				const [there, back] = this.trips.length > 1 ? this.trips.shift()! : this.trips[0];
				this.moveOn(there);
				const answer = this.server;
				this.moveOn(back);
				return answer;
			},
			random: () => 0.5
		});
	}
	private moveOn(ms: number) {
		this.server += ms;
		this.count += ms * this.speed;
	}
	/** Time passes with the page open: it looks at the clock again and again, as the real page does. */
	async pass(ms: number, everyMs = SECOND) {
		const end = this.server + ms;
		await this.look();
		while (this.server < end) {
			this.moveOn(Math.min(everyMs, end - this.server));
			await this.look();
		}
	}
	/** The phone sleeps: real time goes on and its count stops. */
	async sleep(ms: number) {
		this.server += ms;
		await this.look();
	}
	private async look() {
		this.keeper.tick(this.isVisible);
		// Lets the answers of the questions just asked arrive.
		await new Promise((done) => setImmediate(done));
	}
	get shown() {
		return shownAt(this.keeper, this.count);
	}
	/** Shown minus right, in milliseconds. */
	get mistake() {
		return this.keeper.time.at(this.count)! - this.server;
	}
	get margin() {
		return this.keeper.time.marginAt(this.count);
	}
}

async function openPage(change: Partial<World> = {}) {
	const world = Object.assign(new World(), change);
	await world.pass(SECOND);
	return world;
}

describe('the time shown', () => {
	it("is the server's, with a phone 3 hours wrong", async () => {
		const world = await openPage({ phoneError: -3 * HOUR });
		expect(world.shown.time).toBe('10:00:01');
		expect(world.shown.note).toBe('± 0,1 s');
	});

	it("is Brasília's, whatever the time zone of the phone", () => {
		// 01:30 in London is still 22:30 of the day before in Brasília. The text
		// is made without asking the phone for its zone, so there is nothing to set here.
		expect(timeOfDay(Date.UTC(2027, 3, 1, 1, 30, 0))).toBe('22:30:00');
		// In January Brasília had summer time until 2019. It has none now.
		expect(timeOfDay(Date.UTC(2027, 0, 15, 15, 0, 0))).toBe('12:00:00');
	});

	it('changes at the turn of the second, and passes midnight', async () => {
		expect(timeOfDay(TEN + 999)).toBe('10:00:00');
		expect(timeOfDay(TEN + 1000)).toBe('10:00:01');
		const world = await openPage({ server: TEN + 14 * HOUR - 3 * SECOND });
		expect(world.shown.time).toBe('23:59:58');
		await world.pass(3 * SECOND);
		expect(world.shown.time).toBe('00:00:01');
	});
});

describe('how sure it is', () => {
	it('uses the quickest of the answers', async () => {
		// One of the five takes 10 ms each way; the others crawl.
		const world = await openPage({ trips: [[900, 100], [300, 50], [10, 10], [800, 200], [50, 600]] });
		expect(Math.abs(world.mistake)).toBeLessThan(1);
		expect(world.margin).toBeLessThan(11);
	});

	it('is never more wrong than it says, on a slow network that is slower one way', async () => {
		// The worst case: the question takes 2 s and the answer comes at once.
		// The page cannot know which half was slow, but it can say how unsure it is.
		const world = await openPage({ trips: [[2000, 0]] });
		expect(Math.abs(world.mistake)).toBeCloseTo(1000, -1);
		expect(Math.abs(world.mistake)).toBeLessThanOrEqual(world.margin);
		expect(world.shown.note).toMatch(/^± 1,[01] s$/);
	});

	it('does not get worse from a slow answer that agrees with it', async () => {
		const world = await openPage();
		world.trips = [[700, 100]];
		await world.pass(31 * MINUTE);
		expect(world.questions.length).toBe(5 + 3);
		expect(Math.abs(world.mistake)).toBeLessThan(5);
		expect(world.margin).toBeLessThan(150);
	});

	it('counts the drift of a cheap quartz in the margin', async () => {
		// 50 parts in a million are 0.09 s in half an hour.
		const world = await openPage({ speed: 1.00005 });
		await world.pass(29 * MINUTE);
		expect(world.mistake).toBeGreaterThan(80);
		expect(world.mistake).toBeLessThanOrEqual(world.margin);
	});

	it('rounds the margin up, never down', () => {
		expect(marginText(20)).toBe('± 0,1 s');
		expect(marginText(101)).toBe('± 0,2 s');
		expect(marginText(1000)).toBe('± 1,0 s');
	});
});

describe('putting it right', () => {
	it('never shows a second twice, nor goes back, for a small mistake', async () => {
		// Set by a bad answer, the clock is 0.4 s ahead. The next round shows it.
		const world = await openPage({ trips: [[800, 0]] });
		expect(world.mistake).toBeCloseTo(400, -1);
		await world.pass(29 * MINUTE);
		world.trips = [[10, 10]];
		let before = world.keeper.time.at(world.count)!;
		for (let step = 0; step < 1000; step++) {
			await world.pass(100, 100);
			const now = world.keeper.time.at(world.count)!;
			expect(now).toBeGreaterThan(before);
			expect(Math.abs(world.mistake)).toBeLessThanOrEqual(world.margin + 1);
			before = now;
		}
		expect(Math.abs(world.mistake)).toBeLessThan(5);
	});

	it('is put right at once when it is far off', async () => {
		const world = await openPage();
		// Somebody sets the server's own clock 40 s ahead.
		world.server += 40 * SECOND;
		world.phoneError = -40 * SECOND;
		await world.pass(31 * MINUTE);
		expect(Math.abs(world.mistake)).toBeLessThan(5);
	});
});

describe('a phone that slept', () => {
	it('asks at once, and is right again', async () => {
		const world = await openPage();
		await world.sleep(20 * MINUTE);
		await world.pass(SECOND);
		expect(world.questions.length).toBe(5 + 3);
		expect(Math.abs(world.mistake)).toBeLessThan(5);
		expect(world.shown.isDoubtful).toBe(false);
	});

	it('without signal, does not say it is right', async () => {
		// Its count stopped for 20 minutes, so the time on the screen is 20
		// minutes late. It must not look like an official time.
		const world = await openPage();
		world.hasSignal = false;
		await world.sleep(20 * MINUTE);
		await world.pass(SECOND);
		expect(world.shown.isDoubtful).toBe(true);
		expect(world.shown.note).toBe('Horário não confirmado. Acertado pela última vez às 10:00.');
		world.hasSignal = true;
		await world.pass(MINUTE);
		expect(world.shown.isDoubtful).toBe(false);
		expect(Math.abs(world.mistake)).toBeLessThan(5);
	});

	it('does not trust an answer it slept through', async () => {
		const world = new World();
		const real = world.pass.bind(world);
		// The first answer arrives, and the phone slept 10 minutes while waiting for it.
		let slept = false;
		world.trips = [[10, 10]];
		const ask = world.keeper['around'].ask;
		world.keeper['around'].ask = async () => {
			const answer = await ask();
			if (!slept) world.server += 10 * MINUTE;
			slept = true;
			return answer;
		};
		await real(SECOND);
		expect(slept).toBe(true);
		await real(SECOND);
		expect(Math.abs(world.mistake)).toBeLessThan(5);
	});
});

describe('without signal', () => {
	it('goes on counting, and says when it was last set', async () => {
		const world = await openPage();
		world.hasSignal = false;
		await world.pass(35 * MINUTE);
		expect(world.shown.time).toBe('10:35:01');
		expect(world.shown.note).toBe('± 0,2 s. Sem sinal, acertado às 10:00.');
		expect(Math.abs(world.mistake)).toBeLessThan(5);
	});

	it('that was never set shows no time at all', async () => {
		const world = await openPage({ hasSignal: false });
		expect(world.shown).toEqual({ time: '--:--:--', note: 'Sem sinal. O relógio ainda não foi acertado.', isDoubtful: true });
	});

	it('tries again after 10 seconds, then less and less often', async () => {
		const world = await openPage({ hasSignal: false });
		await world.pass(HOUR);
		const waits = world.questions.slice(1).map((time, index) => (time - world.questions[index]) / SECOND);
		expect(waits[0]).toBeGreaterThanOrEqual(10);
		expect(waits[0]).toBeLessThanOrEqual(16);
		for (let i = 1; i < waits.length; i++) expect(waits[i]).toBeGreaterThanOrEqual(waits[i - 1] - 1);
		expect(waits.at(-1)).toBeGreaterThan(200);
		expect(Math.max(...waits)).toBeLessThanOrEqual(301);
	});

	it('does not make 300 phones ask in the same instant, not even after a long time', async () => {
		// Two phones that lost the signal together and drew different lots.
		const lastWait = async (random: number) => {
			const world = new World();
			world.keeper['around'].random = () => random;
			world.hasSignal = false;
			await world.pass(HOUR);
			return world.questions.at(-1)! - world.questions.at(-2)!;
		};
		expect(Math.abs((await lastWait(0.1)) - (await lastWait(0.9)))).toBeGreaterThan(30 * SECOND);
	});
});

describe('how often it asks', () => {
	it('at most 5 + 4 × 3 questions in 2 hours', async () => {
		const world = await openPage();
		expect(world.questions.length).toBe(5);
		await world.pass(2 * HOUR);
		expect(world.questions.length).toBeGreaterThanOrEqual(5 + 3 * 3);
		expect(world.questions.length).toBeLessThanOrEqual(5 + 4 * 3);
	});

	it('never while the page is not on the screen', async () => {
		const world = await openPage();
		world.isVisible = false;
		await world.pass(3 * HOUR, MINUTE);
		expect(world.questions.length).toBe(5);
		world.isVisible = true;
		await world.pass(SECOND);
		expect(world.questions.length).toBe(5 + 3);
	});

	it('not again for somebody who looked at another page for a moment', async () => {
		const world = await openPage();
		for (const [away, asks] of [[4 * MINUTE, 5], [6 * MINUTE, 5 + 3]]) {
			world.isVisible = false;
			await world.pass(away);
			world.isVisible = true;
			await world.pass(SECOND);
			expect(world.questions.length).toBe(asks);
		}
	});
});
