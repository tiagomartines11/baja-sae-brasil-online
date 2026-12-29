import { describe, expect, it } from 'vitest';
import { aboutWaiting, byDay, changeOf, openPlaceLine } from './waitlist.ts';
import { PART_STATE } from './words.ts';

const place = { line: 1, day: '2099-03-20', from: '13:00', to: '18:00', activities: ['Projeto'], people: 10, missing: 2, fit: 5 };

describe('an open place, in one line', () => {
	it('says how many are missing and how many fit', () => {
		expect(openPlaceLine(place)).toMatch(/20\/03, 13:00 às 18:00: Projeto\. Faltam 2 de 10, 5 pessoas cabem$/);
	});
	it('is right for one, and for nobody', () => {
		expect(openPlaceLine({ ...place, missing: 1, fit: 1 })).toMatch(/Falta 1 de 10, 1 pessoa cabe$/);
		expect(openPlaceLine({ ...place, fit: 0 })).toMatch(/ninguém da espera cabe$/);
	});
});

describe('somebody who waits', () => {
	it('says only what is known', () => {
		expect(aboutWaiting({ position: 3, experience: 2, preference: 1 })).toBe('3º da espera. Já fez isto em 2 eventos. É a 1ª preferência');
		expect(aboutWaiting({ position: null, experience: 0, preference: null })).toBe('Inscreveu-se depois da seleção');
	});
	it('fits other places, one a day', () => {
		const other = (line: number, day: string | null) => ({ line, day, activities: ['Projeto'], is_default: false });
		expect(byDay([other(1, '2099-03-20'), other(2, '2099-03-21'), other(3, '2099-03-20')]).map(({ places }) => places.map(({ line }) => line))).toEqual([[1, 3], [2]]);
		expect(byDay([other(1, null)])[0]?.day).toBe('Sem dia');
	});
});

describe('what happened to somebody', () => {
	it('says who did it', () => {
		expect(changeOf({ from: null, to: 'inscrito', origin: 'pessoa', by: null }, PART_STATE)).toBe('Inscrito, pela própria pessoa');
		expect(changeOf({ from: 'selecionado', to: 'desistiu', origin: 'rh', by: 'fulano' }, PART_STATE)).toBe('De Selecionado para Desistiu, por fulano (RH)');
	});
});
