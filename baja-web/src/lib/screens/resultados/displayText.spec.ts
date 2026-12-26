/*
 * Tests for displayText.ts, which reads the HTML of a results cell safely.
 *
 * The HTML examples marked "from the PHP code" are the ones written in the
 * comments of baja-php/src/Baja/Results (Cell.php, RawValue.php, Numbers.php).
 *
 * A "piece" is a bit of text with two yes/no marks:
 *   isStruck  draw it struck through (a score that no longer counts)
 *   isStrong  draw it heavier (the score that counts)
 */
import { describe, expect, it } from 'vitest';
import {
	lineLength,
	parseDisplayHtml,
	singlesOutAValue,
	type IconKind,
	type TextPiece,
	type Tone
} from './displayText';

/**
 * Shorthand to write an expected piece. Only the marks that are "on" need to
 * be given; everything else is off.
 */
function piece(
	text: string,
	marks: { struck?: boolean; strong?: boolean; tone?: Tone; spaceBefore?: boolean } = {}
): TextPiece {
	return {
		text,
		icon: null,
		isStruck: marks.struck ?? false,
		isStrong: marks.strong ?? false,
		tone: marks.tone ?? null,
		hasSpaceBefore: marks.spaceBefore ?? false
	};
}

/** Shorthand for an expected icon piece. */
function icon(kind: IconKind, marks: { spaceBefore?: boolean } = {}): TextPiece {
	return { ...piece('', marks), icon: kind };
}

describe('parseDisplayHtml', () => {
	it('marks text inside <b> as strong', () => {
		expect(parseDisplayHtml('<b>816.24</b>')).toEqual([[piece('816,24', { strong: true })]]);
	});

	it('marks text inside <s> as struck through', () => {
		expect(parseDisplayHtml('<s>12</s>')).toEqual([[piece('12', { struck: true })]]);
	});

	it('keeps a counted score and a discarded one on the same line (from the PHP code)', () => {
		expect(parseDisplayHtml('<b>0</b> <s>13.87</s>')).toEqual([
			[piece('0', { strong: true }), piece('13,87', { struck: true, spaceBefore: true })]
		]);
	});

	it('starts a new line at <br /> (from the PHP code)', () => {
		expect(parseDisplayHtml('<b>53.9%</b><br /> 14.37')).toEqual([
			[piece('53,9%', { strong: true })],
			[piece('14,37')]
		]);
	});

	it('leaves out a line that only holds a blank, such as the &nbsp; after DNF (from the PHP code)', () => {
		expect(parseDisplayHtml('DNF<br />&nbsp;')).toEqual([[piece('DNF')]]);
	});

	it('also understands the other spellings of the same marks', () => {
		// <strike> and <del> mean struck through; <strong> means strong.
		expect(parseDisplayHtml('<strike>1</strike> <del>2</del> <strong>3</strong>')).toEqual([
			[
				piece('1', { struck: true }),
				piece('2', { struck: true, spaceBefore: true }),
				piece('3', { strong: true, spaceBefore: true })
			]
		]);
	});

	it('writes decimals with a comma but leaves other dots alone', () => {
		expect(parseDisplayHtml('1:23.456')).toEqual([[piece('1:23,456')]]);
		expect(parseDisplayHtml('Obs. final')).toEqual([[piece('Obs. final')]]);
	});

	describe('icons of the dynamic events', () => {
		it('turns <img class=cone> and <img class=gate> into icon pieces', () => {
			// As stored in the formulas of the manoeuvrability event:
			// 45.67 with 3 cones hit and 1 gate missed.
			expect(parseDisplayHtml("45.67 (3<img class='cone'>/1<img class='gate'>)")).toEqual([
				[piece('45,67 (3'), icon('cone'), piece('/1'), icon('gate'), piece(')')]
			]);
		});

		it('understands the typo <imgclass=...> that some stored formulas have', () => {
			expect(parseDisplayHtml("2<imgclass='gate'>")).toEqual([[piece('2'), icon('gate')]]);
		});

		it('ignores any other image', () => {
			expect(parseDisplayHtml('7<img src="https://example.com/x.png">')).toEqual([[piece('7')]]);
		});
	});

	describe('status colours', () => {
		it('reads the three colour names the formulas use, and bold from the style', () => {
			expect(parseDisplayHtml("<span style='color:green; font-weight:bold'>APROVADO</span>")).toEqual([
				[piece('APROVADO', { tone: 'ok', strong: true })]
			]);
			expect(parseDisplayHtml('<span style="color:red;font-weight:bold;">NOK</span>')).toEqual([
				[piece('NOK', { tone: 'danger', strong: true })]
			]);
			expect(parseDisplayHtml("<span style='font-size: 10px; color:orange'>REPESCADO</span>")).toEqual([
				[piece('REPESCADO', { tone: 'warn' })]
			]);
		});

		it('stops applying the colour after the closing tag', () => {
			expect(parseDisplayHtml("<span style='color:red'>NOK</span> 12")).toEqual([
				[piece('NOK', { tone: 'danger' }), piece('12', { spaceBefore: true })]
			]);
		});

		it('ignores a colour it does not know, and background colours', () => {
			expect(parseDisplayHtml("<span style='color:#ff00ff'>x</span>")).toEqual([[piece('x')]]);
			expect(parseDisplayHtml("<span style='background-color:red'>x</span>")).toEqual([[piece('x')]]);
		});
	});

	it('remembers whether a space separated two pieces', () => {
		// "(2" and the icon touch; "a" and "b" are separated by a space.
		expect(parseDisplayHtml("(2<img class='cone'>)")[0].map((p) => p.hasSpaceBefore)).toEqual([false, false, false]);
		expect(parseDisplayHtml('<b>a</b> <b>b</b>')[0].map((p) => p.hasSpaceBefore)).toEqual([false, true]);
	});

	it('returns no lines for empty HTML', () => {
		expect(parseDisplayHtml('')).toEqual([]);
	});

	describe('never lets HTML through', () => {
		it('drops a tag it does not know and keeps the text inside it', () => {
			expect(parseDisplayHtml('<a href="https://example.com">12.5</a>')).toEqual([[piece('12,5')]]);
		});

		it('drops a script together with its content', () => {
			expect(parseDisplayHtml('7<script>alert(1)</script>')).toEqual([[piece('7')]]);
		});

		it('drops a tag whose attributes try to run code', () => {
			// Nothing of the tag survives: not the image, not the "onerror" code.
			expect(parseDisplayHtml('<img src=x onerror="alert(1)">9')).toEqual([[piece('9')]]);
		});

		it('gives back text only, even when entities spell out a tag', () => {
			// "&lt;b&gt;" is the text "<b>", not a tag: it must stay visible as
			// those three characters and must not make anything strong.
			expect(parseDisplayHtml('&lt;b&gt;5')).toEqual([[piece('<b>5')]]);
		});
	});
});

