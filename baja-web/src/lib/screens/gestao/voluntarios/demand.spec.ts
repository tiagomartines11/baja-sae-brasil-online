/** The numbers HR decides with: how many people each day takes, and what a copy or a change did. */
import { describe, expect, it } from 'vitest';
import { askedFor, changeLines, copyOutcome, dataOf, dataOfRole, dayTotal, everyDay, lineName, lineValue, placesOn, quickChoices, roleChoices, roleOf, type DemandLine } from './demand.ts';

const [PROJETO, FINAL] = [{ id: 1, name: 'Projeto' }, { id: 2, name: 'Final' }];
const line = (day: string, people: number, activities = [PROJETO], change: Partial<DemandLine> = {}): DemandLine => ({
	id: 1, mark: 'x', day, hours: null, activities, people, placed: 0, is_closed: false, committee: false, rank: null, credential: null, note: null, may_change: true, ...change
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
	// "Comitê" is not a rank: the line's rank is empty, and that must not read as "anybody".
	expect(askedFor(line(FRI, 1, [PROJETO], { committee: true }))).toBe('Comitê');
	expect(askedFor(line(FRI, 1, [PROJETO], { committee: true, credential: { id: 1, name: 'CNH' } }))).toBe('Comitê, com CNH');
});

// Projeto may have one line for Juiz and another for the committee. By the activity alone nobody could tell them apart.
it('which line it is', () => {
	expect(lineName(line(FRI, 1, [PROJETO, FINAL]))).toBe('Projeto → Final');
	expect(lineName(line(FRI, 1, [PROJETO], { committee: true }))).toBe('Projeto (Comitê)');
});

describe('who a line asks for, as one choice', () => {
	const ranks = [{ id: 1, name: 'Assessor' }, { id: 2, name: 'Juiz' }];
	it('offers the committee and then the highest rank first', () => {
		expect(roleChoices({ committee_name: 'Comitê', ranks }).map(({ name }) => name)).toEqual(['Qualquer', 'Comitê', 'Juiz', 'Assessor']);
	});
	// HR wrote lines for only one rank without knowing: the quick form said just "Juiz".
	it('says in the quick form whether the higher ranks may come too', () => {
		const choices = quickChoices({ committee_name: 'Comitê', ranks });
		expect(choices.map(({ name }) => name)).toEqual(['Qualquer', 'Comitê', 'Só Juiz', 'Só Assessor', 'Assessor ou acima']);
		expect(choices.slice(-2).map(({ data }) => data)).toEqual([{ committee: false, rank: 1, rank_only: true }, { committee: false, rank: 1, rank_only: false }]);
	});
	it('means that rank only, unless somebody says otherwise', () => {
		expect(dataOfRole(2)).toEqual({ committee: false, rank: 2, rank_only: true });
		expect(dataOfRole(2, false)).toEqual({ committee: false, rank: 2, rank_only: false });
		expect(dataOfRole('committee')).toEqual({ committee: true, rank: null, rank_only: false });
		expect(dataOfRole(null)).toEqual({ committee: false, rank: null, rank_only: false });
	});
	// Changing only the number of people writes the whole line again. The committee must not get lost on the way.
	it('comes back the same from a line on file', () => {
		const data = dataOf(line(FRI, 1, [PROJETO], { committee: true }));
		expect([data.committee, data.rank, roleOf(data)]).toEqual([true, null, 'committee']);
		expect(roleOf(dataOf(line(FRI, 1, [PROJETO], { rank: { id: 2, name: 'Juiz', only: true } })))).toBe(2);
	});
});

it('what a copy did, also when somebody pressed twice', () => {
	expect(copyOutcome({ lines: [line(FRI, 1), line(FRI, 2)], skipped: 0 })).toBe('2 linhas copiadas.');
	expect(copyOutcome({ lines: [line(FRI, 1)], skipped: 1 })).toBe('1 linha copiada. 1 já estava lá.');
	expect(copyOutcome({ lines: [], skipped: 4 })).toBe('Nada a copiar: 4 já estavam lá.');
});

it('the history says only what changed', () => {
	const then = { activities: ['Projeto'], day: FRI, hours: null, people: 6, committee: false, rank: null, rank_only: false, credential: null, note: null, is_closed: false };
	const said = (before: typeof then | null, after: object) => changeLines({ before, after: { ...then, ...after }, by: null, at: '' });
	expect(said(null, {})).toEqual(['Criada, com 6 pessoas']);
	expect(said(then, { people: 8, hours: { from: '06:00', to: '19:00' } })).toEqual(['Pessoas: de 6 para 8', 'Horas: de dia normal para das 06:00 às 19:00']);
	expect(said(then, { committee: true })).toEqual(['Cargo: de qualquer para Comitê']);
	expect(said(then, { is_closed: true })).toEqual(['Fechada']);
});

describe('what the table of a day is sorted by', () => {
	const ranks = [{ id: 1, name: 'Assessor' }, { id: 2, name: 'Juiz' }];
	const value = (change: Partial<DemandLine>, column: string) => lineValue({ ranks }, line(FRI, 6, [PROJETO], change), column);

	it('who may be there goes from anybody to the highest rank, and then the committee', () => {
		// By the letters it would be Assessor, Comitê, Juiz, Qualquer.
		const anybody = value({}, 'who');
		const assessor = value({ rank: { id: 1, name: 'Assessor', only: true } }, 'who');
		const judge = value({ rank: { id: 2, name: 'Juiz', only: true } }, 'who');
		const committee = value({ committee: true }, 'who');
		const inOrder = [anybody, assessor, judge, committee];
		expect([...inOrder].sort((one, other) => Number(one) - Number(other))).toEqual(inOrder);
		expect(new Set(inOrder).size).toBe(4);
	});

	it('a normal day comes before the lines with hours of their own, and no note is nothing', () => {
		expect(value({}, 'hours')).toBe('');
		expect(value({ hours: { from: '07:00', to: '12:00' } }, 'hours')).toBe('07:00');
		expect(value({}, 'note')).toBeNull();
		expect(value({ note: 'Levar trena' }, 'note')).toBe('Levar trena');
		expect(value({}, 'people')).toBe(6);
	});
});
