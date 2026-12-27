/**
 * Sorting a results table by a column the visitor chose.
 *
 * Sorting uses each cell's "raw" value (the value that counts), never the
 * text on screen, so "9" sorts before "10" and discarded scores are ignored.
 */

/** What the table is sorted by. "ranking" is the official order sent by the API. */
export type SortColumn = 'ranking' | 'carNumber' | 'teamName' | { valueColumn: number };

export interface SortChoice {
	column: SortColumn;
	direction: 'ascending' | 'descending';
}

export const OFFICIAL_ORDER: SortChoice = { column: 'ranking', direction: 'ascending' };

/** A cell's value reduced to something that can be compared. */
export type SortValue = number | string | null;

export interface SortableRow {
	key: string;
	carNumber: number;
	teamName: string;
	/** One value per value column. */
	sortValues: SortValue[];
}

const textOrder = new Intl.Collator('pt-BR', { sensitivity: 'base', numeric: true });

/**
 * Compares two values for an ascending sort.
 * Numbers come before texts (so "DNF" or "SPOILERS" gather after the scores).
 */
function compareValues(first: number | string, second: number | string): number {
	if (typeof first === 'number' && typeof second === 'number') return first - second;
	if (typeof first === 'number') return -1;
	if (typeof second === 'number') return 1;
	return textOrder.compare(first, second);
}

function valueOf(row: SortableRow, column: SortColumn): SortValue {
	if (column === 'carNumber') return row.carNumber;
	if (column === 'teamName') return row.teamName;
	if (column === 'ranking') return null;
	return row.sortValues[column.valueColumn] ?? null;
}

/**
 * Row keys in the order the visitor asked for.
 *
 * @param rankingOrder row keys in the official order; also used to break ties,
 *                     so rows with equal values stay in their official order
 * Rows with no value in the chosen column always go last, in both directions.
 */
export function sortRowKeys(
	rowsByKey: ReadonlyMap<string, SortableRow>,
	rankingOrder: readonly string[],
	choice: SortChoice
): string[] {
	if (choice.column === 'ranking') {
		return choice.direction === 'ascending' ? [...rankingOrder] : [...rankingOrder].reverse();
	}

	const directionSign = choice.direction === 'ascending' ? 1 : -1;
	const officialPlace = new Map(rankingOrder.map((key, index) => [key, index]));

	return [...rankingOrder].sort((firstKey, secondKey) => {
		const firstRow = rowsByKey.get(firstKey);
		const secondRow = rowsByKey.get(secondKey);
		const firstValue = firstRow ? valueOf(firstRow, choice.column) : null;
		const secondValue = secondRow ? valueOf(secondRow, choice.column) : null;

		if (firstValue !== null && secondValue !== null) {
			const difference = compareValues(firstValue, secondValue) * directionSign;
			if (difference !== 0) return difference;
		} else if (firstValue !== null) {
			return -1;
		} else if (secondValue !== null) {
			return 1;
		}
		return (officialPlace.get(firstKey) ?? 0) - (officialPlace.get(secondKey) ?? 0);
	});
}

/** True when two choices sort by the same column. */
export function isSameColumn(first: SortColumn, second: SortColumn): boolean {
	if (typeof first === 'object' && typeof second === 'object') {
		return first.valueColumn === second.valueColumn;
	}
	return first === second;
}

/**
 * The choice that results from pressing a column's header:
 * the same column again flips the direction; another column starts with the
 * biggest numbers first, or A to Z for text.
 */
export function choiceAfterPressing(
	current: SortChoice,
	pressed: SortColumn,
	pressedColumnIsNumeric: boolean
): SortChoice {
	if (pressed === 'ranking') return OFFICIAL_ORDER;
	if (isSameColumn(current.column, pressed)) {
		return {
			column: pressed,
			direction: current.direction === 'ascending' ? 'descending' : 'ascending'
		};
	}
	return { column: pressed, direction: pressedColumnIsNumeric ? 'descending' : 'ascending' };
}
