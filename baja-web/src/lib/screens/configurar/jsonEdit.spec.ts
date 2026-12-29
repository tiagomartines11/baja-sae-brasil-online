/*
 * Changing one part of a config's text (jsonEdit.ts).
 *
 * The prova editor shows fields and formulas in boxes, but what it keeps is
 * the text of the config. When somebody changes one box, only that piece of
 * the text may change. Everything else must stay exactly as it was typed,
 * even what this editor does not understand.
 *
 * So most tests here compare the WHOLE text before and after.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { readJson } from './jsonEdit.ts';

const file = new URL('../../../../../baja-php/tests/fixtures/json-text-cases.json', import.meta.url);
const cases: { why: string; text: string; line: number | null; twice: string[] }[] = JSON.parse(readFileSync(file, 'utf8')).cases;

/** Written by a person: odd spaces, 2.0, and a key nobody knows. */
const TYPED = `{
  "inputs": [
    {"code": "T1",  "name": "Tempo 1", "type": "time"},
    { "code":"PEN", "name":"Penalidade", "type":"number", "minha_nota": 2.0 }
  ],
  "vars": {"MELHOR": "MIN($T1)"},
  "pontos": {}
}`;

describe('the texts shared with the server', () => {
	it.each(cases)('$why', ({ text, line, twice }) => {
		const json = readJson(text);

		expect(json.errorLine).toBe(line);
		expect(json.duplicates.map(({ name }) => name)).toEqual(twice);
	});
});

describe('one change, and nothing else moves', () => {
	it('changes one value', () => {
		expect(readJson(TYPED).setKey(['inputs', 1], 'name', '"Pênalti"')).toBe(TYPED.replace('"Penalidade"', '"Pênalti"'));
	});

	it('adds a key to a field, written like the ones next to it', () => {
		expect(readJson(TYPED).setKey(['inputs', 1], 'precision', '2')).toBe(TYPED.replace('"minha_nota": 2.0 }', '"minha_nota": 2.0, "precision": 2 }'));
	});

	it('changes the name of a formula and keeps the formula', () => {
		expect(readJson(TYPED).renameKey(['vars', 'MELHOR'], 'TEMPO')).toBe(TYPED.replace('MELHOR', 'TEMPO'));
	});

	it('swaps two fields, each as it was written', () => {
		const [first, second] = [readJson(TYPED).slice(['inputs', 0])!, readJson(TYPED).slice(['inputs', 1])!];

		expect(readJson(TYPED).moveItem(['inputs'], 1, 0)).toBe(TYPED.replace(first, '#').replace(second, first).replace('#', second));
	});

	it('moves a field past several others', () => {
		expect(readJson('[1, 2,\n3 ,4]').moveItem([], 0, 2)).toBe('[2, 3,\n1 ,4]');
	});

	it('does nothing when there is no place to move to', () => {
		expect(readJson('[1, 2]').moveItem([], 1, 2)).toBe('[1, 2]');
		expect(readJson('[1, 2]').moveItem([], 0, -1)).toBe('[1, 2]');
	});
});

describe('adding', () => {
	it.each([
		['at the end', '[1, 2]', 2, '[1, 2, 9]'],
		['at the beginning', '[1, 2]', 0, '[9, 1, 2]'],
		['in the middle', '[\n  1,\n  2\n]', 1, '[\n  1,\n  9,\n  2\n]'],
		['after the only one', '[\n  1\n]', 1, '[\n  1,\n  9\n]'],
		['after the only one, on one line', '[1]', 1, '[1, 9]'],
		['where nothing has spaces', '[1,2]', 2, '[1,2,9]'],
		['to an empty list', '[]', 0, '[\n  9\n]']
	])('an item %s', (_, text, index, expected) => {
		expect(readJson(text).insertItem([], index, '9')).toBe(expected);
	});

	it('the first formula of an empty group, on a line of its own', () => {
		expect(readJson(TYPED).setKey(['pontos'], 'TOTAL', '"$MELHOR"')).toBe(TYPED.replace('"pontos": {}', '"pontos": {\n    "TOTAL": "$MELHOR"\n  }'));
	});

	it('the first option of a field that is written on one line', () => {
		expect(readJson('{"inputs": [{"code": "A", "options": []}]}').insertItem(['inputs', 0, 'options'], 0, '"Sim"')).toBe('{"inputs": [{"code": "A", "options": ["Sim"]}]}');
	});
});

describe('taking out, with its comma', () => {
	it.each([
		['the first', '[1, 2, 3]', 0, '[2, 3]'],
		['the middle one', '[1, 2, 3]', 1, '[1, 3]'],
		['the last', '[1, 2, 3]', 2, '[1, 2]'],
		['the only one', '[ 1 ]', 0, '[]']
	])('%s', (_, text, index, expected) => {
		expect(readJson(text).remove([index])).toBe(expected);
	});

	it('a key, and nothing happens when it is not there', () => {
		expect(readJson('{"a": 1, "b": 2}').remove(['a'])).toBe('{"b": 2}');
		expect(readJson('{"a": 1}').remove(['b'])).toBe('{"a": 1}');
	});
});

describe('texts that cannot be changed piece by piece', () => {
	it('with a mistake, blank, or with the same key twice', () => {
		expect(readJson('{"a": 1,}').isEditable).toBe(false);
		expect(readJson('').isEditable).toBe(false);
		expect(readJson('{"a": 1, "a": 2}').isEditable).toBe(false);
		expect(readJson(TYPED).isEditable).toBe(true);
	});

	it('a part has its line, and a part that is not there has the line around it', () => {
		expect(readJson(TYPED).line(['vars', 'MELHOR'])).toBe(6);
		expect(readJson(TYPED).line(['inputs', 1, 'pass'])).toBe(4);
	});
});
