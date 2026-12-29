/**
 * What "Campos" and "Fórmulas" show of a prova's config, and what each press
 * and each letter does to its text. Every function here takes the text as it
 * is (read by jsonEdit.ts) and gives the whole new text back, with only its
 * own piece changed. What the config may have is explained in
 * baja-php/juiz/ajuda_prova.php; what is wrong with it is the server's to say.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { readJson, type JsonDocument, type Path } from './jsonEdit.ts';

export type Preview = components['schemas']['ConfigPreview'];
export type Use = components['schemas']['ConfigUse'];
export type PreviewAsked = Exclude<components['schemas']['ConfigPreviewAsked'], null>;

export const keyOf = (path: Path) => path.map(String).join('/');

type Values = Record<string, unknown>;
const asObject = (value: unknown): Values | null => (typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Values) : null);
const asText = (value: unknown) => (typeof value === 'string' || typeof value === 'number' ? String(value) : '');

export function valueAt(json: JsonDocument, path: Path): unknown {
	let value: unknown = json.value;
	for (const key of path) value = typeof value === 'object' && value !== null ? (value as Values)[key] : undefined;
	return value;
}

/** Whether "Campos" and "Fórmulas" can be drawn from it. */
export const canBeDrawn = (json: JsonDocument) => json.isEditable && asObject(json.value) !== null;

// ---- Fields ----------------------------------------------------------------

export const FIELD_TYPES = { number: 'Número', enum: 'Escolha', 'enum-assoc': 'Escolha com valor', time: 'Hora' } as const;
export type FieldType = keyof typeof FIELD_TYPES;

export interface FieldItem {
	path: Path;
	/** 'other': something in the list that is not a field; it stays as it is. */
	kind: 'field' | 'group' | 'other';
	/** Inside a repeated group. */
	isInner: boolean;
	/** Of a group: its name. */
	code: string;
	name: string;
	type: FieldType;
	values: Values;
}

function fieldItem(value: unknown, path: Path, isInner: boolean): FieldItem {
	const values = asObject(value);
	if (values === null) return { path, kind: 'other', isInner, code: '', name: '', type: 'number', values: {} };
	// As InputGroups::isGroup() tells them apart.
	const isGroup = !isInner && ('repetir' in values || 'inputs' in values);
	return {
		path,
		kind: isGroup ? 'group' : 'field',
		isInner,
		code: isGroup ? '' : asText(values.code),
		name: asText(isGroup ? values.nome : values.name),
		type: (values.type as string) in FIELD_TYPES ? (values.type as FieldType) : 'number',
		values
	};
}

/** The fields in the order of the judge's screen; those of a repeated group come after the group's own line. */
export function fieldItems(json: JsonDocument): FieldItem[] {
	const inputs = valueAt(json, ['inputs']);
	if (!Array.isArray(inputs)) return [];
	return inputs.flatMap((value, index) => {
		const item = fieldItem(value, ['inputs', index], false);
		const inner = item.kind === 'group' && Array.isArray(item.values.inputs) ? item.values.inputs : [];
		return [item, ...inner.map((one, place) => fieldItem(one, ['inputs', index, 'inputs', place], true))];
	});
}

/** Whether a problem's path is in this field. What is in a group's fields is theirs. */
export function isAbout(path: Path, item: FieldItem): boolean {
	const [whole, own] = [keyOf(path), keyOf(item.path)];
	return whole === own || (whole.startsWith(`${own}/`) && !(item.kind === 'group' && whole.startsWith(`${own}/inputs/`)));
}

/** PHP reads "false", with quotes, as true. */
export const isOn = (value: unknown) => ![undefined, null, false, 0, '', '0'].includes(value as never);

export function typeLabel(item: FieldItem): string {
	if (item.kind === 'other') return 'Só no JSON';
	if (item.kind === 'group') return `Repete ${asText(item.values.repetir) || '?'} vezes`;
	const { type, values } = item;
	if (type === 'number') {
		const decimals = Number(asText(values.precision) || 0);
		return decimals === 0 ? 'Número inteiro' : `Número, ${decimals} ${decimals === 1 ? 'casa' : 'casas'}`;
	}
	if (type === 'time') return 'Hora';
	const count = Array.isArray(values.options) ? values.options.length : 0;
	return `Escolha, ${count} ${count === 1 ? 'opção' : 'opções'}`;
}

/** Every code the judges' forms have: a field T of a group of 2 is T_1 and T_2, and formulas also read T_lista. */
export function codesOf(item: FieldItem, items: FieldItem[]): string[] {
	if (item.kind !== 'field' || item.code === '') return [];
	if (!item.isInner) return [item.code];
	const group = items.find((one) => one.kind === 'group' && one.path[1] === item.path[1]);
	const times = Math.min(Math.max(Number(group?.values.repetir) || 0, 0), 20);
	return [...Array.from({ length: times }, (_, index) => `${item.code}_${index + 1}`), `${item.code}_lista`];
}

