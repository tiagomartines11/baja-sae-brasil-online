/*
 * Every resultado of the development database in the resultado editor
 * (BAJAAPP-35). The same two promises as in provaSeed.spec.ts: opening one
 * changes nothing, and each kind of change touches its own piece only.
 *
 * A resultado is a page of the results site. Its config lists the columns of
 * a table ("colunas") and says which one ranks the cars ("pos").
 */
import { describe, expect, it } from 'vitest';
import { readJson, type JsonDocument } from './jsonEdit.ts';
import { canMove, moveItem } from './provaModel.ts';
import { COLUMN_KINDS, columnItems, columnsCanBeDrawn, duplicateColumn, insertColumn, isBracket, newColumn, renameColumn, setKind, setOptional, setSlot, slotsOf, type ColumnKind } from './resultadoModel.ts';
import { listed, otherThan, sameBeside, seedLine, unescaped, VALUE } from './seedForTests.ts';

const SEED = new URL('../../../../../baja-infra/mysql/init/05-seed-baja-resultados.sql', import.meta.url);
const ROW = new RegExp(String.raw`\('(\w{4}_\w{1,3})','\w{4}',${VALUE},${VALUE},${VALUE},${VALUE}\)`, 'g');
const resultados = [...seedLine(SEED, 'resultado').matchAll(ROW)].map((row) => ({ id: row[1], json: readJson(row[4] === undefined ? '' : unescaped(row[4])) }));
const drawn = resultados.filter(({ json }) => columnsCanBeDrawn(json));

function failing(check: (json: JsonDocument, fail: (what: string) => void) => void): string[] {
	const found: string[] = [];
	for (const { id, json } of drawn) check(json, (what) => found.push(`${id}: ${what}`));
	return found;
}

it('all of them were read, and only the brackets are left to the JSON', () => {
	expect(resultados).toHaveLength(387);
	expect(resultados.filter(({ json }) => !columnsCanBeDrawn(json) && !isBracket(json)).map(({ id }) => id)).toEqual([]);
	expect(resultados.length - drawn.length).toBe(6);
});

describe('opening', () => {
	it('every column is shown, and writing back what is there gives the same text', () => {
		expect(
			failing((json, fail) => {
				for (const item of columnItems(json)) {
					const where = item.path.join('.');
					if (item.kind === 'other') fail(`${where} is not shown`);
					for (const { path, formula } of slotsOf(json, item)) if (json.has(path) && JSON.stringify(readJson(setSlot(json, path, formula)).value) !== JSON.stringify(json.value)) fail(path.join('.'));
					if (setKind(json, item, item.kind as ColumnKind) !== json.text) fail(`${where} kind`);
				}
			})
		).toEqual([]);
	});
});

describe('a change touches only its own piece', () => {
	it('a formula, a title, what is in bold, and what a column shows', () => {
		expect(
			failing((json, fail) => {
				for (const item of columnItems(json)) {
					const where = item.path.join('.');
					for (const { path } of slotsOf(json, item)) if (!sameBeside(json, readJson(setSlot(json, path, "$A . 'é \"'")), path)) fail(path.join('.'));
					if (!sameBeside(json, readJson(renameColumn(json, item, 'Outro "título"', null, false)), [...item.path, 'header'])) fail(`${where} title`);
					if (!sameBeside(json, readJson(setOptional(json, [...item.path, 'highlight'], '$A')), [...item.path, 'highlight'])) fail(`${where} bold`);
					if (!sameBeside(json, readJson(setOptional(json, [...item.path, 'highlight'], '')), [...item.path, 'highlight'])) fail(`${where} no bold`);
					for (const kind of Object.keys(COLUMN_KINDS) as ColumnKind[]) {
						const after = readJson(setKind(json, item, kind));
						if (!sameBeside(json, after, item.path) || columnItems(after)[Number(item.path[1])].kind !== kind) fail(`${where} as ${kind}`);
						const others = (one: JsonDocument) => one.names(item.path).filter((name) => name !== 'val' && name !== 'repetir').map((name) => one.slice([...item.path, name]));
						if (JSON.stringify(others(json)) !== JSON.stringify(others(after))) fail(`${where} as ${kind}: another setting changed`);
					}
				}
			})
		).toEqual([]);
	});

	it('a column that is moved, copied, added after another, or removed', () => {
		expect(
			failing((json, fail) => {
				const items = columnItems(json);
				const before = listed(json, ['colunas']);
				for (const item of items) {
					const index = Number(item.path[1]);
					const look = (what: string, text: string, isRight: (now: string[]) => boolean) => {
						const after = readJson(text);
						if (!sameBeside(json, after, ['colunas']) || !isRight(listed(after, ['colunas']))) fail(`${index} ${what}`);
					};
					if (canMove(json, item.path, 1)) look('moved', moveItem(json, item.path, 1).text, (now) => now[index + 1] === before[index] && now[index] === before[index + 1] && now.length === before.length);
					const isAddedAfter = (now: string[]) => JSON.stringify(otherThan(now, index + 1)) === JSON.stringify(before);
					look('new', insertColumn(json, item.path, newColumn(items)).text, isAddedAfter);
					look('copied', duplicateColumn(json, item, items).text, isAddedAfter);
					look('removed', json.remove(item.path), (now) => JSON.stringify(now) === JSON.stringify(otherThan(before, index)));
				}
			})
		).toEqual([]);
	});
});
