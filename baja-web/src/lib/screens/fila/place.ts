/**
 * Which queue, and which car, the address names:
 *
 *   /fila?evt=26BR&fila=2                 the queue, for everybody
 *   /fila/equipe?evt=26BR&fila=2&carro=7  for a team
 *   /fila/gerenciar?evt=26BR&fila=2       for who manages it
 *   /filas/configurar?evt=26BR            the settings of an event's queues
 */
export const QUEUES_PATH = '/filas';

export interface QueuePlace {
	evt: string;
	id: number;
}

const EVENT = /^[0-9A-Z]{4}$/;

export function eventIn(parameters: Pick<URLSearchParams, 'get'>): string | null {
	const evt = parameters.get('evt')?.toUpperCase() ?? '';
	return EVENT.test(evt) ? evt : null;
}

/** Null when the address does not name a queue. */
export function queueIn(parameters: Pick<URLSearchParams, 'get'>): QueuePlace | null {
	const evt = eventIn(parameters);
	const id = wholeNumber(parameters.get('fila'), 4);
	return evt === null || id === null ? null : { evt, id };
}

export function carIn(parameters: Pick<URLSearchParams, 'get'>): number | null {
	return wholeNumber(parameters.get('carro'), 6);
}

/** What a person typed or an address says, or null when it is not a number above zero. */
export function wholeNumber(text: string | null, digits: number): number | null {
	const trimmed = text?.trim() ?? '';
	return trimmed.length <= digits && /^[1-9][0-9]*$/.test(trimmed) ? Number(trimmed) : null;
}

export const publicAddress = ({ evt, id }: QueuePlace) => `/fila?evt=${evt}&fila=${id}`;
export const teamAddress = ({ evt, id }: QueuePlace, car: number) => `/fila/equipe?evt=${evt}&fila=${id}&carro=${car}`;
export const managerAddress = ({ evt, id }: QueuePlace) => `/fila/gerenciar?evt=${evt}&fila=${id}`;
export const settingsAddress = (evt: string) => `${QUEUES_PATH}/configurar?evt=${evt}`;
