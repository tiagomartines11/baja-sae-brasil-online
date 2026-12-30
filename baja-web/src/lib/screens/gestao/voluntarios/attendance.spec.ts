/* Tests for attendance.ts: what a row, a day and the line at the end of the screen say. */
import { describe, expect, it } from 'vitest';
import type { Known } from '#lib/attendance/outbox.svelte.ts';
import type { Mark, Pending } from '#lib/attendance/pendingMarks.ts';
import { barLine, countOf, dayText, hoursLine, ledRounds, restLabel, rowOf, rowReading, rowStatus, sortActivities, type Attendee } from './attendance.ts';

const place = { round: 12, day: '2027-03-17', person: 1, activity: 5 };
const person = (mark: Mark | null = null): Attendee => ({ id: 1, name: 'Ana Teste', hours: [{ from: '08:00', to: '12:00' }], has_left: false, mark, by: mark === null ? null : 'leo', at: mark === null ? null : '2027-03-17T12:12:00Z' });
const waiting = (mark: Mark | null): Pending => ({ ...place, mark, seen: null, tried: [] });
const known = (mark: Mark | null, heard = 200): Known => ({ mark, by: 'rh', at: null, heard });
/** The list was asked for at 100. */
const row = (who: Attendee, about: Parameters<typeof rowOf>[3] = {}) => rowOf(place, who, 100, about);

describe('one row', () => {
	it('nobody marked it: "Não conferido", and never that they did not come', () => {
		expect(rowStatus(row(person()), false)).toBe('Não conferido');
	});
	it('the server has it: who and when, on Brasília’s clock', () => {
		expect(rowStatus(row(person('came')), false)).toBe('Salvo por leo, 17/03 às 09:12');
	});
	it('on the way it is shown as chosen, and never as saved', () => {
		const one = row(person('came'), { waiting: waiting('absent') });
		expect([one.mark, one.onServer, rowStatus(one, false), rowStatus(one, true)]).toEqual(['absent', 'came', 'Salvando…', 'Só neste aparelho']);
	});
	it('what the server said after the list was asked for is newer than the list', () => {
		expect(row(person('came'), { answer: known('part') }).mark).toBe('part');
		expect(row(person('came'), { answer: known('part', 50) }).mark).toBe('came');
	});
	it('until they choose, or when it was refused, only what is saved counts', () => {
		const chosen = row(person(), { waiting: waiting('came'), held: { kind: 'choose', theirs: known('absent') } });
		expect([chosen.state, chosen.mark, chosen.waiting?.mark]).toEqual(['choose', 'absent', 'came']);
		const refused = row(person(), { waiting: waiting('came'), held: { kind: 'refused', reason: 'x' } });
		expect([refused.state, refused.mark, rowStatus(refused, false)]).toEqual(['refused', null, 'Não foi salvo']);
	});
	it('somebody who left and came back has two hours, and some have none', () => {
		expect(hoursLine({ hours: [{ from: '08:00', to: '12:00' }, { from: '14:00', to: '18:00' }] })).toBe('08:00 às 12:00 e 14:00 às 18:00');
		expect(hoursLine({ hours: [] })).toBe('');
	});
});

describe('counting', () => {
	it('counts each mark, and what nobody marked', () => {
		expect(countOf([row(person('came')), row(person('part')), row(person())])).toEqual({ people: 3, came: 1, part: 1, absent: 0, unmarked: 1 });
	});
	it('under the button of a day', () => {
		const text = (people: number, unmarked: number, isFuture = false) => dayText({ people, unmarked }, isFuture);
		expect([text(0, 0), text(5, 0), text(5, 1), text(5, 4), text(5, 5, true), text(1, 1, true)]).toEqual(['ninguém', 'conferido', 'falta 1', 'faltam 4', '5 pessoas', '1 pessoa']);
		expect([restLabel(0), restLabel(1), restLabel(8)]).toEqual(['Todos conferidos', 'Marcar o que falta como Veio', 'Marcar os 8 que faltam como Veio']);
	});
	it('sorts HR’s table by any column, and back to the usual order', () => {
		const activity = (id: number, name: string, rows: ReturnType<typeof row>[]) => ({ id, name, mayMark: true, rows, count: countOf(rows) });
		const list = [activity(1, 'Suspensão', [row(person())]), activity(2, 'Área', [row(person('came')), row(person())]), activity(3, 'Motor', [])];
		const order = (sort: string) => sortActivities(list, sort).map(({ id }) => id);
		expect([order(''), order('name'), order('people'), order('-people')]).toEqual([[1, 2, 3], [2, 3, 1], [3, 1, 2], [2, 1, 3]]);
	});
});

describe('for who only reads', () => {
	it('the mark is a sentence, with who and when', () => {
		expect(rowReading(row(person('came')))).toBe('Veio. Marcado por leo, 17/03 às 09:12');
		expect(rowReading({ mark: 'absent', by: null, at: null })).toBe('Não veio');
	});
	it('without a mark, never that they did not come', () => expect(rowReading(row(person()))).toBe('Não conferido'));
});

describe('the line at the end of the screen', () => {
	const line = (change: Partial<Parameters<typeof barLine>[0]>) => barLine({ unsent: 0, held: 0, status: 'saved', hasNoSession: false, isKept: true, savedAt: null, ...change });
	it('says that all is saved only when it is', () => {
		expect(line({}).text).toBe('Cada marca é salva na hora.');
		expect(line({ savedAt: '14:32' }).text).toBe('Tudo salvo às 14:32.');
		expect(line({ unsent: 2, status: 'sending', savedAt: '14:32' })).toMatchObject({ text: 'Salvando 2 marcas…', action: null });
		expect(line({ held: 1, savedAt: '14:32' })).toMatchObject({ action: 'held', isWarning: true });
	});
	it('without a signal, how many are only here, and that they go by themselves', () => {
		expect(line({ unsent: 3, status: 'offline' })).toEqual({ text: 'Sem conexão: 3 marcas só neste aparelho. Vão sozinhas quando ela voltar.', action: 'retry', isWarning: true });
		expect(line({ unsent: 1, status: 'offline' }).text).toContain('1 marca só neste aparelho. Vai sozinha');
	});
	it('the session ended, or the browser keeps nothing', () => {
		expect(line({ unsent: 1, status: 'offline', hasNoSession: true }).action).toBe('login');
		expect(line({ unsent: 1, status: 'offline', isKept: false }).text).toContain('Não feche esta página');
	});
});

describe('the leader’s events', () => {
	const mine = (id: number) => ({ id, name: 'Etapa', event_name: 'Nacional', program: 'BAJA', from: '2027-03-17', to: '2027-03-20', is_published: true, has_event: true, activities: [] });
	const marking = (id: number, until: string | null) => ({ id, name: 'Etapa', event_name: 'Nacional', from: '2027-03-17', to: '2027-03-20', until });
	it('joins both lists, and an event that is over is only for marking', () => {
		const rounds = ledRounds({ rounds: [mine(1), mine(2)] }, { rounds: [marking(2, '2027-03-22'), marking(3, '2027-03-15')] });
		expect(rounds.map(({ id, mine: one, canMark, until }) => [id, one !== null, canMark, until])).toEqual([[3, false, true, '2027-03-15'], [1, true, false, null], [2, true, true, '2027-03-22']]);
	});
	it('who is also of HR does not get every event here', () => {
		expect(ledRounds({ rounds: [mine(1)] }, { rounds: [marking(1, null), marking(9, null)] }).map(({ id, canMark }) => [id, canMark])).toEqual([[1, true]]);
	});
});
