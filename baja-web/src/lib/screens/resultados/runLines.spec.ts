/*
 * Tests for runLines.ts, which lines up the runs of a row.
 *
 * How to read a test file, if you have never seen one:
 *  - "describe" names the thing being tested and groups its tests.
 *  - "it" is one test: a sentence saying what should happen, then the code that checks it.
 *  - "expect(a).toEqual(b)" fails the test when a is not equal to b.
 * Run them all with:  npm test
 *
 * The examples are the "Tração" prova: each team has up to 6 runs; the
 * "Distância" column lists a distance per run and the "Tempo" column a time
 * per run. A cell is written here as the API sends it: `raw` is the list of
 * 6 values (null = no value for that run) and `display` is the official
 * page's text, which skips the empty runs.
 */
import { describe, expect, it } from 'vitest';
import type { TextLine } from './displayText';
import { linesForRow } from './runLines';

/** The text of each line of a cell, e.g. ['15,81', '–']. */
function textsOf(lines: TextLine[]): string[] {
	return lines.map((line) => line.map((piece) => piece.text).join(' '));
}

describe('linesForRow', () => {
	it('puts each value on the line of its own run, in both columns', () => {
		// Run 1 gave a distance and no time; run 2 gave a time and no distance.
		const [distance, time] = linesForRow([
			{ raw: [15.81, null, null, null, null, null], display: '15.81' },
			{ raw: [null, 23.03, null, null, null, null], display: '<b>23.03</b>' }
		]);
		// Two lines each (runs 1 and 2), with a dash where the run has no value.
		// Runs 3 to 6 were never made, so they take no room.
		expect(textsOf(distance)).toEqual(['15,81', '–']);
		expect(textsOf(time)).toEqual(['–', '23,03']);
	});

	it('keeps the marks of the official text (here, bold for the best run)', () => {
		const [, time] = linesForRow([
			{ raw: [15.81, null, null], display: '15.81' },
			{ raw: [null, 23.03, null], display: '<b>23.03</b>' }
		]);
		// time[1] is the second line; [0] is its first (and only) piece of text.
		expect(time[1][0].isStrong).toBe(true);
	});

	it('gives a column with no value as many dashes as the other column has runs', () => {
		// Two runs with a distance, none with a time.
		const [distance, time] = linesForRow([
			{ raw: [15.93, 22.6, null, null, null, null], display: '15.93<br /> <b>22.6</b>' },
			{ raw: [null, null, null, null, null, null], display: '' }
		]);
		expect(textsOf(distance)).toEqual(['15,93', '22,6']);
		expect(textsOf(time)).toEqual(['–', '–']);
	});

	it('keeps the place of a run skipped in the middle', () => {
		// Runs 1 and 3 have a distance; run 2 has none.
		const [distance] = linesForRow([{ raw: [8.49, null, 9.66], display: '8.49<br /> <b>9.66</b>' }]);
		expect(textsOf(distance)).toEqual(['8,49', '–', '9,66']);
	});

	it('shows a single dash per cell for a team that made no run at all', () => {
		const [distance, time] = linesForRow([
			{ raw: [null, null, null], display: '' },
			{ raw: [null, null, null], display: '' }
		]);
		expect(textsOf(distance)).toEqual(['–']);
		expect(textsOf(time)).toEqual(['–']);
	});

	it('leaves cells that are not lists as they are', () => {
		// "Pontos" is one number, not a list: one line, whatever the lists beside it have.
		const [distance, points] = linesForRow([
			{ raw: [15.93, 22.6, null], display: '15.93<br /> 22.6' },
			{ raw: 31.2, display: 31.2 }
		]);
		expect(textsOf(distance)).toEqual(['15,93', '22,6']);
		expect(textsOf(points)).toEqual(['31,2']);
	});

	it('does not line up lists of different lengths with each other', () => {
		// A column with 3 runs and another with 2 entries are different things
		// (say, runs and attempts): each keeps its own number of lines.
		const [threeRuns, twoEntries] = linesForRow([
			{ raw: [1, 2, 3], display: '1<br /> 2<br /> 3' },
			{ raw: [7, null], display: '7' }
		]);
		expect(textsOf(threeRuns)).toEqual(['1', '2', '3']);
		expect(textsOf(twoEntries)).toEqual(['7']);
	});

	it('draws the official text as it is when it cannot be matched to the runs', () => {
		// A discarded run is struck through on the official page and sent raw
		// as "no value" (null). The text then has 2 lines for only 1 raw value,
		// so we cannot tell which run each line is: show the official lines.
		const [distance] = linesForRow([{ raw: [10.5, null, null], display: '10.5<br /> <s>12</s>' }]);
		expect(textsOf(distance)).toEqual(['10,5', '12']);
	});

	it('formats the raw values when there is no official text', () => {
		const [distance] = linesForRow([{ raw: [null, 9.5, null] }]);
		expect(textsOf(distance)).toEqual(['–', '9,5']);
	});
});
