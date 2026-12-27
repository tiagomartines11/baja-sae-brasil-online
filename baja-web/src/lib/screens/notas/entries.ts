/**
 * The entries of a rolling prova, as the list of the last ones needs them.
 */
import type { ScoreEntry } from './scoreForm.ts';

export interface EntryPlace {
	car: number;
	entry: ScoreEntry;
}

interface CarWithEntries {
	number: number;
	entries: ScoreEntry[];
}

/** Every entry, the newest first. Those without a time are the oldest. */
export function newestFirst(cars: CarWithEntries[]): EntryPlace[] {
	const places = cars.flatMap(({ number, entries }) => entries.map((entry) => ({ car: number, entry })));
	// Within one car, the list itself is the order; the sort keeps what is equal as it came.
	return places.reverse().sort((one, other) => (other.entry.at ?? '').localeCompare(one.entry.at ?? ''));
}

/**
 * Finds an entry seen before in the car's list of now, as the server does
 * (Baja\Notas\RollingEntries::find). An id is "<place>-<time><content>", the
 * last two with 6 characters each: another place means an entry before it
 * was removed, another content that somebody corrected it. Null: it is gone.
 */
export function findEntry(seen: string, entries: ScoreEntry[]): ScoreEntry | null {
	const print = seen.split('-')[1];
	const alike = (length: number) => entries.find((entry) => entry.id.split('-')[1].startsWith(print.slice(0, length)));
	return entries.find((entry) => entry.id === seen) ?? alike(12) ?? alike(6) ?? null;
}

/** The entry a save has just added: the last one with its values. */
export function addedEntry(entries: ScoreEntry[], sent: Record<string, string | string[]>): ScoreEntry | undefined {
	const text = (value: string | string[] | undefined) => (Array.isArray(value) ? value.join(',') : (value ?? ''));
	const isSame = (one: string, other: string) => one === other || (one !== '' && other !== '' && Number(one) === Number(other));
	return entries.findLast((entry) => Object.keys({ ...entry.values, ...sent }).every((code) => isSame(text(entry.values[code]), text(sent[code]))));
}
