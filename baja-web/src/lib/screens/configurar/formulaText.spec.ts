/*
 * The box where a formula is written (FormulaInput.svelte) marks what is
 * wrong, shows which bracket closes which, and offers names after a "$".
 * These tests are about the text only: they say where, never whether a
 * formula is right.
 *
 * To read them more easily, places are turned back into the letters there.
 */
import { describe, expect, it } from 'vitest';
import { bracketsAt, matching, moveMarks, nameAt, piecesOf } from './formulaText.ts';

const marked = (formula: string, marks: { start: number; length: number }[]) => marks.map(({ start, length }) => formula.slice(start, start + length));
/** Every place where a word is written. */
const all = (formula: string, word: string) => [...formula.matchAll(new RegExp(word.replace('$', '\\$'), 'g'))].map(({ index }) => ({ start: index, length: word.length }));

describe('the marks, while somebody types and the next answer is on its way', () => {
	const before = '$VELL + 1 / $VELL';
	const marks = all(before, '$VELL');

	it.each([
		['typing at the end', '$VELL + 1 / $VELL + 2', ['$VELL', '$VELL']],
		['typing between them', '$VELL + 100 / $VELL', ['$VELL', '$VELL']],
		['typing before both', '2 * $VELL + 1 / $VELL', ['$VELL', '$VELL']],
		['correcting the first', '$VEL + 1 / $VELL', ['$VELL']],
		['erasing everything', '', []]
	])('%s', (_what, now, expected) => {
		expect(marked(now, moveMarks(marks, before, now))).toEqual(expected);
	});

	it('"something is missing at the end" is over with the next letter', () => {
		expect(moveMarks([{ start: 4, length: 0 }], '1 + ', '1 + 2')).toEqual([]);
	});
});

describe('the bracket next to the cursor and its pair', () => {
	// The cursor is where the "|" is.
	const pair = (written: string) => bracketsAt(written.replace('|', ''), written.indexOf('|'));

	it.each([
		['after the first one', '(|1 + (2))', [0, 8]],
		['before the last one', '(1 + (2)|)', [5, 7]],
		['after the last one', '(1 + (2))|', [0, 8]],
		['a list', 'MAX([|1, 2])', [4, 9]],
		['nowhere near one', '(1 +| (2))', null],
		['never closed', '(|1 + (2)', null],
		['one inside quotes is only a letter', "(|')' . 1)", [0, 8]],
		['the cursor in a text', "'(|)'", null]
	])('%s', (_what, written, expected) => {
		expect(pair(written)).toEqual(expected);
	});
});

describe('the name being written', () => {
	const at = (written: string) => nameAt(written.replace('|', ''), written.indexOf('|'));

	it.each([
		['just the "$"', '1 + $|', { start: 4, typed: '', end: 5 }],
		['the first letters', '1 + $VE| * 2', { start: 4, typed: 'VE', end: 7 }],
		['in the middle of one: all of it is changed', '1 + $VE|Lmin', { start: 4, typed: 'VE', end: 11 }],
		['with an accent', '$Segurança|', { start: 0, typed: 'Segurança', end: 10 }],
		['no "$" before it', 'MENOR|', null],
		['money, in a text', "'R$|'", null],
		['but "..." does read names', '"tempo $T|"', { start: 7, typed: 'T', end: 9 }]
	])('%s', (_what, written, expected) => {
		expect(at(written)).toEqual(expected);
	});
});

it('the list: first the names that begin with what was typed, then those that have it', () => {
	const names = ['ACE', 'VEL', 'ACEmin', 'MELHOR_ACE'].map((name) => ({ name }));

	expect(matching(names, 'ace').map(({ name }) => name)).toEqual(['ACE', 'ACEmin', 'MELHOR_ACE']);
	expect(matching(names, '')).toEqual(names);
	expect(matching(names, 'X')).toEqual([]);
});

it('the painted copy has exactly the same letters, cut where something begins or ends', () => {
	const formula = '1 / ($A - $B)';
	const pieces = piecesOf(formula, [{ start: 4, length: 9 }], 'warning', [4, 12], 10);

	expect(pieces.map(({ text }) => text).join('')).toBe(formula);
	expect(pieces.filter(({ mark }) => mark === 'warning').map(({ text }) => text)).toEqual(['(', '$A - ', '$B', ')']);
	expect(pieces.filter(({ isBracket }) => isBracket).map(({ text }) => text)).toEqual(['(', ')']);
	expect(pieces.find(({ isAnchor }) => isAnchor)?.text).toBe('$B');
});
