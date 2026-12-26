/**
 * Prepares an API results table for drawing.
 *
 * The API describes a table generically (any number of columns of a few
 * kinds). The page always draws position, car number and team the same way,
 * so this file separates those from the remaining "value" columns.
 */
import type { RawCellValue, ResultTableAnswer, TableCell, TeamInTable } from '#lib/api/types.ts';
import { parseDisplayHtml, plainLine, type TextLine } from './displayText';
import { cleanName, EMPTY_CELL, formatCellValue, formatPosition } from './formatting';
import { linesForRow } from './runLines';
import type { SortableRow, SortValue } from './sorting';

export interface ValueColumn {
	/** Position of this column in the API's `columns` and `cells` lists. */
	indexInApi: number;
	header: string;
	/** True for the column the table is ranked by: it is emphasised and stays visible on phones. */
	isRanking: boolean;
	/** Numbers are right-aligned so their digits line up. */
	isNumeric: boolean;
}

export interface DisplayRow extends SortableRow {
	positionText: string;
	/** 1, 2 or 3 for the podium places, which are drawn in gold, silver and bronze. */
	podiumPlace: 1 | 2 | 3 | null;
	schoolName: string;
	isDisqualified: boolean;
	/** What to draw per value column, in the same order as `valueColumns`. */
	valueLines: TextLine[][];
}

export interface DisplayTable {
	valueColumns: ValueColumn[];
	/** Rows by key. */
	rowsByKey: Map<string, DisplayRow>;
	/** Row keys in the API's order, which is the official ranking. */
	rankingOrder: string[];
}

/** Kinds of column the page draws itself, in its fixed leading cells. */
const BUILT_IN_KINDS = new Set(['position', 'team_number', 'team']);

export function buildDisplayTable(table: ResultTableAnswer): DisplayTable {
	const valueColumns: ValueColumn[] = table.columns
		.map((column, indexInApi) => ({ column, indexInApi }))
		.filter(({ column }) => !BUILT_IN_KINDS.has(column.kind))
		.map(({ column, indexInApi }) => ({
			indexInApi,
			header: cleanName(column.header ?? ''),
			isRanking: column.ranking,
			isNumeric: isRightAligned(table.rows.map((row) => row.cells[indexInApi]?.raw ?? null))
		}));

	const rowsByKey = new Map<string, DisplayRow>();
	const rankingOrder: string[] = [];
	// A prova with several runs gives a team several rows, so the car number
	// alone is not unique: count how many times each has appeared.
	const timesSeen = new Map<number, number>();

	for (const row of table.rows) {
		const occurrence = (timesSeen.get(row.team.number) ?? 0) + 1;
		timesSeen.set(row.team.number, occurrence);
		const key = `${row.team.number}#${occurrence}`;
		const valueCells = valueColumns.map((column) => row.cells[column.indexInApi] ?? { raw: null });

		rowsByKey.set(key, {
			key,
			positionText: formatPosition(row.position),
			podiumPlace: row.position === 1 || row.position === 2 || row.position === 3 ? row.position : null,
			...describeTeam(row.team),
			valueLines: linesForRow(valueCells),
			sortValues: valueCells.map((cell) => valueToSortBy(cell.raw))
		});
		rankingOrder.push(key);
	}

	return { valueColumns, rowsByKey, rankingOrder };
}

/**
 * Whether a column is right-aligned, as columns of numbers are.
 * A column with at least one number is. So is a column with nothing in it
 * (only dashes), so that it lines up with the number columns around it
 * instead of being the odd one out.
 */
export function isRightAligned(rawValuesOfColumn: RawCellValue[]): boolean {
	const hasNumber = rawValuesOfColumn.some((raw) => typeof raw === 'number');
	const isEmpty = rawValuesOfColumn.every((raw) => raw === null || raw === '');
	return hasNumber || isEmpty;
}

/**
 * What to draw in a cell, taken by itself. (A row's cells are drawn through
 * linesForRow in runLines.ts, which also lines up the runs of list columns.)
 *
 * The official page's text is read (and not the raw value) in two cases:
 *  - it carries HTML: a struck-through or bold part, or several lines;
 *  - the cell is a list (one value per run, sent raw as an array). The
 *    official text leaves out the runs with no value; the raw list keeps
 *    them as empty entries. Reading the text every time means every list
 *    cell shows only the runs made, whether or not it happens to have HTML.
 *
 * Otherwise the raw value is formatted, which also rounds numbers to two
 * decimals.
 */
export function linesToDraw(cell: TableCell): TextLine[] {
	const isList = Array.isArray(cell.raw);
	if (typeof cell.display === 'string' && (cell.display.includes('<') || isList)) {
		const lines = parseDisplayHtml(cell.display);
		return lines.length > 0 ? lines : plainLine(EMPTY_CELL);
	}
	const texts = formatCellValue(cell.raw).split('\n');
	// A list with no value in any entry (a team that did not run) is one
	// dash, not one dash per entry.
	if (texts.every((text) => text === EMPTY_CELL)) return plainLine(EMPTY_CELL);
	return texts.flatMap((text) => plainLine(text));
}

/** A list cell sorts by its first entry; everything else by itself. */
function valueToSortBy(raw: RawCellValue): SortValue {
	const single = Array.isArray(raw) ? (raw[0] ?? null) : raw;
	if (Array.isArray(single) || single === '') return null;
	return typeof single === 'string' ? cleanName(single) : single;
}

function describeTeam(team: TeamInTable) {
	return {
		carNumber: team.number,
		teamName: cleanName(team.name),
		schoolName: cleanName(team.school),
		isDisqualified: team.disqualified
	};
}
