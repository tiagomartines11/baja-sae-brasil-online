/**
 * What the page says about the prova a table is made of: whether the judges
 * are still entering it, for how long it has been going on, and when it last
 * changed.
 *
 * Only a table made of exactly one prova has this. The overall standings are
 * made of many, and the API then sends null.
 */
import type { EventAnswer, ProvaState } from '#lib/api/types.ts';
import { formatRaceClock } from './formatting';
import type { FlagLabel } from './labels';

/**
 * The lines to keep free above a table, known before the table arrives:
 * filling them later must not push the table down.
 *
 * @param resultadoId null when what is shown is not a table
 */
export function hasRoomForProvaState(event: EventAnswer, resultadoId: string | null): boolean {
	if (resultadoId === null) return false;
	const listed = event.resultados.find(({ id }) => id === resultadoId);
	// One left out of the menu can still be opened by its address. Nothing is
	// known about it yet, so it gets the room.
	return listed === undefined || listed.provas.length === 1;
}

/** The flag under the result's name; null when there is nothing sure to say. */
export function provaStateFlag(state: ProvaState | null, eventFinished: boolean): FlagLabel | null {
	if (state?.status === 'final') return { kind: 'done', text: 'Prova finalizada' };
	// In an event that is over, a prova nobody closed is not still going on.
	if (state?.status !== 'partial' || eventFinished) return null;
	if (state.elapsed_ms === null) return { kind: 'ok', text: 'Prova em andamento' };
	const hoursAndMinutes = formatRaceClock(state.elapsed_ms).slice(0, -3);
	return { kind: 'ok', text: `Prova em andamento: ${hoursAndMinutes}` };
}

// Always Brasília's time, also for somebody abroad: it is the event's time.
const day = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeZone: 'America/Sao_Paulo' });
const time = new Intl.DateTimeFormat('pt-BR', { timeStyle: 'short', timeZone: 'America/Sao_Paulo' });

/** "Última alteração: 28/03/2026 às 10:00". Null for old events, which have no date recorded. */
export function lastChangeText(state: ProvaState | null): string | null {
	if (state === null || state.updated_at_ms === null) return null;
	return `Última alteração: ${day.format(state.updated_at_ms)} às ${time.format(state.updated_at_ms)}`;
}
