/*
 * Tests for tableModel.ts, which prepares an API table for drawing.
 *
 * `overallTable` below is a cut-down copy of the "Geral" example in
 * docs/results-api.md: the same columns, two teams.
 */
import { describe, expect, it } from 'vitest';
import type { ResultTableAnswer } from '#lib/api/types.ts';
import type { TextLine } from './displayText';
import { buildDisplayTable, isRightAligned, linesToDraw } from './tableModel';

/** All the text of a cell as one string, lines separated by " / ". */
function textOf(lines: TextLine[]): string {
	return lines.map((line) => line.map((piece) => piece.text).join(' ')).join(' / ');
}

const overallTable: ResultTableAnswer = {
	event_id: '26BR',
	resultado_id: '26BR_GER',
	name: 'Geral',
	spoilers_active: false,
	ranking: { by: 'Total', order: 'desc' },
	columns: [
		{ header: 'Pos', kind: 'position', ranking: false },
		{ header: '#', kind: 'team_number', ranking: false },
		{ header: 'Equipe', kind: 'team', ranking: false },
		{ header: 'Região', kind: 'formula', ranking: false },
		{ header: 'Enduro', kind: 'formula', ranking: false },
		{ header: 'Total', kind: 'formula', ranking: true }
	],
	rows: [
		{
			position: 1,
			team: { number: 5, name: 'Poli Baja', school: 'Poli USP', state: 'SP', disqualified: false },
			cells: [{ raw: 1 }, { raw: 5 }, { raw: 'Poli Baja' }, { raw: 'SP' }, { raw: 330.43 }, { raw: 816.24 }]
		},
		{
			position: null,
			team: { number: 9, name: 'Procobaja ', school: 'UFSC', state: 'SC', disqualified: true },
			cells: [{ raw: null }, { raw: 9 }, { raw: 'Procobaja ' }, { raw: 'SC' }, { raw: null }, { raw: null }]
		}
	]
};

describe('buildDisplayTable', () => {
	const table = buildDisplayTable(overallTable);

	it('leaves out the three columns the page always draws itself', () => {
		// Position, car number and team have fixed places in every row, so
		// only the remaining columns are "value columns".
		expect(table.valueColumns.map((column) => column.header)).toEqual(['Região', 'Enduro', 'Total']);
	});

	it('marks the column the table is ranked by', () => {
		const rankingColumn = table.valueColumns.find((column) => column.isRanking);
		expect(rankingColumn?.header).toBe('Total');
	});

	it('right-aligns columns that hold numbers and not the ones that hold text', () => {
		const numericByHeader = Object.fromEntries(
			table.valueColumns.map((column) => [column.header, column.isNumeric])
		);
		expect(numericByHeader).toEqual({ Região: false, Enduro: true, Total: true });
	});

	it('formats every value of a row, in the order of the value columns', () => {
		// Each cell is a list of lines, and each line a list of pieces of text.
		// `textOf` below glues that back into one text to keep this test short.
		expect(table.rowsByKey.get('5#1')?.valueLines.map(textOf)).toEqual(['SP', '330,43', '816,24']);
	});

	it('keeps the raw values for sorting, apart from what is drawn', () => {
		expect(table.rowsByKey.get('5#1')?.sortValues).toEqual(['SP', 330.43, 816.24]);
		// The unranked team has no value in the two score columns.
		expect(table.rowsByKey.get('9#1')?.sortValues).toEqual(['SC', null, null]);
	});

	it('writes the position with the ordinal indicator', () => {
		expect(table.rowsByKey.get('5#1')?.positionText).toBe('1º');
	});

	it('marks first, second and third place as podium places, and nobody else', () => {
		// Podium places are drawn in gold, silver and bronze.
		expect(table.rowsByKey.get('5#1')?.podiumPlace).toBe(1);
		// The second team of the example is not ranked (position null).
		expect(table.rowsByKey.get('9#1')?.podiumPlace).toBeNull();
	});

	it('shows a dash as the position of a team that is not ranked', () => {
		expect(table.rowsByKey.get('9#1')?.positionText).toBe('–');
	});

	it('cleans the team name and carries the disqualified flag', () => {
		const row = table.rowsByKey.get('9#1');
		expect(row?.teamName).toBe('Procobaja');
		expect(row?.isDisqualified).toBe(true);
	});

	it('lists the rows in the order the API sent them, which is the ranking', () => {
		expect(table.rankingOrder).toEqual(['5#1', '9#1']);
	});

	it('gives separate keys to a team that has several rows (a prova with several runs)', () => {
		const twoRunsOfTheSameTeam: ResultTableAnswer = {
			...overallTable,
			rows: [overallTable.rows[0], overallTable.rows[0]]
		};
		// "#1" and "#2" are the first and second time car 5 appears.
		expect(buildDisplayTable(twoRunsOfTheSameTeam).rankingOrder).toEqual(['5#1', '5#2']);
	});
});

