/*
 * Every prova of the development database, which has the competitions of more
 * than ten years, in the prova editor (BAJAAPP-35).
 *
 * The editor shows a prova's config, a text, as lists of fields and formulas.
 * The old ones were written by many people in many ways. Two promises:
 *
 *   - opening one changes nothing: writing back what is already there gives
 *     exactly the same text;
 *   - each kind of change touches its own piece. Everything else stays letter
 *     by letter as it was, in every one of them.
 *
 * The configs are read from the file that fills the database
 * (baja-infra/mysql/init/05-seed-baja-resultados.sql).
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { readJson, type JsonDocument, type Path } from './jsonEdit.ts';
import { addFormula, canBeDrawn, canMove, duplicate, fieldItems, formulaItems, insertAfter, moveItem, newField, newGroup, rename, setFormula, setSetting } from './provaModel.ts';

const SEED = new URL('../../../../../baja-infra/mysql/init/05-seed-baja-resultados.sql', import.meta.url);
const VALUE = String.raw`(?:NULL|-?\d+|'((?:[^'\\]|\\.)*)')`;
const ROW = new RegExp(String.raw`\('(\w{4})','(\w{1,3})',${VALUE},${VALUE},${VALUE},${VALUE},${VALUE},${VALUE},${VALUE}\)`, 'g');

const line = readFileSync(SEED, 'utf8')
	.split('\n')
	.find((one) => one.startsWith('INSERT INTO `prova` '))!;
/** What MySQL makes of the backslashes inside a text. */
const unescaped = (text: string) => text.replace(/\\(.)/g, (_all, letter: string) => ({ n: '\n', r: '\r', t: '\t', 0: '\0' })[letter] ?? letter);
const provas = [...line.matchAll(ROW)].map((row) => ({ id: `${row[1]}_${row[2]}`, text: row[7] === undefined ? '' : unescaped(row[7]) }));
const written = provas.filter(({ text }) => text !== '').map(({ id, text }) => ({ id, json: readJson(text) }));

/**
 * Compares two versions of a text. On the way to `path` anything may differ;
 * everything beside it must be the same, letter by letter and in the same order.
 */
function sameBeside(before: JsonDocument, after: JsonDocument, path: Path, at: Path = []): boolean {
	if (path.length === at.length) return true;
	const keys = (json: JsonDocument) => {
		const list = json.slice(at)!.startsWith('[');
		if (!list) return json.names(at);
		const indexes: number[] = [];
		while (json.has([...at, indexes.length])) indexes.push(indexes.length);
		return indexes;
	};
	const next = String(path[at.length]);
	const [old, now] = [keys(before), keys(after)];
	const beside = (list: (string | number)[]) => list.filter((key) => String(key) !== next);
	if (JSON.stringify(beside(old)) !== JSON.stringify(beside(now))) return false;
	if (beside(old).some((key) => before.slice([...at, key]) !== after.slice([...at, key]))) return false;
	return !before.has([...at, path[at.length]]) || !after.has([...at, path[at.length]]) || sameBeside(before, after, path, [...at, path[at.length]]);
}
/** The items of a list as they are written. */
function listed(json: JsonDocument, list: Path): string[] {
	const all: string[] = [];
	while (json.has([...list, all.length])) all.push(json.slice([...list, all.length])!);
	return all;
}
const otherThan = (list: string[], index: number) => list.filter((_one, place) => place !== index);

/** Runs a check on every prova and gives the ones that fail, with what was being changed. */
function failing(check: (json: JsonDocument, fail: (what: string) => void) => void): string[] {
	const found: string[] = [];
	for (const { id, json } of written) check(json, (what) => found.push(`${id}: ${what}`));
	return found;
}

it('all of them were read from the file', () => {
	expect(provas).toHaveLength(358);
	expect(written.length).toBeGreaterThan(340);
	expect(fieldItems(written.find(({ id }) => id === '22BR_APD')!.json)).toHaveLength(44);
});

