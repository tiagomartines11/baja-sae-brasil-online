/*
 * "Colunas prontas" (readyColumns.ts): the person answers a question or two
 * and gets a column. These tests give the answers and compare the column.
 * What its formulas are worth is tested with the same list by the server's
 * own engine: baja-php/tests/Unit/Configuracao/ReadyColumnsTest.php.
 */
import { describe, expect, it } from 'vitest';
import fixture from '../../../../../baja-php/tests/fixtures/ready-columns.json' with { type: 'json' };
import { readJson } from './jsonEdit.ts';
import { attemptsIn, buildReady, suggestedHeader, valuesIn, type ReadyAnswers, type ReadyColumn } from './readyColumns.ts';
import { columnItems } from './resultadoModel.ts';

const names = ['T_1', 'T_2', 'D_1', 'D_2', 'D_3', 'V_1', 'W_1', 'W_3', 'PTS'].map((name) => ({ name, help: name === 'T_1' ? 'Tempo 1' : '', provas: ['AAA'] }));
names.push({ name: 'NUM', help: 'O número do carro', provas: [] });
const NOTHING: ReadyAnswers = { header: 'X', name: '', names: [], best: 'lower' };

describe('the ready-made columns', () => {
	it.each(fixture.cases.map((one) => [one.why, one] as const))('%s', (_why, { id, answers, column }) => {
		expect(buildReady(id as ReadyColumn, answers as ReadyAnswers, [], names)!.map((text) => JSON.parse(text))).toEqual([column]);
	});

	it('nothing is written before the questions are answered', () => {
		expect((['attempts', 'points', 'sum'] as const).map((id) => buildReady(id, NOTHING, [], names))).toEqual([null, null, null]);
		expect(buildReady('points', { ...NOTHING, header: ' ', name: 'PTS' }, [], names)).toBeNull();
	});

	it('position, number and team: only those that are missing', () => {
		const items = columnItems(readJson('{"colunas": [{"header": "Carro", "val": "EquipeNum"}, {"header": "Pos", "val": "$X"}]}'));
		expect(buildReady('identity', NOTHING, items, names)!.map((text) => JSON.parse(text))).toEqual([
			{ header: 'Pos 2', val: 'Pos' },
			{ header: 'Equipe', val: 'Equipe' }
		]);
		const all = columnItems(readJson('{"colunas": [{"val": "Pos"}, {"val": "EquipeNum"}, {"val": "Equipe"}]}'));
		expect(buildReady('identity', NOTHING, all, names)).toBeNull();
	});
});

describe('what they can start from', () => {
	it('attempts are names numbered from 1, at least two and with no gap', () => {
		expect(attemptsIn(names)).toEqual([
			{ start: 'T_', times: 2, help: 'Tempo 1' },
			{ start: 'D_', times: 3, help: '' }
		]);
	});

	it('values come from a prova: the number of the car is not one', () => {
		expect(valuesIn(names).map(({ name }) => name)).not.toContain('NUM');
	});

	it('the title offered is free, and one that formulas can read', () => {
		expect(suggestedHeader('sum', columnItems(readJson('{"colunas": [{"header": "Total", "val": "1"}]}')))).toBe('Total_2');
	});
});