/** T_1 => T_2, or T => T_2: the first one that is free. */
export function nextName(name: string, taken: Iterable<string>): string {
	const used = new Set(taken);
	if (!used.has(name)) return name;
	const [, start, number] = /^(.*?)_?(\d*)$/.exec(name)!;
	for (let next = Number(number || 1) + 1; ; next++) if (!used.has(`${start}_${next}`)) return `${start}_${next}`;
}

/** Sets one setting of a field; null takes it out. */
export function setSetting(json: JsonDocument, path: Path, name: string, value: string | null): string {
	return value === null ? json.remove([...path, name]) : json.setKey(path, name, value);
}

/** Where the list an item is in begins, and its place there. */
const placeOf = (path: Path): [Path, number] => [path.slice(0, -1), Number(path.at(-1))];

export function canMove(json: JsonDocument, path: Path, by: -1 | 1): boolean {
	const [list, index] = placeOf(path);
	return json.has(path) && json.has([...list, index + by]);
}

export function moveItem(json: JsonDocument, path: Path, by: -1 | 1): { text: string; path: Path } {
	const [list, index] = placeOf(path);
	return { text: json.moveItem(list, index, index + by), path: [...list, index + by] };
}

/** Puts an item after another one, or at the end of the prova's fields. */
export function insertAfter(json: JsonDocument, after: Path | null, item: string): { text: string; path: Path } {
	if (!Array.isArray(valueAt(json, ['inputs']))) json = readJson(json.setKey([], 'inputs', '[]'));
	const [list, index] = after === null ? [['inputs'], (valueAt(json, ['inputs']) as unknown[]).length] : [placeOf(after)[0], placeOf(after)[1] + 1];
	return { text: json.insertItem(list, index, item), path: [...list, index] };
}

export function newField(items: FieldItem[]): string {
	return `{"code": ${JSON.stringify(freeCode('CAMPO', items))}, "name": "Campo novo", "type": "number"}`;
}
export function newGroup(items: FieldItem[]): string {
	return `{"repetir": 2, "nome": "Tentativa", "inputs": [{"code": ${JSON.stringify(freeCode('T', items))}, "name": "Tempo [s]", "type": "number", "precision": 2}]}`;
}
function freeCode(code: string, items: FieldItem[]): string {
	return nextName(
		code,
		items.flatMap((item) => [item.code, ...codesOf(item, items)])
	);
}

/** A copy right after the item, with codes of its own. */
export function duplicate(json: JsonDocument, item: FieldItem, items: FieldItem[]): { text: string; path: Path } {
	let copy = readJson(json.slice(item.path)!);
	const taken = items.flatMap((one) => [one.code, ...codesOf(one, items)]);
	const change = (path: Path, code: string) => {
		const next = nextName(code, taken);
		taken.push(next);
		copy = readJson(copy.setKey(path, 'code', JSON.stringify(next)));
		return next;
	};
	if (item.kind === 'group') {
		items.filter((one) => one.isInner && one.path[1] === item.path[1] && one.code !== '').forEach((one) => change(one.path.slice(2), one.code));
	} else if (item.code !== '') {
		const next = change([], item.code);
		// "Tempo 1 [s]" of T_1 becomes "Tempo 2 [s]" of T_2.
		const [from, to] = [/\d+$/.exec(item.code)?.[0], /\d+$/.exec(next)?.[0]];
		const name = from && to ? item.name.replace(new RegExp(`\\b${from}\\b`), to) : item.name;
		copy = readJson(copy.setKey([], 'name', JSON.stringify(name === item.name ? `${item.name} (cópia)` : name)));
	}
	return insertAfter(json, item.path, copy.text);
}

// ---- Options -----------------------------------------------------------------

/** The options as rows; null when they are written in a way this screen does not show. */
export function optionRows(item: FieldItem): { label: string; value: string }[] | null {
	const options = item.values.options ?? [];
	if (!Array.isArray(options)) return null;
	const rows = options.map((option) => {
		if (item.type === 'enum') return typeof option === 'string' || typeof option === 'number' ? { label: String(option), value: '' } : null;
		return Array.isArray(option) && option.length === 2 && option.every((part) => typeof part === 'string' || typeof part === 'number') ? { label: String(option[0]), value: String(option[1]) } : null;
	});
	return rows.every((row) => row !== null) ? rows : null;
}

/** A value typed by a person: a number when it is one, also with a comma. */
export function valueJson(typed: string): string {
	const number = typed.trim().replace(',', '.');
	return /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(number) ? number : JSON.stringify(typed);
}

