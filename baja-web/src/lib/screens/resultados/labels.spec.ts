/* Tests for labels.ts: the Portuguese words and flag colours for API values. */
import { describe, expect, it } from 'vitest';
import { carStatusLabel, raceStateLabel } from './labels';

describe('carStatusLabel', () => {
	it('shows a car on track with the green flag', () => {
		expect(carStatusLabel('running')).toEqual({ kind: 'ok', text: 'Na pista' });
	});

	it('shows a stopped car with the red flag', () => {
		expect(carStatusLabel('stopped').kind).toBe('danger');
	});

	it('shows a car that crossed the line after the finish with the chequered flag', () => {
		expect(carStatusLabel('finished')).toEqual({ kind: 'done', text: 'Finalizou' });
	});

	it('says a car is waiting before the start, not out of the race', () => {
		// "out" is what the API says of every car until the race starts.
		expect(carStatusLabel('out').text).toBe('Aguardando');
	});

	it('shows a status word it does not know as it came, in neutral grey', () => {
		// The API may add new words later; the page must not break on them.
		expect(carStatusLabel('towed')).toEqual({ kind: 'neutral', text: 'towed' });
	});
});

describe('raceStateLabel', () => {
	it('uses the chequered flag for a finished race', () => {
		expect(raceStateLabel('finished')).toEqual({ kind: 'done', text: 'Prova encerrada' });
	});

	it('falls back to the word as sent for an unknown state', () => {
		expect(raceStateLabel('safety_car')).toEqual({ kind: 'neutral', text: 'safety_car' });
	});
});
