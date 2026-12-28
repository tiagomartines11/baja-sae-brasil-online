/**
 * The text of a config, read so that ONE part of it can be changed and every
 * other character stays as it was typed: spaces, order, "2.0", and keys this
 * editor knows nothing about.
 *
 *     const json = readJson('{ "inputs": [], "nota": 2.0 }');
 *     json.setKey([], 'inputs', '[1]');   // '{ "inputs": [1], "nota": 2.0 }'
 *
 * Every change gives the new text back; read it again to go on. What is put
 * in is JSON already written, so that a number stays as the person typed it.
 *
 * The server reads the same grammar (JsonText.php) and is who explains a
 * mistake. Here only the line matters. Both are tested with the same texts:
 * baja-php/tests/fixtures/json-text-cases.json.
 */

export type Path = readonly (string | number)[];

interface Place {
	/** Where the part begins: its key, or its value in a list. */
	label: number;
	start: number;
	end: number;
}

/** Deeper than any config, and the same number as JsonText.php. */
const MOST_DEPTH = 60;
const TEXT = /"(?:[^"\\\x00-\x1F]|\\(?:["\\/bfnrt]|u[0-9a-fA-F]{4}))*"/y; // eslint-disable-line no-control-regex
const PLAIN = /-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?(?![\w.])|(?:true|false|null)(?!\w)/y;

const keyOf = (path: Path) => JSON.stringify(path.map(String));

/** The JSON cannot be read from this point on. */
class Mistake extends Error {
	readonly at: number;
	constructor(at: number) {
		super();
		this.at = at;
	}
}

export class JsonDocument {
	readonly text: string;
	/** What JSON.parse() gives; undefined when there is an error, or the text is blank. */
	readonly value: unknown;
	/** The line of the first mistake in the JSON. */
	readonly errorLine: number | null = null;
	/** Keys written twice in the same object: which of the two would a change be about? */
	readonly duplicates: readonly { name: string; line: number }[] = [];

	#places = new Map<string, Place>();
	#under = new Map<string, Path[]>();
	#twice: { name: string; line: number }[] = [];
	#at = 0;

	constructor(text: string) {
		this.text = text;
		try {
			this.#space();
			if (this.#at === text.length) return;
			this.#value([], this.#at);
			this.#space();
			if (this.#at < text.length) throw new Mistake(this.#at);
			this.value = JSON.parse(text);
			this.duplicates = this.#twice;
		} catch (cause) {
			if (!(cause instanceof Mistake)) throw cause;
			this.errorLine = this.#lineAt(cause.at);
			this.#places.clear();
			this.#under.clear();
		}
	}

	/** Whether its parts can be changed one by one. */
	get isEditable(): boolean {
		return this.value !== undefined && this.duplicates.length === 0;
	}

	has(path: Path): boolean {
		return this.#places.has(keyOf(path));
	}

	/** The line of a part, or of the closest one around it. */
	line(path: Path): number | null {
		for (let length = path.length; length >= 0; length--) {
			const place = this.#places.get(keyOf(path.slice(0, length)));
			if (place) return this.#lineAt(place.label);
		}
		return null;
	}

	/** The keys of an object, in the order of the text. JSON.parse() would put "1" before "A". */
	names(object: Path): string[] {
		const value = this.slice(object);
		return value?.startsWith('{') ? this.#children(object).map((child) => String(child.at(-1))) : [];
	}

	/** A value exactly as written; null when it is not there. */
	slice(path: Path): string | null {
		const place = this.#places.get(keyOf(path));
		return place ? this.text.slice(place.start, place.end) : null;
	}

	// --- Changes: each gives the whole new text ---------------------------------

	replace(path: Path, json: string): string {
		const { start, end } = this.#place(path);
		return this.#put(start, end, json);
	}

	/** Changes a key's value, or adds the key at the end of the object. */
	setKey(object: Path, name: string, json: string): string {
		const path = [...object, name];
		return this.has(path) ? this.replace(path, json) : this.#insert(object, this.#children(object).length, `${JSON.stringify(name)}: ${json}`);
	}

	/** The key's name only; its value and its place stay. */
	renameKey(path: Path, name: string): string {
		const { label } = this.#place(path);
		TEXT.lastIndex = label;
		return this.#put(label, label + (TEXT.exec(this.text)?.[0].length ?? 0), JSON.stringify(name));
	}

	insertItem(list: Path, index: number, json: string): string {
		return this.#insert(list, index, json);
	}

	/** Takes a key or an item out, with its comma. The text itself when it is not there. */
	remove(path: Path): string {
		if (!this.has(path)) return this.text;
		const parent = path.slice(0, -1);
		const siblings = this.#children(parent).map((child) => this.#place(child));
		const { label, end } = this.#place(path);
		const index = siblings.findIndex((one) => one.label === label);
		if (siblings.length === 1) {
			const around = this.#place(parent);
			return this.#put(around.start + 1, around.end - 1, '');
		}
		return index < siblings.length - 1 ? this.#put(label, siblings[index + 1].label, '') : this.#put(siblings[index - 1].end, end, '');
	}

	/** Puts an item of a list in another place. The spaces between the items stay where they are. */
	moveItem(list: Path, from: number, to: number): string {
		const places = this.#children(list).map((child) => this.#place(child));
		if (from === to || !places[from] || !places[to]) return this.text;
		const items = places.map(({ start, end }) => this.text.slice(start, end));
		items.splice(to, 0, ...items.splice(from, 1));
		let text = this.text.slice(0, places[0].start);
		places.forEach(({ end }, index) => (text += items[index] + this.text.slice(end, places[index + 1]?.start ?? this.text.length)));
		return text;
	}

	#insert(parent: Path, index: number, part: string): string {
		const siblings = this.#children(parent).map((child) => this.#place(child));
		const { start, end } = this.#place(parent);
		if (siblings.length === 0) {
			const isOnOneLine = parent.length > 1 && !this.slice(parent.slice(0, -1))!.includes('\n');
			const indent = /^[ \t]*/.exec(this.text.slice(this.text.lastIndexOf('\n', start - 1) + 1))![0];
			return this.#put(start + 1, end - 1, isOnOneLine ? part : `\n${indent}  ${part}\n${indent}`);
		}
		// The same space as between the ones that are there.
		const between = siblings.length > 1 ? this.text.slice(siblings[0].end, siblings[1].label).replace(/^\s*,/, '') : this.text.slice(start + 1, siblings[0].label) || ' ';
		const separator = `,${between}`;
		if (index >= siblings.length) {
			const last = siblings[siblings.length - 1].end;
			return this.#put(last, last, separator + part);
		}
		const { label } = siblings[Math.max(0, index)];
		return this.#put(label, label, part + separator);
	}

	#put(start: number, end: number, piece: string): string {
		return this.text.slice(0, start) + piece + this.text.slice(end);
	}

	#place(path: Path): Place {
		const place = this.#places.get(keyOf(path));
		if (!place) throw new Error(`Not in the text: ${path.join(' › ')}`);
		return place;
	}

	#children(path: Path): Path[] {
		return this.#under.get(keyOf(path)) ?? [];
	}

	#lineAt(offset: number): number {
		return this.text.slice(0, offset).split('\n').length;
	}

	// --- The grammar ------------------------------------------------------------

	#value(path: Path, label: number) {
		if (path.length > MOST_DEPTH) throw new Mistake(this.#at);
		const start = this.#at;
		const next = this.text[start];
		if (next === '{' || next === '[') this.#container(path, next === '{');
		else if (next === '"') this.#text();
		else {
			PLAIN.lastIndex = start;
			const plain = PLAIN.exec(this.text);
			if (!plain) throw new Mistake(start);
			this.#at += plain[0].length;
		}
		this.#places.set(keyOf(path), { label, start, end: this.#at });
	}

	#container(path: Path, isObject: boolean) {
		const close = isObject ? '}' : ']';
		const children: Path[] = [];
		this.#under.set(keyOf(path), children);
		this.#at++;
		this.#space();
		if (this.text[this.#at] === close) {
			this.#at++;
			return;
		}
		const names = new Set<string>();
		for (let index = 0; ; index++) {
			const label = this.#at;
			let child: Path = [...path, index];
			if (isObject) {
				if (this.text[label] !== '"') throw new Mistake(label);
				const name = this.#text();
				child = [...path, name];
				if (names.has(name)) this.#twice.push({ name, line: this.#lineAt(label) });
				names.add(name);
				this.#space();
				if (this.text[this.#at] !== ':') throw new Mistake(this.#at);
				this.#at++;
				this.#space();
			}
			children.push(child);
			this.#value(child, label);
			this.#space();
			const next = this.text[this.#at];
			if (next !== close && next !== ',') throw new Mistake(this.#at);
			this.#at++;
			if (next === close) return;
			this.#space();
		}
	}

	#text(): string {
		TEXT.lastIndex = this.#at;
		const found = TEXT.exec(this.text);
		if (!found) throw new Mistake(this.#at);
		this.#at += found[0].length;
		return JSON.parse(found[0]);
	}

	#space() {
		while (' \t\r\n'.includes(this.text[this.#at] ?? 'x')) this.#at++;
	}
}

export const readJson = (text: string) => new JsonDocument(text);
