/**
 * What time it is, by the server's clock (docs/relogio.md).
 *
 * The phone's own clock may be minutes wrong, so it is never used for that.
 * The page asks the server for the time and from then on counts by itself,
 * with a clock that only measures how much time has passed: performance.now(),
 * the "monotonic" clock, which nobody can set.
 *
 * How sure it is: the server read its clock at some moment between the
 * question leaving and the answer arriving. Taking the middle, the error is at
 * most half of that. A cheap quartz then drifts by some 50 parts in a million.
 */

/** One question and its answer, in milliseconds. */
export interface Sample {
	askedAt: number;
	/** When the answer arrived, on the same monotonic clock. */
	arrivedAt: number;
	/** What the server's clock said, since 1970. */
	serverTime: number;
}

const DRIFT = 50 / 1_000_000;
/** A larger mistake than this is put right at once. */
const JUMP_FROM_MS = 1000;
/** A smaller one by running this much faster or slower, so that no second is shown twice. */
const CATCHING_UP = 0.05;

export class ServerTime {
	/** What to add to the monotonic clock to have the server's; null before the first answer. */
	private offset: number | null = null;
	private halfTrip = 0;
	/** When the offset in use was measured. */
	private measuredAt = 0;
	/** What the clock still has to catch up, and since when. */
	private behind = 0;
	private behindSince = 0;
	/** The device slept: the count may have stopped meanwhile. */
	private isDoubtful = false;

	get isSet(): boolean {
		return this.offset !== null;
	}
	get isSure(): boolean {
		return this.offset !== null && !this.isDoubtful;
	}

	doubt(): void {
		this.isDoubtful = true;
	}

	/** Sets the clock by the quickest of these answers, which is the surest one. */
	set(samples: Sample[]): void {
		const best = samples.toSorted((a, b) => a.arrivedAt - a.askedAt - (b.arrivedAt - b.askedAt))[0];
		if (best === undefined) return;
		const offset = best.serverTime - (best.askedAt + best.arrivedAt) / 2;
		const halfTrip = (best.arrivedAt - best.askedAt) / 2;
		const now = best.arrivedAt;

		if (this.offset === null || this.isDoubtful) {
			this.behind = 0;
		} else {
			// A slow answer that agrees with the clock teaches it nothing.
			const uncertainty = this.uncertaintyAt(now);
			if (halfTrip > uncertainty && Math.abs(offset - this.offset) <= halfTrip + uncertainty) return;
			const mistake = offset - (this.offset - this.behindAt(now));
			this.behind = Math.abs(mistake) < JUMP_FROM_MS ? mistake : 0;
		}
		this.behindSince = now;
		this.offset = offset;
		this.halfTrip = halfTrip;
		this.measuredAt = now;
		this.isDoubtful = false;
	}

	/** The server's time, in milliseconds since 1970. */
	at(monotonic: number): number | null {
		return this.offset === null ? null : monotonic + this.offset - this.behindAt(monotonic);
	}

	/** How wrong at() may be, at most, in milliseconds. */
	marginAt(monotonic: number): number {
		return this.uncertaintyAt(monotonic) + Math.abs(this.behindAt(monotonic));
	}

	private uncertaintyAt(monotonic: number): number {
		return this.halfTrip + DRIFT * Math.max(0, monotonic - this.measuredAt);
	}

	private behindAt(monotonic: number): number {
		const left = Math.abs(this.behind) - CATCHING_UP * Math.max(0, monotonic - this.behindSince);
		return left <= 0 ? 0 : Math.sign(this.behind) * left;
	}
}
