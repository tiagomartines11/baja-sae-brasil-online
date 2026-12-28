/*
 * Tests for formatting.ts.
 *
 * How to read a test file: `describe` names the thing being tested, each `it`
 * states one behaviour in plain words, and `expect(a).toBe(b)` fails the test
 * if a is not exactly b. Run them all with:  npm test
 */
import { describe, expect, it } from 'vitest';
import {
	cleanName,
	decodeHtmlEntities,
	formatCellValue,
	formatLapTime,
	formatPosition,
	formatRaceClock
} from './formatting';

describe('formatCellValue (the text shown in a table cell)', () => {
	it('writes numbers the Brazilian way, with a decimal comma', () => {
		expect(formatCellValue(816.24)).toBe('816,24');
	});

	it('hides the tiny rounding error that computers add to some decimals', () => {
		// 252.39999999999998 is how a computer stores 252.4. This exact value
		// appears in the API documentation's example.
		expect(formatCellValue(252.39999999999998)).toBe('252,4');
	});

	it('keeps whole numbers whole, including negative penalties', () => {
		expect(formatCellValue(-5)).toBe('-5');
		expect(formatCellValue(0)).toBe('0');
	});

	it('shows a dash for an empty cell', () => {
		expect(formatCellValue(null)).toBe('–');
		expect(formatCellValue('')).toBe('–');
	});

	it('shows text as it is, such as the word the API sends while spoilers are on', () => {
		expect(formatCellValue('SPOILERS')).toBe('SPOILERS');
	});

	it('puts each entry of a list on its own line', () => {
		// "\n" is the line-break character.
		expect(formatCellValue([12.5, 'DNF'])).toBe('12,5\nDNF');
	});
});

describe('cleanName (team and school names as typed by the organisers)', () => {
	it('removes spaces left at the ends', () => {
		// "Procobaja " with a trailing space is a real example from the API docs.
		expect(cleanName('Procobaja ')).toBe('Procobaja');
	});

	it('turns HTML entities into the characters they stand for', () => {
		expect(cleanName('Baja &amp; Cia')).toBe('Baja & Cia');
	});
});

describe('decodeHtmlEntities', () => {
	it('understands numbered entities, decimal and hexadecimal', () => {
		expect(decodeHtmlEntities('Caf&#233;')).toBe('Café');
		expect(decodeHtmlEntities('Caf&#xE9;')).toBe('Café');
	});

	it('leaves an entity it does not know untouched', () => {
		expect(decodeHtmlEntities('A &unknownthing; B')).toBe('A &unknownthing; B');
	});

	it('never produces a working HTML tag: the result is always used as plain text', () => {
		// The page inserts this text as text, never as HTML, so "<script>"
		// would be shown on screen as those eight characters and not run.
		expect(decodeHtmlEntities('&lt;script&gt;')).toBe('<script>');
	});
});

describe('formatPosition', () => {
	it('adds the ordinal indicator, as in "1º lugar"', () => {
		expect(formatPosition(1)).toBe('1º');
		expect(formatPosition(51)).toBe('51º');
	});

	it('shows a dash for a team that is not ranked', () => {
		expect(formatPosition(null)).toBe('–');
	});
});

describe('formatRaceClock', () => {
	it('shows hours, minutes and seconds with two digits each', () => {
		const oneHour47Minutes32Seconds = (1 * 3600 + 47 * 60 + 32) * 1000;
		expect(formatRaceClock(oneHour47Minutes32Seconds)).toBe('01:47:32');
	});

	it('starts at zero', () => {
		expect(formatRaceClock(0)).toBe('00:00:00');
	});
});

describe('formatLapTime', () => {
	it('shows minutes, seconds and thousandths', () => {
		expect(formatLapTime(112318)).toBe('1:52,318');
	});

	it('pads the seconds and the thousandths with zeros', () => {
		expect(formatLapTime(65007)).toBe('1:05,007');
	});

	it('shows a dash for a car that has no lap yet', () => {
		expect(formatLapTime(null)).toBe('–');
	});
});