export function addOption(json: JsonDocument, item: FieldItem): string {
	if (!json.has([...item.path, 'options'])) json = readJson(json.setKey(item.path, 'options', '[]'));
	const list = [...item.path, 'options'];
	return json.insertItem(list, (valueAt(json, list) as unknown[]).length, item.type === 'enum' ? '""' : '["", 0]');
}

/** Another type. Options go along: "Sim" becomes ["Sim", 0], and back. */
export function setType(json: JsonDocument, item: FieldItem, type: FieldType): string {
	const next = readJson(json.setKey(item.path, 'type', JSON.stringify(type)));
	if (!type.startsWith('enum')) return next.text;
	const rows = item.type.startsWith('enum') ? optionRows(item) : null;
	if (!item.type.startsWith('enum') && 'options' in item.values) return next.text;
	if (rows === null) return 'options' in item.values ? next.text : next.setKey(item.path, 'options', '[]');
	return next.setKey(item.path, 'options', `[${rows.map(({ label }) => (type === 'enum' ? JSON.stringify(label) : `[${JSON.stringify(label)}, 0]`)).join(', ')}]`);
}

// ---- Formulas ------------------------------------------------------------------

export const GROUPS = { vars: '1. Contas de cada carro', min_max: '2. Comparar os carros', pontos: '3. Pontos' } as const;
export type FormulaGroup = keyof typeof GROUPS;
export const GROUP_KEYS = Object.keys(GROUPS) as FormulaGroup[];

export interface FormulaItem {
	path: Path;
	group: FormulaGroup;
	name: string;
	/** As the person reads it; null for something that is not a formula. */
	formula: string | null;
}

/** In the order of the text, always: a formula must not jump while somebody types. */
export function formulaItems(json: JsonDocument): FormulaItem[] {
	return GROUP_KEYS.flatMap((group) =>
		json.names([group]).map((name) => {
			const value = valueAt(json, [group, name]);
			// A number exactly as written: 2.0.
			return { path: [group, name], group, name, formula: typeof value === 'string' ? value : typeof value === 'number' ? json.slice([group, name]) : null };
		})
	);
}

/** Writes a formula. What was a number stays one while it is one. */
export function setFormula(json: JsonDocument, path: Path, formula: string): string {
	const isNumber = typeof valueAt(json, path) === 'number' && /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(formula);
	return json.replace(path, isNumber ? formula : JSON.stringify(formula));
}

export function addFormula(json: JsonDocument, group: FormulaGroup, name: string, formula: string): { text: string; path: Path } {
	// An empty list is how PHP writes an empty object.
	if (!asObject(valueAt(json, [group]))) json = readJson(json.setKey([], group, '{}'));
	const free = nextName(name, json.names([group]));
	return { text: json.setKey([group], free, JSON.stringify(formula)), path: [group, free] };
}

// ---- Names in a formula ------------------------------------------------------------

const NAME = '[A-Za-z_\\x80-\\uffff][\\w\\x80-\\uffff]*';
/** A text in quotes, or a name. Inside '...' there are no names; inside "..." there are. */
const PIECES = new RegExp(`'(?:\\\\[^]|[^'\\\\])*'|"(?:\\\\[^]|[^"\\\\])*"|\\$(${NAME})`, 'g');
const PIECES_IN_TEXT = new RegExp(`\\\\[^]|\\$(${NAME})`, 'g');

/** Writes something else in the place of each $NAME; what gives null stays. */
export function replaceNames(formula: string, by: (name: string) => string | null): string {
	return formula.replace(PIECES, (piece, name?: string) => {
		if (name !== undefined) return by(name) ?? piece;
		return piece.startsWith('"') ? piece.replace(PIECES_IN_TEXT, (inner, one?: string) => (one === undefined ? inner : (by(one) ?? inner))) : piece;
	});
}

/** What can go in a code or a formula's name. The server has the same rule (Baja\Formula\VariableName). */
export const isName = (name: string) => /^[A-Za-z_]\w*$/.test(name);

/** Gives a field or a formula another name, and changes the formulas that `use` says read it when asked to. */
export function rename(json: JsonDocument, path: Path, from: string, to: string, use: Use | null, alsoFormulas: boolean): string {
	for (const { path: formula, names } of alsoFormulas ? (use?.formulas ?? []) : []) {
		const text = valueAt(json, formula);
		if (typeof text !== 'string') continue;
		// T_1, T_lista and ACEmax follow T and ACE.
		json = readJson(json.replace(formula, JSON.stringify(replaceNames(text, (name) => (names.includes(name) ? `$${to}${name.slice(from.length)}` : null)))));
	}
	return path[0] === 'inputs' ? json.setKey(path, 'code', JSON.stringify(to)) : json.renameKey(path, to);
}

