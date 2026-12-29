/**
 * The marks of who came that are still only on this phone, and what becomes of
 * each one when the server answers. Only rules: nothing here stores or sends
 * (outbox.svelte.ts does).
 *
 * THREE THINGS IT MUST NEVER DO: lose a mark, write over somebody else's
 * without asking, or ask about a mark that is our own.
 *
 * `seen` is what the server had when the person decided. The server compares
 * it with what is there now. Changing one's mind before it is sent changes
 * `mark` and leaves `seen` as it was.
 *
 * `tried` is for a request that got no answer. The mark may have arrived or
 * not. If the server then says "there is another mark, and it is yours", and
 * we did try that one, it is the one that arrived: nobody has to choose.
 *
 * ONLY CODES. This is kept in the browser, so it has no name of anybody, not
 * even of who made the other mark.
 */
import type { components } from '#lib/api/app-api.d.ts';

export type Mark = components['schemas']['AttendanceMark'];
export type MarkResult = components['schemas']['AttendanceResult'];

/** Whose mark, where and when. */
export interface Place {
	round: number;
	day: string;
	person: number;
	activity: number;
}
export interface Pending extends Place {
	/** What they chose. Null: take the mark away. */
	mark: Mark | null;
	seen: Mark | null;
	tried: (Mark | null)[];
}

export const keyOf = ({ round, day, person, activity }: Place) => `${round} ${day} ${person} ${activity}`;
const without = (list: Pending[], place: Place) => list.filter((one) => keyOf(one) !== keyOf(place));
const findIn = (list: Pending[], place: Place) => list.find((one) => keyOf(one) === keyOf(place));
const place = ({ round, day, person, activity }: Place): Place => ({ round, day, person, activity });

/**
 * Somebody pressed a button.
 *
 * @param onServer what the server has, as far as we know
 */
export function decide(list: Pending[], where: Place, mark: Mark | null, onServer: Mark | null): Pending[] {
	const waiting = findIn(list, where);
	const { seen, tried } = waiting ?? { seen: onServer, tried: [] };
	// Back to what the server has, and nothing on the way there: there is nothing to send.
	if (mark === seen && tried.length === 0) return without(list, where);
	const changed = { ...place(where), mark, seen, tried };
	return waiting === undefined ? [...list, changed] : list.map((one) => (one === waiting ? changed : one));
}

/** About to be sent. Written down before, because the page may be closed before the answer. */
export function markAsTried(list: Pending[], sent: Pending[]): Pending[] {
	const keys = new Set(sent.map(keyOf));
	return list.map((one) => (keys.has(keyOf(one)) && !one.tried.includes(one.mark) ? { ...one, tried: [...one.tried, one.mark] } : one));
}

/** What the server said about one mark, and what is left to do. */
export type Outcome =
	/** Nothing, or something new to send. */
	| { list: Pending[]; kind: 'done' }
	/** Somebody else marked something else: the person chooses. */
	| { list: Pending[]; kind: 'choose' }
	/** It can never be saved. */
	| { list: Pending[]; kind: 'refused' };

/** @param sent the mark as it was when it was sent. They may have changed their mind since */
export function receive(list: Pending[], sent: Pending, result: MarkResult): Outcome {
	const now = findIn(list, sent);
	if (now === undefined) return { list, kind: 'done' };
	if (result.result === 'refused') return { list, kind: 'refused' };
	const ours = result.result === 'saved' || (result.is_mine && now.tried.includes(result.mark));
	if (!ours) return { list, kind: 'choose' };
	if (now.mark === result.mark) return { list: without(list, sent), kind: 'done' };
	// The server has our earlier one. The newer one is still to be sent.
	return { list: list.map((one) => (one === now ? { ...one, seen: result.mark, tried: [] } : one)), kind: 'done' };
}

/** They saw both and chose. @param theirs what the server has */
export function choose(list: Pending[], where: Place, mine: boolean, theirs: Mark | null): Pending[] {
	return mine ? list.map((one) => (keyOf(one) === keyOf(where) ? { ...one, seen: theirs, tried: [] } : one)) : without(list, where);
}

export const discard = without;

/** What goes in the next request: marks of one round and one day, and not more than the server takes. */
export function nextToSend(list: Pending[], isHeld: (one: Pending) => boolean, atMost = 100): Pending[] {
	const free = list.filter((one) => !isHeld(one));
	return free.filter(({ round, day }) => round === free[0].round && day === free[0].day).slice(0, atMost);
}

/** What was stored, or what is still good of it: the browser's storage may hold anything. */
export function parseStored(text: string | null): Pending[] {
	try {
		const list: unknown = JSON.parse(text ?? '[]');
		return Array.isArray(list) ? list.filter(isPending) : [];
	} catch {
		return [];
	}
}

const isMark = (value: unknown) => value === null || value === 'came' || value === 'part' || value === 'absent';
function isPending(value: unknown): value is Pending {
	const one = value as Pending | null;
	return typeof one === 'object' && one !== null && [one.round, one.person, one.activity].every(Number.isInteger) && /^\d{4}-\d\d-\d\d$/.test(String(one.day))
		&& isMark(one.mark) && isMark(one.seen) && Array.isArray(one.tried) && one.tried.every(isMark);
}
