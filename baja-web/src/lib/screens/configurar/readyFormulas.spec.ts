/*
 * "Fórmulas prontas" (readyFormulas.ts): the person answers a few questions
 * and gets a formula. These tests give the answers and compare the formula.
 *
 * What each formula is worth, for several cars, is tested with the same list
 * by the server's own engine: baja-php/tests/Unit/Configuracao/ReadyFormulasTest.php.
 */
import { describe, expect, it } from 'vitest';
import fixture from '../../../../../baja-php/tests/fixtures/ready-formulas.json' with { type: 'json' };
import { FUNCTIONS } from './formulaFunctions.ts';
import { readJson } from './jsonEdit.ts';
import { fieldItems, formulaItems } from './provaModel.ts';
import { READY_FORMULAS, sourcesFor, type Answers } from './readyFormulas.ts';

const json = readJson(`{
  "inputs": [
    {"code": "T", "name": "Tempo", "type": "number"},
    {"code": "D", "name": "Distância", "type": "number"},
    {"code": "PEN", "name": "Penalidade", "type": "number", "negative": true},
    {"code": "FREIO", "name": "Freio", "type": "enum", "options": ["OK", "NOK"]},
    {"code": "ITENS", "name": "Itens", "type": "enum", "options": ["A", "B"], "multiple": true},
    {"repetir": 2, "nome": "Tentativa", "inputs": [{"code": "V", "name": "Volta", "type": "number"}]}
  ],
  "min_max": {"ACE": "$T"},
  "pontos": {"PTS": "1"}
}`);
const sources = (group: 'vars' | 'min_max' | 'pontos') => sourcesFor(group, fieldItems(json), formulaItems(json), ['COL']);
const ready = (id: string) => READY_FORMULAS.find((one) => one.id === id)!;

describe('the ready-made formulas', () => {
	it.each(fixture.cases.map((one) => [one.why, one] as const))('%s', (_why, { id, answers, formula, compare }) => {
		expect(ready(id).build(answers as unknown as Answers, sources('pontos'))).toEqual({ formula, compare });
	});

	it('are nine, and each has a case in the shared list', () => {
		expect(new Set(fixture.cases.map((one) => one.id))).toEqual(new Set(READY_FORMULAS.map((one) => one.id)));
		expect(READY_FORMULAS).toHaveLength(9);
	});

	it.each(READY_FORMULAS.map((one) => [one.id, one] as const))('%s: nothing is written before the questions are answered', (_id, one) => {
		expect(one.build({}, sources(one.group))).toBeNull();
	});

	it('a limit of one or less would leave nobody between the best and the worst', () => {
		expect(ready('entre').build({ value: 'T', best: 'lower', points: '60', limit: '1' }, sources('pontos'))).toBeNull();
	});
});

describe('what a ready-made formula can start from', () => {
	it('only what has a value at that step', () => {
		expect(sources('vars').map(({ name }) => name)).toEqual(['T', 'D', 'PEN', 'FREIO', 'ITENS', 'V_1', 'V_2']);
		expect(sources('pontos').map(({ name }) => name).slice(-3)).toEqual(['ACE', 'PTS', 'COL']);
	});

	it('knows a choice from a number, and leaves out one with several options', () => {
		const of = (name: string) => sources('pontos').find((one) => one.name === name);

		expect(of('FREIO')).toMatchObject({ isNumber: false, options: ['OK', 'NOK'] });
		expect(of('ITENS')?.options).toEqual([]);
		expect(of('PTS')).toMatchObject({ canCompare: false });
	});
});

it('the server is asked about the same functions the editor offers', () => {
	const offered = FUNCTIONS.map(([insert]) => /^([A-Z]+)\(/.exec(insert)?.[1]).filter((name) => name !== undefined);

	expect(offered.toSorted()).toEqual(fixture.functions.toSorted());
});
