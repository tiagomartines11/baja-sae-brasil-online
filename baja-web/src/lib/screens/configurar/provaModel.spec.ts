/*
 * What each press in "Campos" and "Fórmulas" does to a prova's text
 * (provaModel.ts), and "Desfazer" (undo.ts).
 *
 * A prova's config is a text. It says which fields the judges fill in
 * ("inputs") and how the points are worked out ("vars", "min_max" and
 * "pontos"). The editor draws boxes and lists from that text, and every press
 * changes one piece of it. These tests compare the text before and after.
 */
import { describe, expect, it } from 'vitest';
import { readJson } from './jsonEdit.ts';
import {
	addFormula,
	addOption,
	canBeDrawn,
	duplicate,
	fieldItems,
	formulaItems,
	insertAfter,
	moveItem,
	newField,
	nextName,
	rename,
	replaceNames,
	setFormula,
	setType,
	valueJson,
	type Use,
	provaType,
	usableNames,
	valuesFor
} from './provaModel.ts';
import { UndoStack } from './undo.ts';

/** A field T outside, and a group that gives A_1, A_2 and the list A_lista. */
const PROVA = `{
  "inputs": [
    {"code": "T_1", "name": "Tempo 1 [s]", "type": "number", "precision": 2},
    {"repetir": 2, "nome": "Volta", "inputs": [
      {"code": "A", "name": "Ângulo", "type": "enum", "options": ["Sim", "Não"]}
    ]}
  ],
  "pontos": {"Z": "$T_1", "B": 2.0},
  "vars": {"M": "MENOR($A_lista) + $A_2 . '$A_2'"}
}`;
const json = readJson(PROVA);
const items = fieldItems(json);
const use = (formulas: Use['formulas']): Use => ({ path: [], formulas, elsewhere: [], cars: 0, scores: {} });

describe('the fields', () => {
	it('come in the order of the judge screen, a group before its own fields', () => {
		expect(items.map(({ kind, code, name }) => [kind, code, name])).toEqual([
			['field', 'T_1', 'Tempo 1 [s]'],
			['group', '', 'Volta'],
			['field', 'A', 'Ângulo']
		]);
	});

	it('a group moves as one piece', () => {
		const moved = moveItem(json, ['inputs', 1], -1);

		expect(moved.path).toEqual(['inputs', 0]);
		expect(fieldItems(readJson(moved.text)).map(({ kind }) => kind)).toEqual(['group', 'field', 'field']);
	});

	it('a copy gets a code nobody has, and the number in its name follows', () => {
		const copy = duplicate(json, items[0], items);

		expect(fieldItems(readJson(copy.text))[1]).toMatchObject({ code: 'T_2', name: 'Tempo 2 [s]' });
	});

	it('the copy of a group does not repeat the codes of the first one', () => {
		const after = fieldItems(readJson(duplicate(json, items[1], items).text));
		const codes = after.filter(({ kind }) => kind === 'field').map(({ code }) => code);

		expect(new Set(codes).size).toBe(3);
	});

	it('the first field of a prova that has no list yet', () => {
		const { text, path } = insertAfter(readJson('{"pontos": {}}'), null, newField([]));

		expect(path).toEqual(['inputs', 0]);
		expect(fieldItems(readJson(text))[0].code).toBe('CAMPO');
	});

	it('the options go along to another type', () => {
		const text = setType(json, items[2], 'enum-assoc');

		expect(JSON.parse(text).inputs[1].inputs[0].options).toEqual([['Sim', 0], ['Não', 0]]);
		expect(JSON.parse(addOption(json, items[2])).inputs[1].inputs[0].options).toEqual(['Sim', 'Não', '']);
	});

	it('a value typed with a comma is a number', () => {
		expect(['1,5', '-2', '007', 'OK'].map(valueJson)).toEqual(['1.5', '-2', '"007"', '"OK"']);
	});
});

