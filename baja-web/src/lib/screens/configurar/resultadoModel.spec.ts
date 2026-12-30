/*
 * What each press in "Colunas" and "Classificação" does to a resultado's text
 * (resultadoModel.ts), and the buttons for bold, colours... (formulaFormat.ts).
 *
 * A resultado is a page of the results site: a table with a line for each
 * car. Its config lists the columns. "header" is a column's title and "val"
 * the formula of what it shows. A formula reads the values of the provas,
 * $T say, and also the columns to its left, by their titles: $Soma.
 */
import { describe, expect, it } from 'vitest';
import { applyFormat } from './formulaFormat.ts';
import { readJson } from './jsonEdit.ts';
import {
	awardsReading,
	columnItems,
	columnsCanBeDrawn,
	duplicateColumn,
	freeHeader,
	hiddenOfResultado,
	hiddenSettings,
	insertColumn,
	isBracket,
	losesLines,
	namesFor,
	newColumn,
	renameColumn,
	setKind,
	setOptional,
	setSlot,
	slotsOf,
	type ColumnUse,
	type ResultadoPreview
} from './resultadoModel.ts';

const RESULTADO = `{
  "colunas": [
    {"header": "Pos", "val": "Pos"},
    {"header": "Voltas", "val": ["$V_1", "$V_2"], "highlight": "MENOR($V_lista)", "sort": "duasmenor"},
    {"header": "Soma", "val": "$V_1 + $V_2"},
    {"header": "Total", "val": "$Soma + $SomaX . '$Soma'", "val_spoilers": "'?'"},
    {"header": "Cada", "repetir": 3, "val": "$V_{n}"},
    {"header": "Dez", "val": 10.0}
  ],
  "pos": "Soma",
  "tiebreak": "$Soma",
  "authorized_users": ["alguem"]
}`;
const json = readJson(RESULTADO);
const items = columnItems(json);
const [pos, voltas, soma, , cada, dez] = items;
/** The one line of a text that changed. */
const changedLine = (text: string) => text.split('\n').filter((line) => !RESULTADO.split('\n').includes(line)).map((line) => line.trim());

describe('the columns', () => {
	it('each is shown as what it is', () => {
		expect(items.map(({ kind, header }) => [header, kind])).toEqual([
			['Pos', 'position'],
			['Voltas', 'list'],
			['Soma', 'formula'],
			['Total', 'formula'],
			['Cada', 'repeated'],
			['Dez', 'formula']
		]);
		expect(slotsOf(json, voltas).map(({ formula }) => formula)).toEqual(['$V_1', '$V_2']);
		expect(slotsOf(json, pos)).toEqual([]);
	});

	it('one written in a way the screen does not know is left alone', () => {
		const odd = readJson('{"colunas": [3, {"val": {"a": 1}}, {"val": "1", "repetir": "x"}, {}]}');
		expect(columnItems(odd).map(({ kind }) => kind)).toEqual(['other', 'other', 'other', 'formula']);
	});

	it('a bracket, or something else than a list, is only for the JSON', () => {
		const bracket = readJson('{"type": "tournament"}');
		expect([isBracket(bracket), columnsCanBeDrawn(bracket)]).toEqual([true, false]);
		expect(['{"colunas": 3}', '[]', '{"colunas": [', '{"colunas": [], "colunas": []}'].map((text) => columnsCanBeDrawn(readJson(text)))).toEqual([false, false, false, false]);
		expect(columnsCanBeDrawn(readJson('{}')), 'no columns yet').toBe(true);
	});

	it('what only the JSON shows is said', () => {
		expect(hiddenSettings(voltas).map(({ path }) => path.at(-1))).toEqual(['sort']);
		expect(hiddenSettings({ ...soma, values: { ...soma.values, highlight: '1' } }).map(({ path }) => path.at(-1)), 'a column of one line has no box for it').toEqual(['highlight']);
		expect(hiddenOfResultado(json).map(({ path }) => path)).toEqual([['authorized_users']]);
	});
});

describe('changing a column', () => {
	it('a formula: one line of the text', () => {
		expect(changedLine(setSlot(json, ['colunas', 1, 'val', 1], "$V_2 . 'é'"))).toEqual([`{"header": "Voltas", "val": ["$V_1", "$V_2 . 'é'"], "highlight": "MENOR($V_lista)", "sort": "duasmenor"},`]);
	});

	it('a number stays a number while it is one', () => {
		expect(slotsOf(json, dez)[0].formula).toBe('10.0');
		expect(changedLine(setSlot(json, ['colunas', 5, 'val'], '12.5'))).toEqual(['{"header": "Dez", "val": 12.5}']);
		expect(changedLine(setSlot(json, ['colunas', 5, 'val'], '12 + 1'))).toEqual(['{"header": "Dez", "val": "12 + 1"}']);
	});

	it('an optional box that is emptied takes its setting out', () => {
		expect(changedLine(setOptional(json, ['colunas', 3, 'val_spoilers'], ''))).toEqual([`{"header": "Total", "val": "$Soma + $SomaX . '$Soma'"},`]);
	});

	it('lines that only differ in their number become one with {n}, and back', () => {
		const repeated = readJson(setKind(json, voltas, 'repeated'));
		expect(columnItems(repeated)[1].values).toMatchObject({ val: '$V_{n}', repetir: 2 });
		const list = readJson(setKind(json, cada, 'list'));
		expect(columnItems(list)[4].values).toEqual({ header: 'Cada', val: ['$V_1', '$V_2', '$V_3'] });
	});

	it('to one formula, only the first line stays, and the screen knows', () => {
		expect(columnItems(readJson(setKind(json, voltas, 'formula')))[1].values.val).toBe('$V_1');
		expect([voltas, cada, soma].map((item) => losesLines(json, item))).toEqual([true, true, false]);
	});
});

