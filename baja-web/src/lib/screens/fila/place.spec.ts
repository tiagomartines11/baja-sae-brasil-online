/*
 * Tests for place.ts: which queue an address names.
 *
 * These addresses are on printed signs and in messages, so people also type
 * them by hand. A wrong one must be recognised here, and never sent on.
 */
import { describe, expect, it } from 'vitest';
import { carIn, eventIn, managerAddress, publicAddress, queueIn, settingsAddress, teamAddress } from './place.ts';

const read = (text: string) => new URLSearchParams(text);

describe('queueIn', () => {
	it('reads the event and the queue', () => {
		expect(queueIn(read('evt=26BR&fila=2'))).toEqual({ evt: '26BR', id: 2 });
	});

	it('accepts small letters, as people type them', () => {
		expect(queueIn(read('evt=26br&fila=2'))).toEqual({ evt: '26BR', id: 2 });
	});

	it.each(['', 'evt=26BR', 'fila=2', 'evt=26BR&fila=0', 'evt=26BR&fila=-1', 'evt=26BR&fila=2x', 'evt=26BR&fila=12345', 'evt=26B&fila=2', 'evt=26BR%26x&fila=2'])(
		'finds no queue in "%s"',
		(text) => {
			expect(queueIn(read(text))).toBeNull();
		}
	);
});

describe('carIn and eventIn', () => {
	it('read what they need, or say it is missing', () => {
		expect(carIn(read('carro=7'))).toBe(7);
		expect(carIn(read('carro=sete'))).toBeNull();
		expect(eventIn(read('evt=26BR'))).toBe('26BR');
		expect(eventIn(read(''))).toBeNull();
	});
});

describe('the addresses', () => {
	it('are read back as the same place', () => {
		// Whoever follows a link must land on the queue it was made for.
		const place = { evt: '26BR', id: 2 };
		const parametersOf = (address: string) => read(address.split('?')[1]);
		expect(queueIn(parametersOf(publicAddress(place)))).toEqual(place);
		expect(queueIn(parametersOf(managerAddress(place)))).toEqual(place);
		expect(queueIn(parametersOf(teamAddress(place, 7)))).toEqual(place);
		expect(carIn(parametersOf(teamAddress(place, 7)))).toBe(7);
		expect(eventIn(parametersOf(settingsAddress('26BR')))).toBe('26BR');
	});
});
