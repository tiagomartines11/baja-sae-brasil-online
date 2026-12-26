/**
 * Picks one team's results out of a results table, for the team page.
 *
 * The team page shows a line per prova: the team's position, the value the
 * prova is ranked by (usually the points), and every other column as a small
 * "name: value" detail.
 */
import type { TextLine } from './displayText';
import type { DisplayTable } from './tableModel';

/** One column's value for the team: the column's name and what to draw. */
export interface TeamValue {
	header: string;
	lines: TextLine[];
}

/** One row the team has in a table. A prova with several runs gives several. */
export interface TeamResultRow {
	positionText: string;
	podiumPlace: 1 | 2 | 3 | null;
	/** The value the table is ranked by. Null for a table with no value columns. */
	primary: TeamValue | null;
	/** Every other column. */
	details: TeamValue[];
}

export interface TeamIdentity {
	carNumber: number;
	teamName: string;
	schoolName: string;
}

/** Every row the team has in a table, in the table's order. Empty if it has none. */
export function teamRowsInTable(table: DisplayTable, carNumber: number): TeamResultRow[] {
	// The value shown big: the ranking column, or the first one if none is marked.
	const rankingIndex = table.valueColumns.findIndex((column) => column.isRanking);
	const primaryIndex = rankingIndex === -1 ? 0 : rankingIndex;

	return table.rankingOrder
		.map((key) => table.rowsByKey.get(key))
		.filter((row) => row !== undefined && row.carNumber === carNumber)
		.map((row) => {
			const values: TeamValue[] = table.valueColumns.map((column, columnIndex) => ({
				header: column.header,
				lines: row!.valueLines[columnIndex]
			}));
			return {
				positionText: row!.positionText,
				podiumPlace: row!.podiumPlace,
				primary: values[primaryIndex] ?? null,
				details: values.filter((_, columnIndex) => columnIndex !== primaryIndex)
			};
		});
}

/** The team's name and school as a table has them, or null if the team is not in it. */
export function teamIdentityInTable(table: DisplayTable, carNumber: number): TeamIdentity | null {
	for (const row of table.rowsByKey.values()) {
		if (row.carNumber === carNumber) {
			return { carNumber, teamName: row.teamName, schoolName: row.schoolName };
		}
	}
	return null;
}

/** How many different teams a table has (a team with several rows counts once). */
export function teamCountInTable(table: DisplayTable): number {
	return new Set([...table.rowsByKey.values()].map((row) => row.carNumber)).size;
}
