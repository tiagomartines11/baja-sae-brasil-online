/**
 * What "Colunas" and "Classificação" show of a resultado's config, and what
 * each press and each letter does to its text. As in provaModel.ts, every
 * function takes the text as it is and gives the whole new text back, with
 * only its own piece changed. What the config may have is explained in
 * baja-php/juiz/ajuda_resultado.php; what is wrong with it is the server's to say.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { readJson, type JsonDocument, type Path } from './jsonEdit.ts';
import { insertAfter, isName, keyOf, replaceNames, setSetting, valueAt, type UsableNames } from './provaModel.ts';

export type ResultadoPreview = components['schemas']['ConfigResultadoPreview'];
export type ColumnUse = ResultadoPreview['uses'][number];
export type AwardUse = ResultadoPreview['awards'][number];

type Values = Record<string, unknown>;
const isObject = (value: unknown): value is Values => typeof value === 'object' && value !== null && !Array.isArray(value);
const isWritten = (value: unknown): value is string | number => typeof value === 'string' || typeof value === 'number';

/** A bracket shows matches, and has no columns to draw. */
export const isBracket = (json: JsonDocument) => isObject(json.value) && json.value.type === 'tournament';
export const columnsCanBeDrawn = (json: JsonDocument) => json.isEditable && isObject(json.value) && !isBracket(json) && (json.value.colunas === undefined || Array.isArray(json.value.colunas));

// ---- Columns -------------------------------------------------------------------

export const COLUMN_KINDS = {
	position: 'Posição',
	number: 'Número do carro',
	team: 'Equipe',
	formula: 'Uma fórmula',
	list: 'Uma fórmula por linha',
	repeated: 'Uma fórmula repetida'
} as const;
export type ColumnKind = keyof typeof COLUMN_KINDS;
/** The words that are not formulas (Baja\Results\Column::kind()). */
const WORDS = { position: 'Pos', number: 'EquipeNum', team: 'Equipe' } as const;
type WordKind = keyof typeof WORDS;
export const isWord = (kind: ColumnItem['kind']): kind is WordKind => kind in WORDS;

export interface ColumnItem {
	path: Path;
	/** 'other': written in a way this screen does not show; it stays as it is. */
	kind: ColumnKind | 'other';
	header: string;
	values: Values;
}

export function columnItems(json: JsonDocument): ColumnItem[] {
	const columns = valueAt(json, ['colunas']);
	if (!Array.isArray(columns)) return [];
	return columns.map((values: unknown, index) => {
		const path = ['colunas', index];
		if (!isObject(values)) return { path, kind: 'other', header: '', values: {} };
		return { path, kind: kindOf(values), header: isWritten(values.header) ? String(values.header) : '', values };
	});
}

function kindOf({ val, repetir }: Values): ColumnItem['kind'] {
	if (repetir !== undefined) return isWritten(val) && typeof repetir === 'number' ? 'repeated' : 'other';
	if (Array.isArray(val)) return val.every(isWritten) ? 'list' : 'other';
	const word = (Object.keys(WORDS) as WordKind[]).find((kind) => WORDS[kind] === val);
	return word ?? (val === undefined || val === null || isWritten(val) ? 'formula' : 'other');
}

export interface Slot {
	path: Path;
	/** As the person reads it. */
	formula: string;
}
/** A formula as text; a number exactly as written: 2.0. */
const written = (json: JsonDocument, path: Path) => {
	const value = valueAt(json, path);
	return typeof value === 'string' ? value : typeof value === 'number' ? json.slice(path)! : '';
};
/** The formulas a column shows: one, or one for each line. */
export function slotsOf(json: JsonDocument, item: ColumnItem): Slot[] {
	if (isWord(item.kind) || item.kind === 'other') return [];
	const val = [...item.path, 'val'];
	const paths = item.kind === 'list' ? (item.values.val as unknown[]).map((_, index) => [...val, index]) : [val];
	return paths.map((path) => ({ path, formula: written(json, path) }));
}

