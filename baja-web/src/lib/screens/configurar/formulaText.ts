/**
 * What the formula's box needs to know about its text while somebody types:
 * where the marks go, which bracket closes which, and which name is being
 * written. Whether a formula is right is the server's to say.
 */
import type { Problem } from './configApi.ts';

export type Mark = Problem['marks'][number];

/**
 * The marks of an older text, in the present one: they stay on the same
 * letters, and one whose letters were touched goes away. So nothing blinks
 * between a letter and the next answer.
 */
export function moveMarks(marks: Mark[], before: string, now: string): Mark[] {
	if (before === now) return marks;
	const most = Math.min(before.length, now.length);
	let start = 0;
	while (start < most && before[start] === now[start]) start++;
	let end = 0;
	while (end < most - start && before[before.length - 1 - end] === now[now.length - 1 - end]) end++;
	return marks.flatMap((mark) => {
		// "Something is missing at the end": the end is what changed.
		if (mark.length === 0) return [];
		if (mark.start + mark.length <= start) return [mark];
		return mark.start >= before.length - end ? [{ ...mark, start: mark.start + now.length - before.length }] : [];
	});
}

/** For each letter, the quote it is inside of; '' outside. The quotes themselves count as inside. */
function quotesOf(formula: string): string[] {
	const inside: string[] = [];
	let open = '';
	for (let at = 0; at < formula.length; at++) {
		const letter = formula[at];
		if (open === '' && (letter === "'" || letter === '"')) inside.push((open = letter));
		else {
			inside.push(open);
			if (open !== '' && letter === '\\' && at + 1 < formula.length) inside.push((at++, open));
			else if (letter === open) open = '';
		}
	}
	return inside;
}

const CLOSES: Record<string, string> = { ')': '(', ']': '[' };

/** The bracket next to the cursor and its pair; null when there is none, or it has no pair. The one before the cursor first. */
export function bracketsAt(formula: string, cursor: number): [number, number] | null {
	const inside = quotesOf(formula);
	const open: number[] = [];
	const pairs: [number, number][] = [];
	for (let at = 0; at < formula.length; at++) {
		if (inside[at] !== '') continue;
		if ('(['.includes(formula[at])) open.push(at);
		else if (formula[at] in CLOSES && open.length > 0 && formula[open.at(-1)!] === CLOSES[formula[at]]) pairs.push([open.pop()!, at]);
	}
	const at = (place: number) => pairs.find((pair) => pair.includes(place)) ?? null;
	return at(cursor - 1) ?? at(cursor);
}

/** The name being written at the cursor: where its "$" is, what there is of it, and where it ends. */
export function nameAt(formula: string, cursor: number): { start: number; typed: string; end: number } | null {
	const found = /\$([\w\x80-\uffff]*)$/.exec(formula.slice(0, cursor));
	// In '...' a "$" is only a letter: 'R$'.
	if (found === null || quotesOf(formula)[found.index] === "'") return null;
	const rest = /^[\w\x80-\uffff]*/.exec(formula.slice(cursor))![0];
	return { start: found.index, typed: found[1], end: cursor + rest.length };
}

/** Those that begin with what was typed, and then those that have it anywhere. */
export function matching<Name extends { name: string }>(names: Name[], typed: string): Name[] {
	const wanted = typed.toLowerCase();
	const place = names.map((one) => one.name.toLowerCase().indexOf(wanted));
	return [...names.filter((_, index) => place[index] === 0), ...names.filter((_, index) => place[index] > 0)];
}

export interface Piece {
	text: string;
	mark: '' | 'error' | 'warning';
	isBracket: boolean;
	/** Where the list of names opens. */
	isAnchor: boolean;
}

/** The formula cut where something begins or ends. */
export function piecesOf(formula: string, marks: Mark[], kind: 'error' | 'warning', brackets: [number, number] | null, anchor: number | null): Piece[] {
	const cuts = new Set([0, formula.length, ...marks.flatMap(({ start, length }) => [start, start + length]), ...(brackets ?? []).flatMap((at) => [at, at + 1]), ...(anchor === null ? [] : [anchor])]);
	const places = [...cuts].filter((at) => at <= formula.length).toSorted((a, b) => a - b);
	return places.slice(0, -1).map((start, index) => ({
		text: formula.slice(start, places[index + 1]),
		mark: marks.some((mark) => mark.start <= start && start < mark.start + mark.length) ? kind : '',
		isBracket: brackets?.includes(start) ?? false,
		isAnchor: start === anchor
	}));
}
