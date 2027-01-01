/** What the list of changes says in each line. All names are invented. */
import { describe, expect, it } from 'vitest';
import { placesOf, whoLine } from './changes.ts';

const place = (name: string, from = '08:00', to = '18:00') => ({ name, from, to });

describe('from where and to where', () => {
	it('the names of the two places', () => expect(placesOf({ from: place('Tenda 1'), to: place('Tenda 2'), left_event: false })).toEqual({ from: 'Tenda 1', to: 'Tenda 2' }));
	it('the hours too, when only they changed', () =>
		expect(placesOf({ from: place('Tenda 1', '08:00', '12:00'), to: place('Tenda 1', '12:00', '18:00'), left_event: false })).toEqual({ from: 'Tenda 1, 08:00 às 12:00', to: 'Tenda 1, 12:00 às 18:00' }));
	it('nothing that day, which is not the same as out of the event', () => {
		expect(placesOf({ from: null, to: place('Final'), left_event: false }).from).toBe('Nenhuma atividade');
		expect(placesOf({ from: place('Final'), to: null, left_event: false }).to).toBe('Nenhuma atividade');
		expect(placesOf({ from: place('Final'), to: null, left_event: true }).to).toBe('Saiu do evento');
	});
});

describe('who made it', () => {
	it('the username, and as what', () => {
		expect(whoLine({ by: 'leo', made_by: 'leader' })).toBe('leo (quem lidera)');
		expect(whoLine({ by: 'rita', made_by: 'hr' })).toBe('rita (RH)');
	});
	it('the person, who gave up, has no username here', () => expect(whoLine({ by: null, made_by: 'person' })).toBe('A própria pessoa'));
});
