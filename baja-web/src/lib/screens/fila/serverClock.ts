/**
 * What time it is on the server, worked out from its answers.
 *
 * A car has a minute or two to arrive at the door, and everybody must see the
 * same time left. The clock of a phone may be minutes off, so it is not used:
 * each answer says when the server made it, and only the time that passed
 * since then is measured here.
 *
 * An answer takes a moment to arrive, and Cloudflare may have kept it for a
 * while (`ageMs`), so what an answer tells is never ahead of the real time,
 * only behind. Of several answers, the one furthest ahead is the best.
 *
 * `nowMs` is always performance.now(): it only goes forward, even when
 * somebody sets the phone's clock.
 */
export class ServerClock {
	#aheadMs: number | null = null;
	#startsAgain = false;

	/** Learns from an answer that has just arrived. */
	note(serverTimeMs: number, ageMs: number, nowMs: number): void {
		const aheadMs = serverTimeMs + ageMs - nowMs;
		if (this.#aheadMs === null || this.#startsAgain || aheadMs > this.#aheadMs) this.#aheadMs = aheadMs;
		this.#startsAgain = false;
	}

	/**
	 * The page was away. On some phones performance.now() stops while they
	 * sleep, so the next answer counts, even if it seems to be behind.
	 */
	startAgain(): void {
		this.#startsAgain = true;
	}

	/** The server's time now, or null before the first answer. */
	at(nowMs: number): number | null {
		return this.#aheadMs === null ? null : nowMs + this.#aheadMs;
	}
}
