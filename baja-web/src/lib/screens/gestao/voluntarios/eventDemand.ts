/** What a whole event needs, as one table: activities by what the lines ask for. */
import type { components } from '#lib/api/app-api.d.ts';

export type EventDemand = components['schemas']['EventDemand'];
export type Places = components['schemas']['EventPlaces'];

export interface EventTable {
	columns: { key: string; name: string }[];
	/** cells: one for each column, and last their sum. */
	rows: { id: number; name: string; cells: Places[] }[];
	total: Places[];
}

const NOBODY: Places = { needed: 0, filled: 0, or_above: 0 };

/** One line asks for one thing only, so these may be added up. */
export const sumOf = (all: Places[]): Places =>
	all.reduce((sum, one) => ({ needed: sum.needed + one.needed, filled: sum.filled === null || one.filled === null ? null : sum.filled + one.filled, or_above: sum.or_above + one.or_above }), NOBODY);

/**
 * A column for the committee and for each rank, also one that no line asks for:
 * that nobody asked for it is worth seeing. The last, for lines that ask for
 * nothing, is there only when there are some.
 *
 * @param day null: the whole event. The same columns and rows on every day, so
 *        that nothing moves from one to the other.
 *
 * The total is the server's own, and NOT the activities added up: a line with
 * two activities is in both rows, and is the same people.
 */
export function eventTable(data: EventDemand, day: string | null): EventTable {
	const columns = data.roles.filter(({ key, name }) => name !== null || (data.total[key]?.needed ?? 0) > 0).map(({ key, name }) => ({ key, name: name ?? 'Qualquer pessoa' }));
	const cells = (of: Record<string, Places> | undefined) => {
		const each = columns.map(({ key }) => of?.[key] ?? NOBODY);
		return [...each, sumOf(each)];
	};
	const part = ({ by_day, total }: Pick<EventDemand, 'by_day' | 'total'>) => cells(day === null ? total : by_day[day]);
	return { columns, rows: data.activities.map((activity) => ({ id: activity.id, name: activity.name, cells: part(activity) })), total: part(data) };
}

/** "faltam 2", "completo". Empty when nobody is needed, or when this reader may not know yet. */
export function missingLine({ needed, filled }: Places): string {
	if (needed === 0 || filled === null) return '';
	const missing = needed - filled;
	return missing <= 0 ? 'completo' : missing === 1 ? 'falta 1' : `faltam ${missing}`;
}