/** What a name is, for the lists of "O que pode usar aqui". The totals leave out who has no value, and the lowest also leaves out zeros. */
const TOTALS: Record<string, string> = {
	min: 'O menor valor de todos os carros, sem contar zeros',
	max: 'O maior valor de todos os carros',
	avg: 'A média de todos os carros',
	sum: 'A soma de todos os carros',
	count: 'Quantos carros têm um valor',
	com: 'Metade da fração de carros com 9999'
};

export interface UsableName {
	name: string;
	/** What it is. */
	help: string;
	/** What the chosen car has in it; "" when nothing was worked out. */
	value: string;
}
export interface UsableNames {
	title: string;
	names: UsableName[];
}

/** What each name is worth in a formula, for the chosen car: what came before its group, and then the others of it. */
export function valuesFor(car: Preview['car'], { group, name }: Pick<FormulaItem, 'group' | 'name'>): Map<string, unknown> {
	const given = car?.given.find((one) => one.group === group)?.values ?? [];
	const others = (car?.steps ?? []).filter((step) => step.group === group && step.name !== name);
	return new Map<string, unknown>([...given.map((one) => [one.name, one.value] as const), ...others.map((step) => [step.name, step.result] as const)]);
}

/** The names the server says a formula can read, each under what it is. */
export function usableNames(names: string[], fields: FieldItem[], formulas: FormulaItem[], values = new Map<string, unknown>()): UsableNames[] {
	const help = new Map<string, string>();
	const totals = new Map<string, string>();
	for (const field of fields) for (const code of codesOf(field, fields)) help.set(code, code.endsWith('_lista') && field.isInner ? `Todos os valores de: ${field.name}` : field.name);
	for (const { group, name } of formulas) {
		help.set(name, `A conta ${name}`);
		if (group === 'min_max') for (const [total, what] of Object.entries(TOTALS)) totals.set(name + total, `${what}: ${name}`);
	}
	const isTotal = (name: string) => totals.has(name) && !help.has(name);
	const value = (name: string) => (values.has(name) ? valueText(values.get(name)) : '');
	return [
		{ title: 'Deste carro', names: names.filter((name) => !isTotal(name)).map((name) => ({ name, help: help.get(name) ?? '', value: value(name) })) },
		{ title: 'De todos os carros', names: names.filter(isTotal).map((name) => ({ name, help: totals.get(name)!, value: value(name) })) }
	];
}

/** The parts of a prova that "Campos" and "Fórmulas" do not show, each with what to say about it. */
export function hiddenParts(json: JsonDocument): { path: Path; what: string }[] {
	const SAID: Record<string, string> = {
		posicoes: 'Esta prova lê a posição de um resultado (posicoes).',
		seeding: 'Esta prova é um chaveamento: a ordem dos carros (seeding) só aparece no JSON.',
		tournament: 'As baterias do chaveamento (tournament) só aparecem no JSON.'
	};
	const SHOWN = ['type', 'inputs', 'contagem', 'contagem_salvo', ...GROUP_KEYS];
	return json.names([]).filter((key) => !SHOWN.includes(key)).map((key) => ({ path: [key], what: SAID[key] ?? `"${key}" só aparece no JSON.` }));
}

/** "24,3": a value for people, not inside a formula. */
export function valueText(value: unknown): string {
	if (typeof value === 'number') return shownValue(value).replace('.', ',');
	if (Array.isArray(value)) return value.map(valueText).join('; ');
	return typeof value === 'string' && value !== '' ? value : shownValue(value === '' ? null : value);
}

/** The settings of a prova's type, in words. The server takes any other for "rolling" (Prova::isRolling()). */
export function provaType(json: JsonDocument): string {
	const TYPES: Record<string, string> = { normal: 'normal, uma nota por carro', rolling: 'lançamentos, uma lista por carro', laps: 'contagem de voltas', tournament: 'chaveamento' };
	const type = valueAt(json, ['type']);
	if (!isOn(type)) return TYPES.normal;
	return TYPES[String(type)] ?? `"${String(type)}" não existe, e funciona como lançamentos`;
}

/** A value as it is shown in the place of its name in "Conta". */
export function shownValue(value: unknown): string {
	if (value === null || value === undefined) return 'vazio';
	if (typeof value === 'number') return String(Math.round(value * 1e6) / 1e6);
	if (typeof value === 'string') return `'${value}'`;
	if (Array.isArray(value)) return `[${value.map(shownValue).join(', ')}]`;
	return typeof value === 'boolean' ? (value ? 'sim' : 'não') : '{…}';
}
