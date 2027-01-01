import { describe, expect, it } from 'vitest';
import type { FinishCheck, FinishPage } from './finishApi.ts';
import { contentsText, keptLines, standing, together } from './finishView.ts';

const nothing: FinishCheck = { fingerprint: 'f', problems: [], warnings: [], points: null, laps: [], contents: { tables: 1, brackets: 0, awards: 0, races: 0 } };
const page = (check: FinishCheck | null, busy: string | null = null): FinishPage => ({ event: { id: '26BR', title: 'Baja', test: false }, ended: null, reopened: null, saved_version: null, busy, check });
const notice = { code: 'not_final' as const, text: 'Aviso', details: [], fix: null };
const row = (car: number | null, what = 'pontos') => ({ car, what, published: '1', calculated: '2' });
const points = (cars: number): FinishCheck['points'] => ({ cars, provas: ['SUS'], groups: [{ kind: 'prova', id: 'SUS', name: 'Suspension', rows: [row(14), row(3), row(14, 'x')] }] });
const laps = [{ id: 'END', name: 'Enduro', cars: [12], lines: ['Carro 12: 41 voltas na contagem, 42 na nota.'] }];

describe('the texts of "Finalizar evento"', () => {
	it('puts names and contents in a sentence', () => {
		expect([together([]), together(['A']), together(['A', 'B', 'C'])]).toEqual(['', 'A', 'A, B e C']);
		expect(contentsText({ tables: 24, brackets: 1, awards: 1, races: 1 })).toBe('24 tabelas, 1 chave, 1 premiação e 1 corrida');
		expect(contentsText({ tables: 1, brackets: 0, awards: 2, races: 0 })).toBe('1 tabela e 2 premiações');
	});

	it('says whether the event may end', () => {
		const title = (check: FinishCheck | null, isKept = false) => standing(page(check, 'A contagem está gravando.'), isKept);
		expect(title(nothing)).toMatchObject({ kind: 'ok', title: 'Pode finalizar' });
		expect(title({ ...nothing, warnings: [notice, notice] }).title).toBe('Pode finalizar, com 2 avisos');
		expect(title({ ...nothing, problems: [notice], warnings: [notice] }).title).toBe('Ainda não dá para finalizar: 1 problema');
		expect(title(null)).toMatchObject({ kind: 'stop', text: 'A contagem está gravando.' });
	});

	it('asks for a choice until it is made, and a problem still stops after it', () => {
		const check = { ...nothing, points: points(2), laps };
		expect(standing(page(check), false).text).toBe('O cálculo de agora dá outro resultado em 2 carros. A contagem e as notas de Enduro não batem em 1 carro. Escolha qual vale.');
		expect(standing(page(check), true).kind).toBe('ok');
		expect(standing(page({ ...check, problems: [notice] }), true).kind).toBe('stop');
	});

	it('lists every prova and car that stays, however many', () => {
		expect(keptLines({ ...nothing, points: points(2), laps })).toEqual([
			{ name: 'Enduro, voltas', what: 'carro 12' },
			{ name: 'Suspension, pontos', what: 'carros 3 e 14' }
		]);
		const many = Array.from({ length: 90 }, (_, index) => row(index + 1));
		const all = keptLines({ ...nothing, points: { cars: 90, provas: [], groups: Array.from({ length: 12 }, (_, id) => ({ kind: 'table' as const, id: `${id}`, name: `T${id}`, rows: many })) } });
		expect(all).toHaveLength(12);
		expect(all[11].what).toMatch(/^carros 1, 2, 3,.* 89 e 90$/);
		expect(keptLines({ ...nothing, points: { cars: 0, provas: [], groups: [{ kind: 'awards', id: 'P', name: 'Nacional', rows: [row(null, 'Campeã')] }] } })).toEqual([{ name: 'Premiação Nacional', what: 'Campeã' }]);
	});
});