describe('the formulas', () => {
	it('stay in the order of the text, and a number stays as it was written', () => {
		expect(formulaItems(json).map(({ group, name, formula }) => [group, name, formula])).toEqual([
			['vars', 'M', "MENOR($A_lista) + $A_2 . '$A_2'"],
			['pontos', 'Z', '$T_1'],
			['pontos', 'B', '2.0']
		]);
	});

	it('changing one changes only its own piece', () => {
		expect(setFormula(json, ['pontos', 'Z'], '"a" . $T_1')).toBe(PROVA.replace('"$T_1"', '"\\"a\\" . $T_1"'));
		expect(setFormula(json, ['pontos', 'B'], '3.50')).toBe(PROVA.replace('2.0', '3.50'));
	});

	it('the first of a group, also where PHP wrote the empty group as a list', () => {
		expect(JSON.parse(addFormula(readJson('{"vars": []}'), 'vars', 'NOVA', '1').text)).toEqual({ vars: { NOVA: '1' } });
		expect(addFormula(json, 'pontos', 'Z', '1').path).toEqual(['pontos', 'Z_2']);
	});
});

describe('another code', () => {
	it('changes the names that are read, and never a text in quotes', () => {
		const to = (name: string) => (name === 'T' ? '$TEMPO' : null);

		expect(replaceNames(`$T + $T_1 . '$T' . "it's $T \\$T"`, to)).toBe(`$TEMPO + $T_1 . '$T' . "it's $TEMPO \\$T"`);
	});

	it('takes the repetitions and the list along', () => {
		const text = rename(json, items[2].path, 'A', 'ANG', use([{ path: ['vars', 'M'], names: ['A_2', 'A_lista'] }]), true);

		expect(text).toBe(PROVA.replace('"A"', '"ANG"').replace('$A_lista', '$ANG_lista').replace('$A_2 ', '$ANG_2 '));
	});

	it('leaves the formulas alone when that was asked', () => {
		expect(rename(json, items[0].path, 'T_1', 'T', use([{ path: ['pontos', 'Z'], names: ['T_1'] }]), false)).toBe(PROVA.replace('"T_1"', '"T"'));
	});

	it('finds the next name that is free', () => {
		expect([nextName('T', []), nextName('T', ['T']), nextName('T_1', ['T_1', 'T_2'])]).toEqual(['T', 'T_2', 'T_3']);
	});
});

describe('what cannot be drawn', () => {
	it.each([['a mistake', '{"inputs": ['], ['the same key twice', '{"vars": {}, "vars": {}}'], ['a list', '[]'], ['nothing', '']])('%s', (_why, text) => {
		expect(canBeDrawn(readJson(text))).toBe(false);
	});
});

describe('"Desfazer"', () => {
	it('undoes what was typed in one box in one go, and other changes one by one', () => {
		const stack = new UndoStack();
		stack.remember('', 'name', 0);
		stack.remember('T', 'name', 300);
		stack.remember('Te', 'name', 600);
		stack.remember('Tem', 'other', 700);

		expect([stack.undo(), stack.undo(), stack.undo()]).toEqual(['Tem', '', null]);
	});
});

/*
 * In this prova the field T and a formula called T are two things. For the
 * points, $T is the formula; for the formula T itself, it is the field.
 */
it('each name comes with what the chosen car has in it, there', () => {
	const step = (group: 'min_max' | 'pontos', name: string, result: number | null) => ({ group, name, formula: '', values: [], result, failed: false });
	const car = {
		number: 12, has_score: true, disqualified: false, values: {}, entries: [],
		given: [{ group: 'min_max' as const, values: [{ name: 'T', value: 10.5 }] }, { group: 'pontos' as const, values: [{ name: 'T', value: 21 }, { name: 'Tmin', value: null }] }],
		steps: [step('min_max', 'T', 21), step('pontos', 'A', 3), step('pontos', 'B', 4)]
	};

	expect(valuesFor(car, { group: 'min_max', name: 'T' }).get('T')).toBe(10.5);
	expect(Object.fromEntries(valuesFor(car, { group: 'pontos', name: 'B' }))).toEqual({ T: 21, Tmin: null, A: 3 });
	expect(usableNames(['T', 'X'], [], [], valuesFor(car, { group: 'min_max', name: 'T' }))[0].names).toMatchObject([{ name: 'T', value: '10,5' }, { name: 'X', value: '' }]);
});

it('the type of a prova, in words', () => {
	expect(provaType(readJson('{}'))).toBe('normal, uma nota por carro');
	expect(provaType(readJson('{"type": "laps"}'))).toBe('contagem de voltas');
	expect(provaType(readJson('{"type": "lap"}'))).toContain('não existe');
});
