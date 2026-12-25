/*
 * Tests for teamResults.ts: picking one team's results out of a table.
 *
 * The example table is a prova where each team ran twice, so a team has two
 * rows. It has three value columns; "Pontos" is the one it is ranked by.
 *
 *   position  car  team    Tempo   Cones  Pontos
 *      1       5   Poli    31,56     0      35
 *      2       9   Sabiá   32,10     1      30
 *      3       5   Poli    33,00     2      28      (Poli's second run)
 */
import { describe, expect, it } from 'vitest';
import type { ResultTableAnswer, TableRow } from '#lib/api/types.ts';
import type { TextLine } from './displayText';
import { buildDisplayTable } from './tableModel';
import { teamCountInTable, teamIdentityInTable, teamRowsInTable } from './teamResults';

function row(position: number, carNumber: number, teamName: string, time: number, cones: number, points: number): TableRow {
	return {
		position,
		team: { number: carNumber, name: teamName, school: `Escola de ${teamName}`, state: 'SP', disqualified: false },
		cells: [{ raw: position }, { raw: carNumber }, { raw: teamName }, { raw: time }, { raw: cones }, { raw: points }]
	};
}

const answer: ResultTableAnswer = {
	event_id: '26BR',
	resultado_id: '26BR_MAN',
	name: 'Manobrabilidade',
	spoilers_active: false,
	ranking: { by: 'Pontos', order: 'desc' },
	columns: [
		{ header: 'Pos', kind: 'position', ranking: false },
		{ header: '#', kind: 'team_number', ranking: false },
		{ header: 'Equipe', kind: 'team', ranking: false },
		{ header: 'Tempo', kind: 'formula', ranking: false },
		{ header: 'Cones', kind: 'formula', ranking: false },
		{ header: 'Pontos', kind: 'formula', ranking: true }
	],
	rows: [row(1, 5, 'Poli', 31.56, 0, 35), row(2, 9, 'Sabiá', 32.1, 1, 30), row(3, 5, 'Poli', 33, 2, 28)]
};
const table = buildDisplayTable(answer);

/** The text of a cell, to keep the checks short. */
function textOf(lines: TextLine[]): string {
	return lines.map((line) => line.map((piece) => piece.text).join(' ')).join(' / ');
}

describe('teamRowsInTable', () => {
	it('finds every row of the team, in the table\'s order', () => {
		const rows = teamRowsInTable(table, 5);
		expect(rows.map((teamRow) => teamRow.positionText)).toEqual(['1º', '3º']);
	});

	it('puts the ranking column apart as the main value', () => {
		const [firstRun] = teamRowsInTable(table, 5);
		expect(firstRun.primary?.header).toBe('Pontos');
		expect(textOf(firstRun.primary!.lines)).toBe('35');
	});

	it('lists the other columns as details, with their names', () => {
		const [firstRun] = teamRowsInTable(table, 5);
		expect(firstRun.details.map((detail) => `${detail.header}: ${textOf(detail.lines)}`)).toEqual([
			'Tempo: 31,56',
			'Cones: 0'
		]);
	});

	it('carries the podium place, so 1st to 3rd can be coloured', () => {
		expect(teamRowsInTable(table, 9)[0].podiumPlace).toBe(2);
	});

	it('gives no rows for a team that is not in the table', () => {
		expect(teamRowsInTable(table, 77)).toEqual([]);
	});

	it('uses the first column as the main value when no column is marked as the ranking', () => {
		const withoutRanking = buildDisplayTable({
			...answer,
			columns: answer.columns.map((column) => ({ ...column, ranking: false }))
		});
		expect(teamRowsInTable(withoutRanking, 9)[0].primary?.header).toBe('Tempo');
	});
});

describe('teamIdentityInTable', () => {
	it('reads the team\'s name and school from its row', () => {
		expect(teamIdentityInTable(table, 9)).toEqual({ carNumber: 9, teamName: 'Sabiá', schoolName: 'Escola de Sabiá' });
	});

	it('is nothing for a team that is not in the table', () => {
		expect(teamIdentityInTable(table, 77)).toBeNull();
	});
});

describe('teamCountInTable', () => {
	it('counts a team with several rows once', () => {
		// Three rows, but only two teams (car 5 ran twice).
		expect(teamCountInTable(table)).toBe(2);
	});
});
