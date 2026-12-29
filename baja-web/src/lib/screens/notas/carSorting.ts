/** What each column of the list of cars sorts by. */
import { sortValueOf, type SortValue } from '#lib/components/columnSort.ts';
import { displayValue, type ScoreField } from './scoreForm.ts';

/** One line of the list. */
export interface CarRow {
	number: number;
	team: string;
	/** Field code to value: what is stored, or what this person saved and is still on its way. */
	values: Record<string, string>;
	/** Entries of a rolling prova. */
	entries: number;
	/** What "Situação" says. */
	statusText: string;
	/** Still on the screen, and no longer present. */
	isGone: boolean;
}

/** What the list calls a field's column. The prefix keeps a field with the code "team" apart from the teams. */
export const fieldColumn = (code: string) => `field:${code}`;

export function carSortValue(row: CarRow, column: string, fields: ScoreField[]): SortValue {
	if (column === 'car') return row.number;
	if (column === 'team') return row.team;
	if (column === 'status') return row.statusText;
	// None is drawn as "–", so it is empty.
	if (column === 'entries') return row.isGone ? row.statusText : row.entries || null;
	const field = fields.find((one) => fieldColumn(one.code) === column);
	// By what the cell shows: an option's name, and not its code.
	return field ? sortValueOf(displayValue(field, row.values[field.code])) : null;
}
