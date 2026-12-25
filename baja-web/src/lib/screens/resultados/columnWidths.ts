/**
 * Decides how wide each column of a results table is.
 *
 * Widths are worked out from the text (the header and the longest value)
 * instead of being left to the browser, for two reasons:
 *   - every header and value fits without being cut;
 *   - widths stay the same while a live event refreshes, so nothing moves.
 * When the columns need more room than the screen has, the table scrolls
 * sideways (see ResultsTable.svelte).
 *
 * The numbers are approximate pixel sizes of the fonts used in the table.
 */
import { lineLength, type TextLine } from './displayText';

export const POSITION_COLUMN_WIDTH = 52;
export const PLATE_COLUMN_WIDTH = 66;

/** The least room the team name gets: less on a phone, to leave space for values. */
export function teamColumnMinWidth(availableWidth: number): number {
	return availableWidth < 600 ? 150 : 220;
}

const HEADER_CHARACTER_WIDTH = 7.5;
const VALUE_CHARACTER_WIDTH = 8.5;
const CELL_SIDE_PADDING = 24;
/** Room for the little triangle that shows a column is sorted. */
const SORT_ARROW_ROOM = 14;
const NARROWEST_COLUMN = 64;

/** The longest line, in characters, among the cells of one column. */
export function longestLineInColumn(cellsOfColumn: TextLine[][]): number {
	let longest = 0;
	for (const lines of cellsOfColumn) {
		for (const line of lines) longest = Math.max(longest, lineLength(line));
	}
	return longest;
}

/**
 * Width in pixels of a value column.
 * A numeric column gets one spare character, so a score growing by a digit
 * during a live event (99,5 to 100,25) still fits.
 */
export function valueColumnWidth(header: string, longestLine: number, isNumeric: boolean): number {
	const headerWidth = header.length * HEADER_CHARACTER_WIDTH + SORT_ARROW_ROOM;
	const valueWidth = (longestLine + (isNumeric ? 1 : 0)) * VALUE_CHARACTER_WIDTH;
	return Math.max(NARROWEST_COLUMN, Math.ceil(Math.max(headerWidth, valueWidth) + CELL_SIDE_PADDING));
}

/** Width the whole table needs for nothing to be cut. */
export function tableRequiredWidth(valueColumnWidths: number[], availableWidth: number): number {
	const valuesWidth = valueColumnWidths.reduce((total, width) => total + width, 0);
	return POSITION_COLUMN_WIDTH + PLATE_COLUMN_WIDTH + teamColumnMinWidth(availableWidth) + valuesWidth;
}

/** How far a table may stretch beyond the width its text needs. */
const MOST_STRETCH = 1.5;

export interface FittedColumns {
	/** True when the columns need more room than there is: the table scrolls sideways. */
	scrollsSideways: boolean;
	tableWidth: number;
	teamColumnWidth: number;
	valueColumnWidths: number[];
}

/**
 * Final widths for the room available.
 *
 * - Not enough room: every column keeps the width its text needs and the
 *   table scrolls sideways.
 * - Spare room: the team and value columns all grow by the same proportion,
 *   so the spare room is shared instead of opening one big gap. The table
 *   stops growing at 1.5 times what its text needs: on a very wide screen a
 *   table with three columns would otherwise put the team name and its
 *   points a metre apart.
 */
export function fitColumns(neededValueWidths: number[], availableWidth: number): FittedColumns {
	const fixedWidth = POSITION_COLUMN_WIDTH + PLATE_COLUMN_WIDTH;
	const neededTeamWidth = teamColumnMinWidth(availableWidth);
	const neededWidth = tableRequiredWidth(neededValueWidths, availableWidth);

	if (neededWidth > availableWidth) {
		return {
			scrollsSideways: true,
			tableWidth: neededWidth,
			teamColumnWidth: neededTeamWidth,
			valueColumnWidths: neededValueWidths
		};
	}

	const tableWidth = Math.floor(Math.min(availableWidth, neededWidth * MOST_STRETCH));
	const growth = (tableWidth - fixedWidth) / (neededWidth - fixedWidth);
	const valueColumnWidths = neededValueWidths.map((width) => Math.floor(width * growth));
	// The team column takes what is left, so the widths add up exactly.
	const teamColumnWidth = tableWidth - fixedWidth - valueColumnWidths.reduce((total, width) => total + width, 0);
	return { scrollsSideways: false, tableWidth, teamColumnWidth, valueColumnWidths };
}