/** A column that has no "val" yet gets one. */
export function setSlot(json: JsonDocument, path: Path, formula: string): string {
	// What was a number stays one while it is one.
	const isNumber = typeof valueAt(json, path) === 'number' && /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(formula);
	const text = isNumber ? formula : JSON.stringify(formula);
	return typeof path.at(-1) === 'number' ? json.replace(path, text) : json.setKey(path.slice(0, -1), String(path.at(-1)), text);
}
/** "Em negrito", "Com spoiler", the tie-breaker: emptied, the setting goes away. */
export const setOptional = (json: JsonDocument, path: Path, formula: string) => (formula === '' ? json.remove(path) : setSlot(json, path, formula));

export const addLine = (json: JsonDocument, item: ColumnItem) => json.insertItem([...item.path, 'val'], (item.values.val as unknown[]).length, '""');

const PLACEHOLDER = '{n}';
/**
 * Shows something else in the column. What was written goes along as far as it
 * can: a formula becomes the first line, and lines that only differ in their
 * number, $T_1, $T_2..., become one with {n}.
 */
export function setKind(json: JsonDocument, item: ColumnItem, kind: ColumnKind): string {
	if (kind === item.kind) return json.text;
	const formulas = slotsOf(json, item).map((slot) => slot.formula);
	const times = Number(item.values.repetir) || 0;
	const lines = item.kind === 'repeated' ? Array.from({ length: Math.min(Math.max(times, 1), 20) }, (_, index) => formulas[0].replaceAll(PLACEHOLDER, String(index + 1))) : formulas;
	const put = (val: string, repeat: number | null) => {
		const next = readJson(json.setKey(item.path, 'val', val));
		return setSetting(next, item.path, 'repetir', repeat === null ? null : String(repeat));
	};
	if (isWord(kind)) return put(JSON.stringify(WORDS[kind]), null);
	if (kind === 'formula') return put(JSON.stringify(lines[0] ?? ''), null);
	if (kind === 'list') return put(`[${(lines.length === 0 ? [''] : lines).map((line) => JSON.stringify(line)).join(', ')}]`, null);
	return put(JSON.stringify((lines[0] || '$T_1').replace(/(\$\w*?_)1(?!\w)/g, `$1${PLACEHOLDER}`)), Math.max(lines.length, 2));
}
/** Whether setKind() would leave lines behind. */
export const losesLines = (json: JsonDocument, item: ColumnItem) => item.kind === 'repeated' || slotsOf(json, item).length > 1;

/** Titles are names here: two columns with the same one would show the same value. */
export function freeHeader(header: string, items: ColumnItem[]): string {
	const taken = new Set(items.map((item) => item.header));
	if (!taken.has(header)) return header;
	const start = header.replace(/ \d+$/, '');
	for (let next = 2; ; next++) if (!taken.has(`${start} ${next}`)) return `${start} ${next}`;
}

export const insertColumn = (json: JsonDocument, after: Path | null, column: string) => insertAfter(json, after, column, 'colunas');
export const newColumn = (items: ColumnItem[]) => `{"header": ${JSON.stringify(freeHeader('Coluna nova', items))}, "val": ""}`;
export function duplicateColumn(json: JsonDocument, item: ColumnItem, items: ColumnItem[]): { text: string; path: Path } {
	const copy = readJson(json.slice(item.path)!);
	return insertColumn(json, item.path, isObject(copy.value) ? copy.setKey([], 'header', JSON.stringify(freeHeader(item.header, items))) : copy.text);
}

/**
 * Another title, and with `alsoHere` whatever in this resultado reads the old
 * one: the ranking, and the formulas the server said (ColumnUse). Awards are
 * never changed from here.
 */