describe('a new column', () => {
	it('never takes a title that is there: formulas would read the wrong one', () => {
		const text = insertColumn(json, soma.path, newColumn(items)).text;
		const after = columnItems(readJson(text));
		expect(after[3].header).toBe('Coluna nova');
		expect(freeHeader('Coluna nova', after)).toBe('Coluna nova 2');
		expect(columnItems(readJson(duplicateColumn(json, soma, items).text)).map(({ header }) => header)).toEqual(['Pos', 'Voltas', 'Soma', 'Soma 2', 'Total', 'Cada', 'Dez']);
	});

	it('the first one of an empty config', () => {
		expect(readJson(insertColumn(readJson('{}'), null, newColumn([])).text).value).toEqual({ colunas: [{ header: 'Coluna nova', val: '' }] });
	});
});

describe('another title', () => {
	const use: ColumnUse = {
		path: ['colunas', '2'],
		formulas: [
			{ path: ['colunas', '3', 'val'], names: ['Soma'] },
			{ path: ['tiebreak'], names: ['Soma'] }
		],
		ranking: true
	};

	it('alone: nothing else changes', () => {
		expect(changedLine(renameColumn(json, soma, 'Tempo', use, false))).toEqual(['{"header": "Tempo", "val": "$V_1 + $V_2"},']);
	});

	it('with this resultado\'s own formulas: the name, not a longer one or a text', () => {
		expect(changedLine(renameColumn(json, soma, 'Tempo', use, true))).toEqual(['{"header": "Tempo", "val": "$V_1 + $V_2"},', `{"header": "Total", "val": "$Tempo + $SomaX . '$Soma'", "val_spoilers": "'?'"},`, '"pos": "Tempo",', '"tiebreak": "$Tempo",']);
	});

	it('the awards that ask for the title', () => {
		const awards: ResultadoPreview['awards'] = [
			{ name: 'Troféus', categories: [{ title: 'A', headers: ['Soma'], ranking: true }, { title: 'B', headers: ['Soma', 'Total'], ranking: false }] },
			{ name: null, categories: [{ title: null, headers: ['Total'], ranking: false }] }
		];
		expect(awardsReading(awards, 'Soma')).toEqual([{ name: 'Troféus', categories: 2 }]);
		expect(awardsReading(awards, 'Outra')).toEqual([]);
	});
});

describe('the names a formula can use', () => {
	const preview = {
		names: [
			{ name: 'NUM', help: 'O número do carro', provas: [] },
			{ name: 'T', help: 'Tempo', provas: ['AAA', 'BBB'] },
			{ name: 'Soma', help: '', provas: ['AAA'] }
		],
		formulas: [{ path: ['colunas', '1'], columns: ['Soma', 'Com espaço'] }]
	} as unknown as ResultadoPreview;

	it('are listed once, where their value comes from', () => {
		const groups = namesFor(preview, ['colunas', 1, 'val'], new Map([['BBB', 'Segunda']]));
		expect(groups.map(({ title, names }) => [title, names.map(({ name }) => name)])).toEqual([
			['Colunas à esquerda', ['Soma']],
			['BBB · Segunda', ['T']],
			['Da equipe', ['NUM']]
		]);
		expect(groups[1].names[0].help).toBe('Tempo. Também em AAA: vale o de BBB');
	});

	it('never come with what a car has: that could still be hidden from the public', () => {
		expect(new Set(namesFor(preview, ['tiebreak'], new Map()).flatMap(({ names }) => names.map(({ value }) => value)))).toEqual(new Set(['']));
	});
});

describe('bold, colours, cones', () => {
	it('go around the whole formula, or around what is chosen in it', () => {
		expect(applyFormat('$T', 0, 0, 'bold').text).toBe("'<b>' . $T . '</b>'");
		expect(applyFormat('$A + $B', 0, 0, 'bold').text, 'a sum must be worked out first').toBe("'<b>' . ($A + $B) . '</b>'");
		expect(applyFormat("$T . 's'", 0, 2, 'struck').text).toBe("('<s>' . $T . '</s>') . 's'");
		expect(applyFormat('ROUND($T, 2)', 0, 0, 'cone').text).toBe("ROUND($T, 2) . ' <img class=\"cone\">'");
		expect(applyFormat("(1) . ')'", 0, 0, 'bold').text, 'these brackets are not one pair').toBe("'<b>' . ((1) . ')') . '</b>'");
	});
});
