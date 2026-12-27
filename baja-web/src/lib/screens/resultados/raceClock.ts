/**
 * Works out the race time to show right now.
 *
 * The API sends the race time as it was at one instant of the server's clock
 * (`elapsed_ms` at `server_time_ms`). We note when that answer arrived, on the
 * visitor's own clock, and add the time that has passed since. Using only
 * differences on the visitor's clock means a wrong clock on the phone does not
 * matter.
 */
export interface ClockReading {
	state: string;
	elapsedMsAtAnswer: number | null;
	/** Value of the visitor's clock (Date.now()) when the answer arrived. */
	answerArrivedAtMs: number;
}

export function currentRaceTimeMs(reading: ClockReading, nowMs: number): number | null {
	if (reading.elapsedMsAtAnswer === null) return null;
	// Only a running race moves. A red flag or the finish freezes the clock.
	if (reading.state !== 'running') return reading.elapsedMsAtAnswer;
	return reading.elapsedMsAtAnswer + Math.max(0, nowMs - reading.answerArrivedAtMs);
}
