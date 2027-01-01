/**
 * What the page of a leader offers, without a browser and without a server.
 *
 * The scene, all invented. Leo leads Segurança and what is below it:
 *
 *     Segurança
 *       Tenda 1    Ana, Bia    08:00 às 18:00
 *       Tenda 2    Caio        08:00 às 18:00
 *       Ronda      Duda        18:00 às 22:00
 *     Projeto                  Leo only reads it
 */
import { describe, expect, it } from 'vitest';
import { countText, destinations, openingDay, partners, peopleOn, toldLine, whereIs, type LedAllocation, type LedPerson } from './ledAllocation.ts';
import { LedChange } from './ledChange.svelte.ts';

const person = (id: number, line: number, name: string, other: Partial<LedPerson> = {}): LedPerson => ({
	person: id, line, name, nickname: null, role: null, state: 'confirmado', phone: null, place_from: '08:00', from: '08:00', to: '18:00', why_not: null, ...other
});
const ana = person(1, 10, 'Ana Teste');
const bia = person(2, 10, 'Bia Teste');
const caio = person(3, 20, 'Caio Teste');
const duda = person(4, 30, 'Duda Teste', { place_from: '18:00', from: '18:00', to: '22:00' });
const day = (date: string | null, caioNow = caio) => ({
	day: date,
	activities: [
		{ id: 101, count: '2 de 2', by_default: 0, people: [ana, bia] },
		{ id: 102, count: '1 de 2', by_default: 0, people: [caioNow] },
		{ id: 103, count: '1 de 1', by_default: 0, people: [duda] }
	]
});
const board: LedAllocation = {
	id: 1, name: 'Rodada', event_name: 'Evento de Teste', from: '2099-03-20', to: '2099-03-22', today: '2099-03-21', why_not: null,
	activities: [
		{ id: 100, name: 'Segurança', level: 0, is_led: true },
		{ id: 101, name: 'Tenda 1', level: 1, is_led: true },
		{ id: 102, name: 'Tenda 2', level: 1, is_led: true },
		{ id: 103, name: 'Ronda', level: 1, is_led: true },
		{ id: 200, name: 'Projeto', level: 0, is_led: false }
	],
	days: [day('2099-03-20'), day('2099-03-22')]
};
const [friday, sunday] = board.days;

describe('the day the page opens on', () => {
	it('is today, when somebody works today', () => expect(openingDay({ ...board, today: '2099-03-20' })).toBe(friday));
	it('is the next day with work, when nobody does', () => expect(openingDay(board)).toBe(sunday));
	it('is the last one, when it is all over', () => expect(openingDay({ ...board, today: '2099-04-01' })).toBe(sunday));
	it('is none, when there is nobody', () => expect(openingDay({ ...board, days: [] })).toBeNull());
});

describe('how many people', () => {
	it('of the day: each person once, also on a place that two activities share', () => {
		const shared = { ...friday, activities: [friday.activities[0], { ...friday.activities[1], people: [ana, caio] }] };
		expect(peopleOn(shared)).toBe('3 pessoas');
	});
	it('of an activity: whoever is there by default is apart', () => {
		expect(countText({ count: '4 de 5', by_default: 0 })).toBe('4 de 5');
		expect(countText({ count: '4 de 5', by_default: 2 })).toBe('4 de 5, mais 2 no lugar padrão');
		expect(countText({ count: null, by_default: 2 })).toBe('2 no lugar padrão');
	});
});

describe('where somebody can go', () => {
	it('to every activity they lead, also a full one, but not where the person is, and not where they only read', () =>
		expect(destinations(board, friday, ana).map(({ name, count }) => [name, count])).toEqual([['Segurança', ''], ['Tenda 2', '1 de 2'], ['Ronda', '1 de 1']]));
	it('the page says where they are now', () => expect(whereIs(board, friday, ana)).toBe('Tenda 1, 08:00 às 18:00'));
});

describe('who can swap', () => {
	it('whoever is in another activity at the same hours. Bia is in the same one, and Duda comes at night', () =>
		expect(partners(board, friday, ana)).toEqual([{ person: caio, where: 'Tenda 2, 08:00 às 18:00' }]));
	it('nobody that they cannot move', () => expect(partners(board, day('2099-03-20', { ...caio, why_not: 'Só o RH muda.' }), ana)).toEqual([]));
	it('the hours are the ones of the place: who came to it at noon can still swap', () =>
		expect(partners(board, day('2099-03-20', { ...caio, from: '12:00' }), ana)).toHaveLength(1));
});

describe('what the window says about telling', () => {
	const one = { name: 'Ana Teste', would_be_told: true, cannot_tell: null };
	it('they are told', () => expect(toldLine(one)).toBe('Ana recebe um aviso agora, na página e por e-mail.'));
	it('nothing changes for them', () => expect(toldLine({ ...one, would_be_told: false })).toBe('Nada muda no que Ana lê, então não há aviso.'));
	it('they cannot be told, and the server says why', () => expect(toldLine({ ...one, would_be_told: false, cannot_tell: 'Ana ainda não foi avisada pelo RH.' })).toBe('Ana ainda não foi avisada pelo RH.'));
});

describe('a change by a leader', () => {
	it('sends only what a leader may say: no reason, no message, and no choice about telling', async () => {
		const sent: Record<string, unknown>[] = [];
		const answer = { saved: true, mark: 'm1', at: '2099-03-20 08:00:00', time: '08:00', confirm: ['Fora do horário dela.'], is_extra: true, people: [], counts: [], board: null };
		const change = new LedChange((async (_path: string, body: Record<string, unknown>) => {
			sent.push(body);
			return answer;
		}) as unknown as ConstructorParameters<typeof LedChange>[0]);
		const wanted = { kind: 'move', person: 1, line: 10, to: { kind: 'same_hours', activity: 102 } } as const;
		await change.rehearse(wanted);
		expect([change.step, change.asksReason, change.mustSayWhy]).toEqual(['review', false, false]);
		await change.save(true);
		expect(change.step).toBe('done');
		expect(sent).toEqual([
			{ change: wanted, rehearsal: true, worked_until: {} },
			{ change: wanted, rehearsal: false, mark: 'm1', confirmed: true, worked_until: {} }
		]);
	});
});
