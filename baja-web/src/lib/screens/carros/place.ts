/**
 * The addresses of an event's cars (docs/equipes.md):
 *
 *   /gestao/carros?evt=26BR              the list
 *   /gestao/carros?evt=26BR&carro=12     one car ("novo" for one more)
 *   /gestao/carros?evt=26BR&ver=varios   adding many, from another event
 *
 * The old pages of the judge area lead here (juiz/admin_equipes.php).
 */
type Parameters = Pick<URLSearchParams, 'get'>;

/** Null when the address does not name an event. */
export function eventIn(parameters: Parameters): string | null {
	const event = parameters.get('evt')?.toUpperCase() ?? '';
	return /^[0-9A-Z]{4}$/.test(event) ? event : null;
}

/** The car's number, "new", or null for the list. */
export function carIn(parameters: Parameters): number | 'new' | null {
	const text = parameters.get('carro') ?? '';
	if (text === 'novo') return 'new';
	return /^(0|[1-9][0-9]{0,5})$/.test(text) ? Number(text) : null;
}

export const isAddingMany = (parameters: Parameters) => parameters.get('ver') === 'varios';

export const carsAddress = (event: string) => `/gestao/carros?evt=${event}`;
export const carAddress = (event: string, car: number | 'new') => `${carsAddress(event)}&carro=${car === 'new' ? 'novo' : car}`;
export const addManyAddress = (event: string) => `${carsAddress(event)}&ver=varios`;
