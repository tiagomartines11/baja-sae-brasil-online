/**
 * Lines up the runs of a row.
 *
 * Some provas give each team several runs ("passes"), and a column can list
 * one value per run: a distance per run in one column, a time per run in the
 * next. The value of run 2 in one column must sit on the same line as the
 * value of run 2 in the other, or two different runs read as one:
 *
 *     Distância   Tempo            Distância   Tempo
 *     15,81       23,03    wrong   15,81       –        right: run 1 gave a
 *                                  –           23,03    distance, run 2 a time
 *
 * The API sends such a cell in two forms:
 *  - `raw`: a list with one entry per run, empty (null) where there is none.
 *    Its positions say which run each value belongs to.
 *  - `display`: the official page's text, which carries the marks (bold for
 *    the best run, struck through for a discarded one) but leaves the empty
 *    runs out, so its lines alone do not say which run they are.
 * This file puts the two together: marks from `display`, places from `raw`.
 */
import type { RawCellValue, TableCell } from '#lib/api/types.ts';
import { parseDisplayHtml, plainLine, type TextLine } from './displayText';
import { EMPTY_CELL, formatCellValue } from './formatting';
import { linesToDraw } from './tableModel';

function isEmpty(value: RawCellValue): boolean {
	return value === null || value === '';
}

/** How many runs to draw: up to the last one that has a value. 0 when there is none. */
function runsWithValues(runs: RawCellValue[]): number {
	return runs.findLastIndex((value) => !isEmpty(value)) + 1;
}

/**
 * What to draw in each cell of one row, in the same order as `cells`.
 *
 * Columns that list the same number of runs are lined up with each other:
 * all of them draw as many lines as the furthest run any of them reached,
 * with a dash where a run has no value. A row with no run at all keeps a
 * single dash per cell. Cells that are not lists are drawn as usual.
 */
export function linesForRow(cells: TableCell[]): TextLine[][] {
	// For each list length (6 runs, 3 runs...), the furthest run reached in this row.
	const runsToDrawByLength = new Map<number, number>();
	for (const cell of cells) {
		if (!Array.isArray(cell.raw)) continue;
		const soFar = runsToDrawByLength.get(cell.raw.length) ?? 0;
		runsToDrawByLength.set(cell.raw.length, Math.max(soFar, runsWithValues(cell.raw)));
	}

	return cells.map((cell) => {
		if (!Array.isArray(cell.raw)) return linesToDraw(cell);
		const runsToDraw = runsToDrawByLength.get(cell.raw.length) ?? 0;
		if (runsToDraw === 0) return linesToDraw(cell);
		return linesOfRuns(cell, cell.raw, runsToDraw) ?? linesToDraw(cell);
	});
}

/**
 * One line per run, for the first `runsToDraw` runs.
 * Gives null when the official text cannot be matched to the runs; the
 * caller then draws the official text as it is.
 */
function linesOfRuns(cell: TableCell, runs: RawCellValue[], runsToDraw: number): TextLine[] | null {
	// Without official text, each run's raw value is formatted.
	if (typeof cell.display !== 'string') {
		return runs.slice(0, runsToDraw).flatMap((value) => plainLine(formatCellValue(value)));
	}

	// The official text has one line per run that has a value, in order. If
	// the counts differ (a kind of cell this code does not know), give up
	// rather than risk putting a value on the wrong run.
	const officialLines = parseDisplayHtml(cell.display);
	const runsThatHaveValue = runs.filter((value) => !isEmpty(value)).length;
	if (officialLines.length !== runsThatHaveValue) return null;

	const lines: TextLine[] = [];
	let nextOfficialLine = 0;
	for (const value of runs.slice(0, runsToDraw)) {
		if (isEmpty(value)) lines.push(...plainLine(EMPTY_CELL));
		else lines.push(officialLines[nextOfficialLine++]);
	}
	return lines;
}
