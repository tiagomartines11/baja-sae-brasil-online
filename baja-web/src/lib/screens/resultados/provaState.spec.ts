/*
 * Tests for provaState.ts: what is written above a table made of one prova.
 *
 * How to read a test file: `describe` names the thing being tested, each `it`
 * states one behaviour in plain words, and `expect(a).toBe(b)` fails the test
 * if a is not exactly b. Run them all with:  npm test
 */
import { describe, expect, it } from 'vitest';
import type { EventAnswer, ProvaState } from '#lib/api/types.ts';
import { hasRoomForProvaState, lastChangeText, provaStateFlag } from './provaState';

/** 28 March 2026, 13:00 in London and 10:00 in Brasília. */
const TEN_IN_BRASILIA = Date.UTC(2026, 2, 28, 13, 0);

/** A prova going on for 85 minutes, except for what the test changes. */
function prova(changes: Partial<ProvaState> = {}): ProvaState {
	return { prova_id: 'END', status: 'partial', elapsed_ms: 85 * 60_000, updated_at_ms: TEN_IN_BRASILIA, ...changes };
}

describe('provaStateFlag (the flag under the name of the result)', () => {
	it('says for how long a prova has been going on, in hours and minutes', () => {
		expect(provaStateFlag(prova(), false)).toEqual({ kind: 'ok', text: 'Prova em andamento: 01:25' });
	});

	it('leaves the time out when no start was recorded, as in most provas', () => {
		expect(provaStateFlag(prova({ elapsed_ms: null }), false)?.text).toBe('Prova em andamento');
	});

	it('uses the chequered flag for a closed prova, also after the event', () => {
		expect(provaStateFlag(prova({ status: 'final' }), false)).toEqual({ kind: 'done', text: 'Prova finalizada' });
		expect(provaStateFlag(prova({ status: 'final' }), true)?.text).toBe('Prova finalizada');
	});

	it('does not say "em andamento" in an event that is over', () => {
		// Real case: in several old events the judges never closed the provas.
		expect(provaStateFlag(prova(), true)).toBeNull();
	});

	it('says nothing for several provas, or for a word it does not know', () => {
		expect(provaStateFlag(null, false)).toBeNull();
		expect(provaStateFlag(prova({ status: 'suspended' }), false)).toBeNull();
	});
});

describe('lastChangeText', () => {
	it("writes Brasília's time, whatever the time zone of the phone", () => {
		expect(lastChangeText(prova())).toBe('Última alteração: 28/03/2026 às 10:00');
	});

	it('says nothing when no change was recorded', () => {
		expect(lastChangeText(prova({ updated_at_ms: null }))).toBeNull();
		expect(lastChangeText(null)).toBeNull();
	});
});

describe('hasRoomForProvaState (is a line kept free above the table?)', () => {
	const table = (id: string, provas: string[]) => ({ id, name: id, group: null, type: 'table', provas });
	const event = { resultados: [table('26BR_END', ['END']), table('26BR_GER', ['END', 'ACE'])] } as unknown as EventAnswer;

	it('yes for a table of one prova, no for the overall standings', () => {
		expect(hasRoomForProvaState(event, '26BR_END')).toBe(true);
		expect(hasRoomForProvaState(event, '26BR_GER')).toBe(false);
	});

	it('yes for a table that is not in the menu: it may be of one prova', () => {
		expect(hasRoomForProvaState(event, '26BR_XYZ')).toBe(true);
	});

	it('no for a race or a tournament', () => {
		expect(hasRoomForProvaState(event, null)).toBe(false);
	});
});
