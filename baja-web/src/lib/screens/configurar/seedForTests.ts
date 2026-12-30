/** For the tests that try every config of the development database: reading its file, and comparing two texts. */
import { readFileSync } from 'node:fs';
import type { JsonDocument, Path } from './jsonEdit.ts';

/** The line of the seed that fills a table. */
export const seedLine = (seed: URL, table: 'prova' | 'resultado') => readFileSync(seed, 'utf8').split('\n').find((one) => one.startsWith(`INSERT INTO \`${table}\` `))!;
/** One value of a row: NULL, a number, or a text, which is the group. */
export const VALUE = String.raw`(?:NULL|-?\d+|'((?:[^'\\]|\\.)*)')`;
/** What MySQL makes of the backslashes inside a text. */
export const unescaped = (text: string) => text.replace(/\\(.)/g, (_all, letter: string) => ({ n: '\n', r: '\r', t: '\t', 0: '\0' })[letter] ?? letter);

/**
 * Compares two versions of a text. On the way to `path` anything may differ;
 * everything beside it must be the same, letter by letter and in the same order.
 */
export function sameBeside(before: JsonDocument, after: JsonDocument, path: Path, at: Path = []): boolean {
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
export function listed(json: JsonDocument, list: Path): string[] {
	const all: string[] = [];
	while (json.has([...list, all.length])) all.push(json.slice([...list, all.length])!);
	return all;
}
export const otherThan = (list: string[], index: number) => list.filter((_one, place) => place !== index);
