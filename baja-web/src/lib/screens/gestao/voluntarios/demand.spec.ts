/** The numbers HR decides with: how many people each day takes, and what a copy or a change did. */
import { describe, expect, it } from 'vitest';
import { askedFor, changeLines, copyOutcome, dayTotal, everyDay, placesOn, type DemandLine } from './demand.ts';

const [PROJETO, FINAL] = [{ id: 1, name: 'Projeto' }, { id: 2, name: 'Final' }];
const line = (day: string, people: number, activities = [PROJETO], change: Partial<DemandLine> = {}): DemandLine => ({
	id: 1, mark: 'x', day, hours: null, activities, people, placed: 0, is_closed: false, rank: null, credential: null, note: null, may_change: true, ...change
});
const [FRI, SAT] = ['2099-03-20', '2099-03-21'];

describe('how many people a day takes', () => {
	it('adds the lines of the day, and a closed one needs nobody', () => {
		expect(placesOn([line(FRI, 6), line(FRI, 4, [FINAL]), line(FRI, 9, [FINAL], { is_closed: true }), line(SAT, 3)], FRI)).toBe(10);
	});

	it('says by how much it passes the limit', () => {
		expect(dayTotal(171, SAT, 160)).toBe('sáb., 21/03: 171 lugares, 11 acima do limite de 160');
		expect(dayTotal(160, SAT, 160)).toBe('sáb., 21/03: 160 lugares, de até 160');
		// Who leads an activity is not told the limit: the number is only of their lines.
		expect(dayTotal(1, SAT, null)).toBe('sáb., 21/03: 1 lugar');
		// Reports have no days.
		expect(dayTotal(20, null, 30)).toBe('No total: 20 lugares, de até 30');
	});

	// The same 4 people do Projeto and then Final: 4 in each row, and still 4 people in the day.
	it('a line with two activities counts in both rows and once in the day', () => {
		const lines = [line(FRI, 4, [PROJETO, FINAL]), line(SAT, 2)];
		const rows = everyDay({ days: [FRI, SAT], activities: [{ ...PROJETO, parent: null, level: 0, may_use: true }, { ...FINAL, parent: null, level: 0, may_use: true }, { id: 3, name: 'Enduro', parent: null, level: 0, may_use: true }] }, lines);
		expect(rows.map(({ name, people }) => [name, ...people])).toEqual([['Projeto', 4, 2], ['Final', 4, 0]]);
		expect(placesOn(lines, FRI)).toBe(4);
	});
});

it('who may be on a line', () => {
	const juiz = { id: 1, name: 'Juiz', only: false };
	expect(askedFor(line(FRI, 1))).toBe('');
	expect(askedFor(line(FRI, 1, [PROJETO], { rank: juiz, credential: { id: 1, name: 'CNH' } }))).toBe('Juiz ou acima, com CNH');
	expect(askedFor(line(FRI, 1, [PROJETO], { rank: { ...juiz, only: true } }))).toBe('Só Juiz');
	expect(askedFor(line(FRI, 1, [PROJETO], { credential: { id: 1, name: 'CNH' } }))).toBe('Com CNH');
});

it('what a copy did, also when somebody pressed twice', () => {
	expect(copyOutcome({ lines: [line(FRI, 1), line(FRI, 2)], skipped: 0 })).toBe('2 linhas copiadas.');
	expect(copyOutcome({ lines: [line(FRI, 1)], skipped: 1 })).toBe('1 linha copiada. 1 já estava lá.');
	expect(copyOutcome({ lines: [], skipped: 4 })).toBe('Nada a copiar: 4 já estavam lá.');
});

it('the history says only what changed', () => {
	const then = { activities: ['Projeto'], day: FRI, hours: null, people: 6, rank: null, rank_only: false, credential: null, note: null, is_closed: false };
	const said = (before: typeof then | null, after: object) => changeLines({ before, after: { ...then, ...after }, by: null, at: '' });
	expect(said(null, {})).toEqual(['Criada, com 6 pessoas']);
	expect(said(then, { people: 8, hours: { from: '06:00', to: '19:00' } })).toEqual(['Pessoas: de 6 para 8', 'Horas: de dia normal para das 06:00 às 19:00']);
	expect(said(then, { is_closed: true })).toEqual(['Fechada']);
});
