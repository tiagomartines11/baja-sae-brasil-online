/*
 * Tests for columnWidths.ts: how wide the columns of a results table are.
 *
 * Widths are in pixels. The exact numbers come from the constants in
 * columnWidths.ts, so these tests check relations ("wider than", "at least")
 * more than exact values.
 */
import { describe, expect, it } from 'vitest';
import { parseDisplayHtml, plainLine } from './displayText';
import {
	fitColumns,
	longestLineInColumn,
	PLATE_COLUMN_WIDTH,
	POSITION_COLUMN_WIDTH,
	tableRequiredWidth,
	teamColumnMinWidth,
	valueColumnWidth
} from './columnWidths';

describe('longestLineInColumn', () => {
	it('finds the longest line among all cells, looking at each line of a cell', () => {
		const cells = [
			plainLine('35,81'), // 5 characters
			parseDisplayHtml("45.67 (3<img class='cone'>/1<img class='gate'>)<br />41.49") // first line: 15
		];
		expect(longestLineInColumn(cells)).toBe(15);
	});

	it('is zero for a column with no cells', () => {
		expect(longestLineInColumn([])).toBe(0);
	});
});

describe('valueColumnWidth', () => {
	const isNumeric = true;

	it('is wide enough for a long header even when the values are short', () => {
		const shortHeader = valueColumnWidth('Pts', 5, isNumeric);
		const longHeader = valueColumnWidth('Tempo Corrigido', 5, isNumeric);
		expect(longHeader).toBeGreaterThan(shortHeader);
	});

	it('is wide enough for long values even when the header is short', () => {
		expect(valueColumnWidth('T', 15, isNumeric)).toBeGreaterThan(valueColumnWidth('T', 5, isNumeric));
	});

	it('keeps one spare character in a numeric column, for a score that grows a digit', () => {
		expect(valueColumnWidth('T', 10, isNumeric)).toBeGreaterThan(valueColumnWidth('T', 10, !isNumeric));
	});

	it('never goes below a minimum, so tiny columns stay easy to tap', () => {
		expect(valueColumnWidth('', 1, isNumeric)).toBe(64);
	});
});

describe('tableRequiredWidth', () => {
	it('adds the fixed columns, the team column and every value column', () => {
		const desktopWidth = 1000;
		expect(tableRequiredWidth([100, 80], desktopWidth)).toBe(
			POSITION_COLUMN_WIDTH + PLATE_COLUMN_WIDTH + teamColumnMinWidth(desktopWidth) + 180
		);
	});

	it('asks for less team-name room on a phone than on a desktop', () => {
		expect(teamColumnMinWidth(390)).toBeLessThan(teamColumnMinWidth(1000));
	});
});

describe('fitColumns (final widths for the room there is)', () => {
	const neededValueWidths = [100, 100];
	const phoneWidth = 390;
	// What this table needs on a desktop: 52 + 66 + 220 (team) + 200 = 538.
	const neededOnDesktop = tableRequiredWidth(neededValueWidths, 1000);

	it('scrolls sideways, keeping the needed widths, when there is not enough room', () => {
		const fitted = fitColumns(neededValueWidths, phoneWidth);
		expect(fitted.scrollsSideways).toBe(true);
		expect(fitted.valueColumnWidths).toEqual([100, 100]);
		expect(fitted.tableWidth).toBeGreaterThan(phoneWidth);
	});

	it('fills the room exactly when there is a little to spare', () => {
		const fitted = fitColumns(neededValueWidths, 600);
		expect(fitted.scrollsSideways).toBe(false);
		expect(fitted.tableWidth).toBe(600);
	});

	it('shares spare room among team and value columns instead of giving it all to one', () => {
		const fitted = fitColumns(neededValueWidths, 600);
		expect(fitted.valueColumnWidths[0]).toBeGreaterThan(100);
		expect(fitted.teamColumnWidth).toBeGreaterThan(220);
	});

	it('always makes the column widths add up to the table width', () => {
		const fitted = fitColumns([97, 113, 71], 777);
		const sumOfColumns =
			POSITION_COLUMN_WIDTH +
			PLATE_COLUMN_WIDTH +
			fitted.teamColumnWidth +
			fitted.valueColumnWidths.reduce((total, width) => total + width, 0);
		expect(sumOfColumns).toBe(fitted.tableWidth);
	});

	it('stops growing at one and a half times the needed width on a very wide screen', () => {
		const fitted = fitColumns(neededValueWidths, 3000);
		expect(fitted.tableWidth).toBe(Math.floor(neededOnDesktop * 1.5));
	});
});
