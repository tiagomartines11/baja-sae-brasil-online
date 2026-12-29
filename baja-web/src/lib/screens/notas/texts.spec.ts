/* The sentences whose wording depends on numbers. */
import { expect, it } from 'vitest';
import { carsText, contactText, count, dayAndHourOf, problemText, problemTitle } from './texts.ts';
import type { SaveProblem } from './outbox.ts';

it('a phone is called silent by how long it has not called', () => {
	expect([5, 45, 60 * 12, 60 * 60 * 3, 60 * 60 * 30].map(contactText)).toEqual([
		'em contato agora',
		'sem contato há menos de 1 min',
		'sem contato há 12 min',
		'sem contato há 3 h',
		'sem contato há 1 dia'
	]);
});

it('one and many', () => {
	expect(count(1, 'nota', 'notas')).toBe('1 nota');
	expect(count(3, 'nota', 'notas')).toBe('3 notas');
});

it('names the cars, and counts them when they are many', () => {
	expect([[14], [14, 22], [14, 22, 31, 40], [14, 22, 31, 40, 41]].map(carsText)).toEqual([
		'Carro 14',
		'Carros 14 e 22',
		'Carros 14, 22, 31 e 40',
		'Carros 14, 22, 31 e mais 2'
	]);
});

it('a conflict says who, when and what to do', () => {
	const conflict = { by: 'bia', at: '2026-03-20 10:32:05', deleted: false, entry: null, fields: {} };
	const problem: SaveProblem = { reason: 'conflict', message: '', errors: {}, conflict, stored: null };
	expect(problemText(problem)).toBe('bia salvou em 20/03 10:32, depois que você abriu. Nada foi trocado. Compare e decida o que fica.');
	expect(problemTitle({ ...problem, conflict: { ...conflict, deleted: true } })).toBe('Outra pessoa apagou antes');
	expect(dayAndHourOf(null)).toBe('sem hora');
});