export function renameColumn(json: JsonDocument, item: ColumnItem, to: string, use: ColumnUse | null, alsoHere: boolean): string {
	if (alsoHere && use !== null) {
		for (const { path, names } of use.formulas) {
			const text = valueAt(json, path);
			if (typeof text === 'string') json = readJson(json.replace(path, JSON.stringify(replaceNames(text, (name) => (names.includes(name) ? `$${to}` : null)))));
		}
		if (use.ranking) json = readJson(json.setKey([], 'pos', JSON.stringify(to)));
	}
	return json.setKey(item.path, 'header', JSON.stringify(to));
}

/** What a column has that only the JSON shows, with what to say about it. */
export function hiddenSettings(item: ColumnItem): { path: Path; what: string }[] {
	const SAID: Record<string, string> = {
		sort: '"sort" (como ordenar) só aparece no JSON.',
		size: '"size" (a largura) só aparece no JSON.',
		hidden: '"hidden" (esconder) só aparece no JSON.',
		val_api: '"val_api" (o valor para outros programas) só aparece no JSON.'
	};
	// "Em negrito" is asked only of a column with lines.
	const SHOWN = ['header', 'val', 'repetir', 'val_spoilers', ...(item.kind === 'list' || item.kind === 'repeated' ? ['highlight'] : [])];
	return Object.keys(item.values).filter((key) => !SHOWN.includes(key)).map((key) => ({ path: [...item.path, key], what: SAID[key] ?? `"${key}" só aparece no JSON.` }));
}
/** The same, of the resultado itself. */
export function hiddenOfResultado(json: JsonDocument): { path: Path; what: string }[] {
	const SHOWN = ['colunas', 'pos', 'pos_order', 'tiebreak', 'filter', 'type'];
	return json.names([]).filter((key) => !SHOWN.includes(key)).map((key) => ({ path: [key], what: key === 'authorized_users' ? 'Quem vê os valores com spoiler (authorized_users) só aparece no JSON.' : `"${key}" só aparece no JSON.` }));
}

/** Whether a problem's path is in this column. */
export const isInColumn = (path: Path, item: ColumnItem) => `${keyOf(path)}/`.startsWith(`${keyOf(item.path)}/`);

// ---- What uses a column --------------------------------------------------------------

/** The awards that would lose this column, and how many of their categories. */
export const awardsReading = (awards: AwardUse[], header: string) =>
	awards.map(({ name, categories }) => ({ name, categories: categories.filter((category) => category.headers.includes(header)).length })).filter((award) => award.categories > 0);

// ---- Names in a formula --------------------------------------------------------------

/**
 * What a formula can read, by where it comes from. Without what any car has in
 * it: that could be a result still hidden, or of a prova the person may not see.
 */
export function namesFor(preview: ResultadoPreview | null, path: Path, provas: Map<string, string>): UsableNames[] {
	if (preview === null) return [];
	const columns = (preview.formulas.find((one) => keyOf(one.path) === keyOf(path.slice(0, 2)))?.columns ?? []).filter(isName);
	const own = preview.names.filter(({ name }) => isName(name) && !columns.includes(name));
	const givers = [...new Set(own.flatMap((one) => one.provas))];
	const shown = (list: typeof own, prova: string | null) =>
		list.map(({ name, help, provas: from }) => ({ name, help: from.length > 1 && prova !== null ? `${help === '' ? '' : `${help}. `}Também em ${from.filter((one) => one !== prova).join(', ')}: vale o de ${from.at(-1)}` : help, value: '' }));
	return [
		{ title: path[0] === 'tiebreak' ? 'Colunas' : 'Colunas à esquerda', names: columns.map((name) => ({ name, help: 'O que esta coluna mostra', value: '' })) },
		// Each name once: under the prova whose value counts.
		...givers.map((prova) => ({ title: `${prova} · ${provas.get(prova) ?? ''}`, names: shown(own.filter((one) => one.provas.at(-1) === prova), prova) })),
		{ title: 'Da equipe', names: shown(own.filter((one) => one.provas.length === 0), null) }
	].filter((group) => group.names.length > 0);
}
