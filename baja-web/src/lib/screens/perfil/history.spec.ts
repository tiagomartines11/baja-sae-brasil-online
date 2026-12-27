/** One event with three activities is one block, and not three lines that repeat its name. */
import { expect, it } from 'vitest';
import { byEvent, eventName } from './history.ts';

const fact = (event_code: string | null, event: string, year: number, activity: string) => ({ event_code, event, year, activity });

it('one block for each event, with everything done there, by name', () => {
	const blocks = byEvent([
		fact('26BR', 'Baja SAE BRASIL - 2026', 2026, 'Projeto'),
		fact(null, 'Regional Sul', 2014, 'Pista'),
		fact('26BR', 'Baja SAE BRASIL - 2026', 2026, 'Final')
	]);
	expect(blocks.map(({ name, facts }) => [name, facts.map(({ activity }) => activity)])).toEqual([
		['Baja SAE BRASIL - 2026', ['Final', 'Projeto']],
		['Regional Sul 2014', ['Pista']]
	]);
});

// Somebody typed "Regional Sul" for two years: two events.
it('the same name in another year is another event', () => {
	expect(byEvent([fact(null, 'Regional Sul', 2014, 'Pista'), fact(null, 'Regional Sul', 2015, 'Pista')])).toHaveLength(2);
});

it('the year is said once', () => {
	expect(eventName(fact(null, 'Nacional 2020', 2020, ''))).toBe('Nacional 2020');
	expect(eventName(fact(null, 'Nacional', 2020, ''))).toBe('Nacional 2020');
});
