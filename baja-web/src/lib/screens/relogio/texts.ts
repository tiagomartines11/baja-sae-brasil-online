/** What the official clock shows, in Portuguese. */
import type { ClockKeeper } from './clockKeeper.ts';

/**
 * Brasília is 3 hours behind UTC all year. Written here and not asked to the
 * phone: an old one may still apply the summer time that ended in 2019. If
 * summer time ever returns, this is the line that changes.
 */
const BRASILIA_MS = -3 * 3_600_000;

/** "10:32:07" */
export function timeOfDay(serverTime: number): string {
	return new Date(serverTime + BRASILIA_MS).toISOString().slice(11, 19);
}

/** Rounded up: "± 0,1 s" must never promise more than is known. */
export function marginText(marginMs: number): string {
	const tenths = Math.max(1, Math.ceil(marginMs / 100));
	return `± ${Math.floor(tenths / 10)},${tenths % 10} s`;
}

export interface Shown {
	time: string;
	/** The line under the time. */
	note: string;
	/** Drawn as uncertain. */
	isDoubtful: boolean;
}

export function shownAt(keeper: ClockKeeper, monotonic: number): Shown {
	const now = keeper.time.at(monotonic);
	if (now === null) {
		const note = keeper.hasNoSignal ? 'Sem sinal. O relógio ainda não foi acertado.' : 'Acertando o relógio…';
		return { time: '--:--:--', note, isDoubtful: true };
	}
	const setAt = timeOfDay(keeper.lastAnswerAt ?? now).slice(0, 5);
	if (!keeper.time.isSure) {
		return { time: timeOfDay(now), note: `Horário não confirmado. Acertado pela última vez às ${setAt}.`, isDoubtful: true };
	}
	const margin = marginText(keeper.time.marginAt(monotonic));
	return { time: timeOfDay(now), note: keeper.hasNoSignal ? `${margin}. Sem sinal, acertado às ${setAt}.` : margin, isDoubtful: false };
}
