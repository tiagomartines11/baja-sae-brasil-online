/** The cars a save would change, and what each column of their table sorts by. */
import { sortValueOf, type SortValue } from '#lib/components/columnSort.ts';
import type { ConfigChanges } from './configApi.ts';

/** `position`: only in a resultado. A prova has points and no positions. */
export type ChangedCar = ConfigChanges['provas'][number]['cars'][number] & Partial<Pick<ConfigChanges['resultados'][number]['cars'][number], 'position'>>;

/**
 * The value "O que muda" sorts by. A cell may list several ("Pontos",
 * "Tempo"...), and comparing one car's points with another's time would mean
 * nothing: so it is the one that changes in most cars, the first of them in
 * a tie. A car in which it stays the same counts as empty.
 */
export function mainValue(cars: ChangedCar[]): string | null {
	const times = new Map<string, number>();
	for (const { values } of cars) for (const { name } of values) times.set(name, (times.get(name) ?? 0) + 1);
	const most = Math.max(...times.values());
	return [...times].find(([, count]) => count === most)?.[0] ?? null;
}

/** Position and values sort by what they will be, which is what is being checked. */
export function changeSortValue(car: ChangedCar, column: string, main: string | null): SortValue {
	if (column === 'car') return car.car;
	if (column === 'position') return car.position?.after ?? null;
	return sortValueOf(car.values.find(({ name }) => name === main)?.after);
}
