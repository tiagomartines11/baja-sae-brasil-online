/**
 * Reads the HTML the official results page shows in a cell and turns it into
 * plain pieces of text with a few possible marks.
 *
 * Why not simply insert the HTML? Because part of it is typed by organisers.
 * Inserting it would let anything in there (a script, a link, an image) act
 * inside a visitor's browser. Here the HTML is only READ. We keep:
 *
 *   <s> <strike> <del>            struck through (a score that no longer counts)
 *   <b> <strong>, font-weight     strong (the score that counts)
 *   <span style="color:red">      a tone: red, orange or green (APROVADO, NOK...)
 *   <img class='cone'> / 'gate'   a small cone or gate icon (penalties)
 *   <br>                          a new line
 *
 * Every other tag and attribute is dropped. The result is drawn as text by
 * CellValue.svelte, with our own colours and our own icons.
 *
 * Example: "<b>0</b><br /> <s>13.87</s>" becomes two lines:
 *   line 1: "0"      strong
 *   line 2: "13,87"  struck through
 */
import { decodeHtmlEntities, EMPTY_CELL } from './formatting';

/** A colour with a meaning. The page chooses the actual colours (theme tokens). */
export type Tone = 'ok' | 'warn' | 'danger';
export type IconKind = 'cone' | 'gate';

export interface TextPiece {
	/** The text. Empty for an icon piece. */
	text: string;
	/** Shown struck through: a value that no longer counts. */
	isStruck: boolean;
	/** Shown heavier: the value that counts. */
	isStrong: boolean;
	tone: Tone | null;
	/** Set when this piece is an icon instead of text. */
	icon: IconKind | null;
	/** True when a space separated this piece from the one before it. */
	hasSpaceBefore: boolean;
}

/** The pieces of one line of a cell. */
export type TextLine = TextPiece[];

/** The marks one open tag adds to the text inside it. */
interface OpenTag {
	name: string;
	isStruck: boolean;
	isStrong: boolean;
	tone: Tone | null;
	hidesContent: boolean;
}

const STRIKE_TAGS = new Set(['s', 'strike', 'del']);
const STRONG_TAGS = new Set(['b', 'strong']);
/** Tags whose content is not text for people and must not be shown. */
const HIDDEN_CONTENT_TAGS = new Set(['script', 'style']);

/** The colour names the organisers' formulas use, and what they mean here. */
const TONE_BY_COLOUR: Record<string, Tone> = { green: 'ok', orange: 'warn', red: 'danger' };

/** Matches one tag, such as <b>, </s> or <br />, capturing "/" and the name. */
const TAG_PATTERN = /<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9]*)[^>]*>/g;

export function parseDisplayHtml(html: string): TextLine[] {
	const lines: TextLine[] = [[]];
	const openTags: OpenTag[] = [];
	/** True when whitespace was seen since the last piece of the current line. */
	let spaceIsPending = false;

	function addPiece(text: string, icon: IconKind | null) {
		const currentLine = lines[lines.length - 1];
		currentLine.push({
			text,
			icon,
			isStruck: openTags.some((tag) => tag.isStruck),
			isStrong: openTags.some((tag) => tag.isStrong),
			// The innermost tag that sets a tone wins.
			tone: openTags.findLast((tag) => tag.tone !== null)?.tone ?? null,
			hasSpaceBefore: spaceIsPending && currentLine.length > 0
		});
		spaceIsPending = false;
	}

	function addText(rawText: string) {
		if (rawText === '' || openTags.some((tag) => tag.hidesContent)) return;
		const decoded = decodeHtmlEntities(rawText).replace(/\s+/g, ' ');
		if (decoded.startsWith(' ')) spaceIsPending = true;
		const text = writeDecimalsWithComma(decoded.trim());
		if (text !== '') addPiece(text, null);
		if (decoded.endsWith(' ')) spaceIsPending = true;
	}

	let readUpTo = 0;
	for (const tag of html.matchAll(TAG_PATTERN)) {
		addText(html.slice(readUpTo, tag.index));
		readUpTo = tag.index + tag[0].length;

		const wholeTag = tag[0];
		const isClosing = tag[1] === '/';
		const tagName = tag[2].toLowerCase();

		if (tagName === 'br') {
			lines.push([]);
			spaceIsPending = false;
		} else if (tagName.startsWith('img')) {
			// "startsWith" because some stored formulas have the typo <imgclass='gate'>.
			const icon = iconNamedIn(wholeTag);
			if (icon) addPiece('', icon);
		} else if (isClosing) {
			// Close the most recently opened tag of that name, if there is one.
			const openIndex = openTags.findLastIndex((open) => open.name === tagName);
			if (openIndex !== -1) openTags.splice(openIndex, 1);
		} else {
			openTags.push({
				name: tagName,
				isStruck: STRIKE_TAGS.has(tagName),
				isStrong: STRONG_TAGS.has(tagName) || /font-weight\s*:\s*bold/i.test(wholeTag),
				tone: toneNamedIn(wholeTag),
				hidesContent: HIDDEN_CONTENT_TAGS.has(tagName)
			});
		}
	}
	addText(html.slice(readUpTo));

	// A line with nothing in it (for example the "&nbsp;" after "DNF<br />") is left out.
	return lines.filter((line) => line.length > 0);
}

/** The icon an <img> tag asks for, recognised only by the two known class names. */
function iconNamedIn(imgTag: string): IconKind | null {
	const className = /class\s*=\s*['"]?\s*(cone|gate)\b/i.exec(imgTag)?.[1];
	return className ? (className.toLowerCase() as IconKind) : null;
}

/** The tone a tag's "color:" style asks for, if it is one of the known colour names. */
function toneNamedIn(tag: string): Tone | null {
	// (?<![-\w]) keeps "background-color:" from being read as "color:".
	const colourName = /(?<![-\w])color\s*:\s*([a-z]+)/i.exec(tag)?.[1];
	return colourName ? (TONE_BY_COLOUR[colourName.toLowerCase()] ?? null) : null;
}

/** "13.87" becomes "13,87" and "53.9%" becomes "53,9%"; other dots are left alone. */
function writeDecimalsWithComma(text: string): string {
	return text.replace(/(\d)\.(\d)/g, '$1,$2');
}

/**
 * Whether a cell singles out one of several values.
 *
 * The organisers mark a value as bold in two different situations:
 *   - one value among several, such as the best of three attempts. That is
 *     a highlight, and the page draws it in colour;
 *   - the whole cell, such as every total of a "Total" column. That is only
 *     emphasis: colouring a whole column would highlight nothing.
 * So a cell has a highlight when some of its text is strong and some is not.
 */
export function singlesOutAValue(lines: TextLine[]): boolean {
	// A dash stands for "no value" (a run not made): it is not a value the
	// strong one could be singled out from.
	const textPieces = lines.flat().filter((piece) => piece.icon === null && piece.text !== EMPTY_CELL);
	return textPieces.some((piece) => piece.isStrong) && textPieces.some((piece) => !piece.isStrong);
}

/** A single unmarked line, for values that carry no HTML. */
export function plainLine(text: string): TextLine[] {
	return [[{ text, isStruck: false, isStrong: false, tone: null, icon: null, hasSpaceBefore: false }]];
}

/** How many characters wide a line is, counting an icon as two. Used to size columns. */
export function lineLength(line: TextLine): number {
	return line.reduce(
		(total, piece) => total + (piece.icon ? 2 : piece.text.length) + (piece.hasSpaceBefore ? 1 : 0),
		0
	);
}