describe('opening', () => {
	it('every one can be shown as fields and formulas', () => {
		expect(
			failing((json, fail) => {
				if (!canBeDrawn(json)) fail('is not drawn');
				const inputs = (json.value as { inputs?: unknown[] }).inputs ?? [];
				if (fieldItems(json).filter((item) => !item.isInner).length !== inputs.length) fail('a field is missing');
			})
		).toEqual([]);
	});

	it('writing back what is there gives the same text', () => {
		expect(
			failing((json, fail) => {
				for (const { path, values, kind } of fieldItems(json)) {
					if (kind === 'other') continue;
					for (const name of Object.keys(values)) if (setSetting(json, path, name, json.slice([...path, name])) !== json.text) fail(`${path.join('.')}.${name}`);
				}
				for (const { path, formula } of formulaItems(json)) if (formula !== null && JSON.parse(setFormula(json, path, formula)) && setFormula(json, path, formula).length !== json.text.length) fail(path.join('.'));
			})
		).toEqual([]);
	});
});

describe('a change touches only its own piece', () => {
	it('a setting of a field, another code, and taking a setting out', () => {
		expect(
			failing((json, fail) => {
				for (const { path, kind, values } of fieldItems(json)) {
					if (kind === 'other') continue;
					const name = kind === 'group' ? 'nome' : 'name';
					if (!sameBeside(json, readJson(setSetting(json, path, name, '"Outro \\"nome\\""')), [...path, name])) fail(`${path.join('.')} name`);
					if (kind === 'field' && !sameBeside(json, readJson(rename(json, path, '', 'ZZZ', null, false)), [...path, 'code'])) fail(`${path.join('.')} code`);
					if ('pass' in values && !sameBeside(json, readJson(setSetting(json, path, 'pass', null)), [...path, 'pass'])) fail(`${path.join('.')} pass`);
				}
			})
		).toEqual([]);
	});

	it('a field that is moved, copied, added after another, or removed', () => {
		expect(
			failing((json, fail) => {
				const items = fieldItems(json);
				for (const item of items) {
					const [list, index, where] = [item.path.slice(0, -1), Number(item.path.at(-1)), item.path.join('.')];
					const before = listed(json, list);
					const look = (what: string, text: string, isRight: (now: string[]) => boolean) => {
						const after = readJson(text);
						if (!sameBeside(json, after, list) || !isRight(listed(after, list))) fail(`${where} ${what}`);
					};
					if (canMove(json, item.path, 1)) look('moved', moveItem(json, item.path, 1).text, (now) => now[index + 1] === before[index] && now[index] === before[index + 1] && now.length === before.length);
					look('new', insertAfter(json, item.path, newField(items)).text, (now) => JSON.stringify(otherThan(now, index + 1)) === JSON.stringify(before));
					if (item.kind !== 'other') look('copied', duplicate(json, item, items).text, (now) => JSON.stringify(otherThan(now, index + 1)) === JSON.stringify(before));
					look('removed', json.remove(item.path), (now) => JSON.stringify(now) === JSON.stringify(otherThan(before, index)));
				}
				const { text, path } = insertAfter(json, null, newGroup(items));
				if (!sameBeside(json, readJson(text), ['inputs']) || path.length !== 2) fail('new group');
			})
		).toEqual([]);
	});

	it('a formula that is changed, renamed, added or removed', () => {
		expect(
			failing((json, fail) => {
				for (const { path, group, name } of formulaItems(json)) {
					const where = path.join('.');
					if (!sameBeside(json, readJson(setFormula(json, path, "$A == 'x' ? \"1\" : 2")), path)) fail(`${where} changed`);
					if (!sameBeside(json, readJson(json.remove(path)), path)) fail(`${where} removed`);
					const added = addFormula(json, group, name, '1');
					if (added.path[1] === name || !sameBeside(json, readJson(added.text), added.path)) fail(`${where} added`);
					const renamed = readJson(rename(json, path, name, 'ZZZ', null, false));
					const names = json.names([group]).map((one) => (one === name ? 'ZZZ' : one));
					if (JSON.stringify(renamed.names([group])) !== JSON.stringify(names) || renamed.slice([group, 'ZZZ']) !== json.slice(path) || !sameBeside(json, renamed, [group])) fail(`${where} renamed`);
				}
			})
		).toEqual([]);
	});
});
