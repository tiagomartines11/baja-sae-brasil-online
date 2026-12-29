/** What each column of the live race sorts by. */
import type { RaceCar } from '#lib/api/types.ts';
import type { SortValue } from '#lib/components/columnSort.ts';
import { cleanName } from './formatting';
import { carStatusLabel } from './labels';

export function raceSortValue(car: RaceCar, column: string): SortValue {
	switch (column) {
		case 'position':
			return car.position;
		case 'number':
			return car.number;
		case 'team':
			return cleanName(car.team);
		case 'laps':
			return car.laps;
		case 'last':
			return car.last_lap_ms;
		case 'best':
			return car.best_lap_ms;
		case 'status':
			// The word on the screen, and not the API's in English.
			return carStatusLabel(car.status).text;
		default:
			return null;
	}
}