describe('lineLength (used to decide how wide a column must be)', () => {
	it('counts the characters, the spaces between pieces, and two per icon', () => {
		// "31,79 (2" is 8 characters, the cone counts 2, ")" is 1.
		const [line] = parseDisplayHtml("31.79 (2<img class='cone'>)");
		expect(lineLength(line)).toBe(11);
	});
});

describe('singlesOutAValue (whether a cell highlights one of several values)', () => {
	it('is true when one attempt of several is bold: the best one', () => {
		// Three corrected times, the best of them in bold.
		expect(singlesOutAValue(parseDisplayHtml('51.79<br /> <b>31.56</b><br /> 31.66'))).toBe(true);
	});

	it('is true when the value that counts is bold next to a discarded one', () => {
		expect(singlesOutAValue(parseDisplayHtml('<b>0</b> <s>13.87</s>'))).toBe(true);
	});

	it('is false when the whole cell is bold, as in a Total column', () => {
		expect(singlesOutAValue(parseDisplayHtml('<b>816.24</b>'))).toBe(false);
	});

	it('is false when nothing is bold', () => {
		expect(singlesOutAValue(parseDisplayHtml('35.81<br /> 35.85'))).toBe(false);
	});

	it('does not count icons as values', () => {
		// The only text is bold; the cone icon beside it is not a second value.
		expect(singlesOutAValue(parseDisplayHtml("<b>31.79</b><img class='cone'>"))).toBe(false);
	});

	it('is false for one strong value beside dashes: a dash is not another value', () => {
		// A team with a time on run 2 only. The cell shows a dash for run 1
		// and the time in bold. There is no second value to compare it with,
		// so it is not coloured as "the best of several".
		const dash = parseDisplayHtml('–');
		const boldTime = parseDisplayHtml('<b>23.03</b>');
		expect(singlesOutAValue([...dash, ...boldTime])).toBe(false);
	});
});
