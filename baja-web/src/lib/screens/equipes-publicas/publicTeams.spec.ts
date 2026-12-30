/*
 * What the public pages of the teams show and find. The teams are invented.
 */
import { describe, expect, test } from 'vitest';
import type { PublicTeamInList } from '#lib/api/types.ts';
import { ABROAD, carRows, countText, filterChoices, filterTeams, filtersIn, isListAt, listAddress, schoolOf, shownLinks, teamIdIn } from './publicTeams';

const team = (id: number, name: string, changes: Partial<PublicTeamInList> = {}): PublicTeamInList => ({
	id, name, short_name: null, active: true, school: 'Escola da Serra', school_short: null, school_initials: 'ESS', campus: null,
	city: 'Itajubá', state: 'MG', country: 'BR', events: 1, last_year: 2026, ...changes
});
const TEAMS = [
	team(1, 'Baja Quati'),
	team(2, 'Baja Sabiá', { school: 'Água Clara', school_initials: null, city: 'Santos', state: 'SP' }),
	team(3, 'Baja Ñandú', { school: 'Zona Sul', school_initials: null, city: 'Córdoba', state: null, country: 'AR' })
];
const NONE = { typed: '', state: '', school: '' };
const found = (filters: Partial<typeof NONE>) => filterTeams(TEAMS, { ...NONE, ...filters }).map(({ id }) => id);

describe('the list', () => {
	test('the search looks at the name, the school and the place, without accents', () => {
		expect(found({ typed: 'sabia' })).toEqual([2]);
		expect(found({ typed: 'ess quati' })).toEqual([1]);
		expect(found({ typed: 'cordoba' })).toEqual([3]);
		expect(found({ typed: 'nada disso' })).toEqual([]);
	});

	test('the filters and the search add up', () => {
		expect(found({ state: 'SP' })).toEqual([2]);
		expect(found({ state: ABROAD })).toEqual([3]);
		expect(found({ school: 'Escola da Serra' })).toEqual([1]);
		expect(found({ state: 'SP', typed: 'quati' })).toEqual([]);
	});

	test('a filter offers only what there is, "Água" before "Escola", and abroad last', () => {
		expect(filterChoices(TEAMS)).toEqual({ states: ['MG', 'SP', ABROAD], schools: ['Água Clara', 'Escola da Serra', 'Zona Sul'] });
	});

	test('the address keeps the filters, and gives them back', () => {
		// The "&" in the school's name must not end its value.
		const filters = { typed: 'são', state: 'MG', school: 'Artes & Ofícios' };
		expect(filtersIn(new URL(listAddress(filters), 'https://example.org').searchParams)).toEqual(filters);
		expect(listAddress(NONE)).toBe('/equipes');
		expect(listAddress({ ...NONE, typed: '  ' })).toBe('/equipes');
	});

	test('an address written in another way has the same filters', () => {
		const filters = { ...NONE, typed: 'Escola Teste', state: 'SP' };
		for (const search of ['?busca=Escola+Teste&estado=SP', '?busca=Escola%20Teste&estado=SP', '?estado=SP&busca=Escola%20Teste&escola=']) {
			expect(isListAt({ pathname: '/equipes', search }, filters), search).toBe(true);
		}
		expect(isListAt({ pathname: '/equipes', search: '?busca=Escola&estado=SP' }, filters)).toBe(false);
		expect(isListAt({ pathname: '/equipe', search: '' }, NONE), 'the page of a team').toBe(false);
	});

	test('how many are shown', () => {
		expect([countText(159, 159), countText(3, 159), countText(0, 1), countText(1, 1)]).toEqual(['159 equipes', '3 de 159 equipes', '0 de 1 equipe', '1 equipe']);
	});
});

describe('one team', () => {
	test('the id in the address', () => {
		expect(teamIdIn(new URLSearchParams('id=12'))).toBe('12');
		for (const strange of ['', 'id=', 'id=0', 'id=012', 'id=x', 'id=1234567890']) expect(teamIdIn(new URLSearchParams(strange))).toBeNull();
	});

	test('the campus is said only when there is one to say', () => {
		expect(schoolOf(TEAMS[0])).toBe('Escola da Serra');
		expect(schoolOf({ ...TEAMS[0], campus: 'Norte' })).toBe('Escola da Serra, campus Norte');
	});

	test('two cars in an event are two rows', () => {
		const event = { id: '26BR', title: 'Baja', year: 2026, type: 'Nacional', location: null, dates: null };
		expect(carRows([{ event, cars: [{ number: 7, name: 'Um' }, { number: 8, name: 'Dois' }] }])).toEqual([
			{ event, number: 7, name: 'Um' },
			{ event, number: 8, name: 'Dois' }
		]);
	});

	test('only addresses of pages become links', () => {
		const links = [
			{ kind: 'site', address: 'http://example.org' },
			{ kind: 'youtube', address: 'https://example.org/y' },
			{ kind: 'site', address: 'javascript:alert(1)' },
			{ kind: 'site', address: 'example.org' }
		];
		expect(shownLinks(links)).toEqual([{ label: 'Site', address: 'http://example.org' }, { label: 'YouTube', address: 'https://example.org/y' }]);
	});
});