describe('linesToDraw (what a cell shows)', () => {
	it('formats the raw number when the official page shows a plain number', () => {
		// These two values are from the API documentation: the page would
		// print 252.4, and we print it with a comma.
		const lines = linesToDraw({ raw: 252.39999999999998, display: 252.39999999999998 });
		expect(textOf(lines)).toBe('252,4');
	});

	it('reads the official HTML when it has marks, keeping the struck-through score', () => {
		// The raw value is only the score that counts (0). The discarded
		// 13.87 exists only in the HTML, so the HTML is what we read.
		const lines = linesToDraw({ raw: 0, display: '<b>0</b><br /> <s>13.87</s>' });
		// `toMatchObject` checks only the fields listed here; a piece has more.
		expect(lines).toMatchObject([
			[{ text: '0', isStruck: false, isStrong: true }],
			[{ text: '13,87', isStruck: true, isStrong: false }]
		]);
	});

	it('shows one dash, not one per entry, for a list with no values (a team that did not run)', () => {
		expect(textOf(linesToDraw({ raw: [null, null, null], display: '' }))).toBe('–');
	});

	it('shows only the runs made when a list has a single value and no marks', () => {
		// A team with one run out of six. The official page shows just "15.81":
		// no bold, no line break, so no HTML at all. The raw list still has
		// six entries, five of them empty. We must show one line, as the
		// official page does, and not the value followed by five dashes.
		const lines = linesToDraw({ raw: [15.81, null, null, null, null, null], display: '15.81' });
		expect(textOf(lines)).toBe('15,81');
	});

	it('shows the same number of lines for a list whether or not a value is in bold', () => {
		// Two teams with one run each. For the second, the run is also the
		// team's best, so the official page puts it in bold. Both must take
		// one line: the bold mark must not change how the list is read.
		const plain = linesToDraw({ raw: [15.81, null, null], display: '15.81' });
		const bold = linesToDraw({ raw: [23.03, null, null], display: '<b>23.03</b>' });
		expect(plain.length).toBe(1);
		expect(bold.length).toBe(1);
	});

	it('works without a display value at all', () => {
		expect(textOf(linesToDraw({ raw: 'SPOILERS' }))).toBe('SPOILERS');
	});

	it('shows a dash when the HTML holds no text', () => {
		expect(textOf(linesToDraw({ raw: null, display: '<b></b>' }))).toBe('–');
	});
});

describe('isRightAligned (whether a column lines up on the right, like numbers do)', () => {
	it('is true for a column with numbers, even if some cells are empty or text', () => {
		expect(isRightAligned([12.5, null, 'DNF'])).toBe(true);
	});

	it('is false for a column of text', () => {
		expect(isRightAligned(['SP', 'RS', null])).toBe(false);
	});

	it('is true for a column with nothing in it, so it matches its numeric neighbours', () => {
		// For example "Penalizações" when no team was penalised: every cell is a dash.
		expect(isRightAligned([null, null, ''])).toBe(true);
	});
});
