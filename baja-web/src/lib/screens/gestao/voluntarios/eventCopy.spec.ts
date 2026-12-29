import { describe, expect, it } from 'vitest';
import { EventCopy } from './eventCopy.svelte.ts';
import { firstDay, nextYears, renamed, shifted, type EventToCopy } from './eventCopy.ts';

/*
 * The event of last time: reports in February, and the competition from
 * Thursday 18 to Sunday 21 March 2027. Two sign-ups.
 */
const round = (id: number, change: object = {}) => ({
	id, name: 'Competição', kind: 'presenca' as const, from: '2027-03-18', to: '2027-03-21', activities: 51, has_rules: true,
	items: [{ id: id * 10, name: 'Confirmar presença', kind: 'confirmacao', deadline: '2027-02-10T18:00' }, { id: id * 10 + 1, name: 'Hotel', kind: 'equipe', deadline: null }],
	demand: [{ day: '2027-03-18', lines: 2, places: 7 }], ...change
});
const LAST: EventToCopy = {
	name: 'Nacional 2027',
	campaigns: [
		{ id: 1, name: 'Nacional 2027, graduados', audience: 'formados', opens_at: '2027-01-07T09:00', closes_at: '2027-01-19T23:59', emails: 8, rounds: [round(11, { id: 12, name: 'Relatórios', kind: 'entrega', from: '2027-02-15', to: '2027-02-28', items: [], demand: [] }), round(11)] },
		{ id: 2, name: 'Nacional 2027, comissários', audience: 'nao_formados', opens_at: '2027-01-07T09:00', closes_at: null, emails: 0, rounds: [round(21)] }
	]
};
const copy = () => new EventCopy(LAST, '2027-10-01');

describe('the dates of next year', () => {
	// 18 March 2027 is a Thursday. So is 16 March 2028, after a leap day.
	it('keep the day of the week', () => {
		expect(nextYears('2027-03-18', '2027-10-01')).toBe('2028-03-16');
		expect(new Date('2027-03-18').getUTCDay()).toBe(new Date('2028-03-16').getUTCDay());
	});
	// Nobody copies the event of 2024 to have one in 2025, when today is in 2027.
	it('are never in the past', () => expect(nextYears('2024-03-21', '2027-10-01') > '2027-10-01').toBe(true));
	it('keep the time', () => expect(shifted('2027-01-19T23:59', 364)).toBe('2028-01-18T23:59'));
	// The reports come first, but it is the competition that HR has in the calendar.
	it('are counted from the competition', () => expect(firstDay(LAST)).toBe('2027-03-18'));
	it('change the year in a name, and nothing else', () => {
		expect(renamed('Nacional 2027, graduados', '2027-03-18', '2028-03-16')).toBe('Nacional 2028, graduados');
		expect(renamed('Etapa Sul', '2027-03-18', '2028-03-16')).toBe('Etapa Sul');
	});
});

describe('the page "Novo evento"', () => {
	it('opens with everything filled in', () => {
		const page = copy();
		expect([page.name, page.first, page.problem]).toEqual(['Nacional 2028', '2028-03-16', '']);
		expect(page.demand).toEqual({ lines: 4, places: 14 });
		const { campaigns, ...rest } = page.request();
		expect(rest).toEqual({ event: 1, name: 'Nacional 2028', with_demand: true });
		expect(campaigns[0]).toMatchObject({ name: 'Nacional 2028, graduados', opens_at: '2028-01-06T09:00', closes_at: '2028-01-18T23:59' });
		expect(campaigns[0].rounds).toEqual([{ id: 12, from: '2028-02-14', to: '2028-02-27' }, { id: 11, from: '2028-03-16', to: '2028-03-19' }]);
		expect(campaigns[1].closes_at).toBeNull();
	});
	// What had no deadline gets none. What had one keeps its time of the day.
	it('moves the deadlines too', () => expect(copy().request().campaigns[0].items).toEqual([{ id: 110, deadline: '2028-02-09T18:00' }, { id: 111, deadline: null }]));

	/*
	 * HR corrects one date by hand, and then notices that the competition is a
	 * week later. The others move. The one that was typed is left alone: the
	 * page must not undo what somebody wrote.
	 */
	it('never changes a date that somebody typed', () => {
		const page = copy();
		page.setDate('closes:1', '2028-01-25T23:59');
		page.setDate('deadline:111', '2028-02-20');
		page.first = '2028-03-23';
		const [campaign] = page.request().campaigns;
		expect([campaign.opens_at, campaign.closes_at]).toEqual(['2028-01-13T09:00', '2028-01-25T23:59']);
		expect(campaign.items[1].deadline).toBe('2028-02-20T23:59');
	});
	it('brings only the sign-ups that are ticked', () => {
		const page = copy();
		page.choose(LAST.campaigns[0], false);
		expect(page.request().campaigns.map(({ id }) => id)).toEqual([2]);
		expect(page.demand.places).toBe(7);
		page.choose(LAST.campaigns[1], false);
		expect(page.problem).toContain('pelo menos uma');
	});
	it('says what to correct, and where', () => {
		const page = copy();
		page.setDate('to:11', '2028-03-01');
		expect(page.problem).toBe('Nacional 2028, graduados, Competição: o último dia é antes do primeiro.');
		page.setDate('to:11', '2028-03-19');
		page.setDate('closes:1', '2028-01-01T09:00');
		expect(page.problem).toContain('fecham antes de abrir');
		page.first = '';
		expect(page.problem).toContain('primeiro dia');
	});
});
