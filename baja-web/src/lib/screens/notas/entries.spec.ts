/*
 * The entries of a rolling prova, as its list shows them. An id is
 * "<place>-<time><content>": here "1-aaaaaa111111".
 */
import { expect, it } from 'vitest';
import { addedEntry, findEntry, newestFirst } from './entries.ts';
import type { ScoreEntry } from './scoreForm.ts';

const entry = (id: string, at: string | null = null, values: Record<string, string> = {}): ScoreEntry => ({ id, at, values });

it('the newest comes first, whatever the car; what has no time is the oldest', () => {
	const cars = [
		{ number: 1, entries: [entry('1-a', '2026-03-20 10:00:00'), entry('2-b', '2026-03-20 10:05:00')] },
		{ number: 2, entries: [entry('1-c', null), entry('2-d', '2026-03-20 10:03:00')] }
	];
	expect(newestFirst(cars).map((place) => place.entry.id)).toEqual(['2-b', '2-d', '1-a', '1-c']);
});

it('finds the entry a row shows, after others changed the list', () => {
	// The row shows the second of three. The same cases as in PHP (RollingEntriesTest).
	const seen = '2-bbbbbb222222';
	const [first, second, third] = ['1-aaaaaa111111', seen, '3-cccccc333333'].map((id) => entry(id));
	expect(findEntry(seen, [first, second, third])?.id).toBe(seen);
	expect(findEntry(seen, [entry('1-bbbbbb222222'), entry('2-cccccc333333')])?.id, 'the first was removed').toBe('1-bbbbbb222222');
	expect(findEntry(seen, [first, entry('2-bbbbbb999999'), third])?.id, 'it was corrected').toBe('2-bbbbbb999999');
	expect(findEntry(seen, [first, entry('2-cccccc333333')]), 'it was removed').toBeNull();
});

it('knows which entry a save has just added', () => {
	const entries = [entry('1-a', null, { PTS: '5', MOT: 'X' }), entry('2-b', null, { PTS: '5', MOT: 'X' }), entry('3-c', null, { PTS: '7' })];
	expect(addedEntry(entries, { PTS: '5.0', MOT: 'X' })?.id).toBe('2-b');
	expect(addedEntry(entries, { PTS: '7', MOT: '' })?.id).toBe('3-c');
});
