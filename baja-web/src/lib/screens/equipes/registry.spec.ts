import { describe, expect, it } from 'vitest';
import type { Campus, School, TeamSummary } from '#lib/api/appClient.ts';
import { campusForm, campusValues, teamForm, teamValues } from './forms.ts';
import { programIn, recordIn, viewIn } from './place.ts';
import { actionText, campusesById, cityText, schoolText, search, storedText, teamRows, timeText } from './registry.ts';

const campus = (id: number, name: string, more: Partial<Campus> = {}): Campus => ({
	id, version: '0123456789abcdef', name, short_name: null, city: name, state: 'SP', country: 'BR', active: true, teams: 1, programs: ['BAJA'], can_change: true, ...more
});
const school = (id: number, name: string, campuses: Campus[]): School => ({
	id, version: '0123456789abcdef', name, short_name: null, initials: 'UX', site: null, active: true, campuses, programs: ['BAJA'], can_change: true
});
const ONE = school(1, 'Universidade de Lá', [campus(10, 'Lá')]);
const TWO = school(2, 'Universidade de Cá', [campus(20, 'Norte'), campus(21, 'Sul')]);

describe('where a team is', () => {
	it('shows the campus only when the school has more than one', () => {
		const places = campusesById([ONE, TWO]);
		expect(schoolText(places.get(10)!)).toBe('Universidade de Lá');
		expect(schoolText(places.get(21)!)).toBe('Universidade de Cá, campus Sul');
	});

	it('shows the state in Brazil and the country abroad', () => {
		expect(cityText(campus(1, 'Itajubá', { state: 'MG' }))).toBe('Itajubá, MG');
		expect(cityText(campus(1, 'Córdoba', { state: null, country: 'AR' }))).toBe('Córdoba, AR');
		expect(cityText(campus(1, 'X', { city: null, state: null }))).toBe('');
	});
});

describe('searching', () => {
	const team: TeamSummary = { id: 1, name: 'Equipe Itajubá', short_name: null, campus_id: 21, active: true, cars: 0, events: 0, first_year: null, last_year: null };
	const rows = teamRows([team, { ...team, id: 2, name: 'Outra', campus_id: 10 }], [ONE, TWO]);

	it('ignores accents, capitals and the order of the words', () => {
		const found = (typed: string) => search(rows, typed, (row) => row.text).map(({ id }) => id);
		expect(found('ITAJUBA')).toEqual([1]);
		expect(found('sul equipe')).toEqual([1]);
		expect(found('  ')).toEqual([1, 2]);
		expect(found('sul outra')).toEqual([]);
	});
});

describe('the history', () => {
	const line = { id: 1, username: 'ana', at: '2026-12-29 10:32:05', car: '26BR/25', changes: [] };
	it('is told in words', () => {
		expect(actionText({ ...line, action: 'vincular' })).toBe('ligou o carro 25 de 26BR');
		expect(actionText({ ...line, action: 'importar', car: null })).toBe('criou a equipe');
		expect(timeText(line.at)).toBe('29/12/2026 10:32');
	});
	it('names a campus, and not its number', () => {
		expect(storedText('campus_id', '20', [TWO])).toBe('Universidade de Cá, campus Norte');
		expect(storedText('campus_id', '99', [TWO])).toBe('um campus que não existe mais');
		expect(storedText('site', null, [])).toBe('(vazio)');
	});
});

describe('the forms', () => {
	it('send nothing for what was left empty', () => {
		const values = teamValues({ ...teamForm(null), name: 'Baja Lá', campus_id: 10 });
		expect(values).toMatchObject({ short_name: null, site: null, founded: null, active: true });
		expect(values.social).toEqual({ instagram: null, facebook: null, youtube: null, linkedin: null, tiktok: null });
	});
	it('call a campus without a name what its city is', () => {
		expect(campusValues({ ...campusForm(null), city: 'Itajubá', state: 'MG' })).toMatchObject({ name: 'Itajubá', state: 'MG' });
	});
	it('send no state for another country', () => {
		expect(campusValues({ ...campusForm(null), city: 'Córdoba', state: 'MG', country: 'ar' })).toMatchObject({ state: null, country: 'AR' });
	});
});

describe('the address', () => {
	const at = (text: string) => new URLSearchParams(text);
	it('says the program, the view and the record', () => {
		expect(programIn(at('prog=baja'))).toBe('BAJA');
		expect(programIn(at('prog=../x'))).toBeNull();
		expect(viewIn(at('ver=escolas'))).toBe('escolas');
		expect(viewIn(at('ver=x'))).toBe('equipes');
		expect([recordIn(at('id=12'), 'id'), recordIn(at('id=nova'), 'id'), recordIn(at('id=0'), 'id')]).toEqual([12, 'new', null]);
	});
});

