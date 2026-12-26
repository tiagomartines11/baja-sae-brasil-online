/**
 * The list of things a visitor can open for an event: each results table,
 * each tournament, and the live race of each lap-counted prova.
 *
 * A choice is written as a short text, used both in the page's address and in
 * the <select>:  "r:26BR_GER" is a resultado, "live:END" is a live race.
 */
import type { EventAnswer, ResultadoSummary } from '#lib/api/types.ts';
import { cleanName } from './formatting';

export type Selection =
	| { kind: 'table' | 'tournament'; resultadoId: string }
	| { kind: 'race'; provaId: string };

export interface MenuEntry {
	value: string;
	label: string;
}

export interface MenuGroup {
	/** Submenu title, or null for entries at the top level. */
	title: string | null;
	entries: MenuEntry[];
}

/** A results table shown in the menu's group, on the page of a team. */
export interface TeamProva {
	resultadoId: string;
	name: string;
}

export interface TeamProvaGroup {
	title: string | null;
	provas: TeamProva[];
}

/**
 * The groups that matter to one team: without the classes it did not run in,
 * where it would have nothing but dashes.
 *
 * A team found in no class (it did not take part) keeps every group: hiding
 * them all would look like an error.
 *
 * @param hasRows whether the team is in a table
 */
export function groupsOfTeam(
	groups: TeamProvaGroup[],
	classes: string[],
	hasRows: (resultadoId: string) => boolean
): TeamProvaGroup[] {
	const isClass = (group: TeamProvaGroup) => group.title !== null && classes.includes(group.title);
	const ranIn = (group: TeamProvaGroup) => group.provas.some((prova) => hasRows(prova.resultadoId));
	if (!groups.some((group) => isClass(group) && ranIn(group))) return groups;
	return groups.filter((group) => !isClass(group) || ranIn(group));
}

const LIVE_GROUP_TITLE = 'Ao vivo';

/** Groups the event's menu the way the organisers arranged it, live races first. */
export function buildMenu(event: EventAnswer): MenuGroup[] {
	const groups: MenuGroup[] = [];
	const groupByTitle = new Map<string | null, MenuGroup>();

	function addEntry(title: string | null, entry: MenuEntry) {
		let group = groupByTitle.get(title);
		if (!group) {
			group = { title, entries: [] };
			groupByTitle.set(title, group);
			groups.push(group);
		}
		group.entries.push(entry);
	}

	for (const prova of event.provas) {
		if (prova.lap_counted) {
			addEntry(LIVE_GROUP_TITLE, { value: `live:${prova.id}`, label: cleanName(prova.name) });
		}
	}
	for (const resultado of event.resultados) {
		addEntry(resultado.group, { value: `r:${resultado.id}`, label: cleanName(resultado.name) });
	}
	return groups;
}

/**
 * The overall standings of an event: one, or one for each class.
 *
 * @param endings how their ids end on this site: "GER" for 26BR_GER (src/lib/sites/)
 */
export function overallResultados(event: EventAnswer, endings: string[]): ResultadoSummary[] {
	return event.resultados.filter((resultado) => endings.some((ending) => resultado.id.endsWith(`_${ending}`)));
}

/**
 * The classes of an event, such as "Combustão" and "Elétrico": cars that
 * compete apart, each class with its own provas and overall standings. In the
 * menu, a class is a group with overall standings of its own.
 *
 * Empty for an event with a single overall, as all of Baja's: then no group is
 * a class, and nothing on the page speaks of classes.
 */
export function classNames(event: EventAnswer, endings: string[]): string[] {
	const overall = overallResultados(event, endings);
	return overall.length < 2 ? [] : overall.flatMap((resultado) => resultado.group ?? []);
}

/**
 * What to open when the address names nothing: the (first) overall standings,
 * else the first resultado of the menu.
 */
export function defaultSelectionValue(event: EventAnswer, endings: string[]): string | null {
	const chosen = overallResultados(event, endings)[0] ?? event.resultados[0];
	return chosen ? `r:${chosen.id}` : null;
}

/**
 * Turns a choice text back into what to fetch.
 * A resultado not in the menu is still allowed (the API serves some that the
 * organisers left out of the menu) and is treated as a table.
 */
export function parseSelectionValue(value: string, event: EventAnswer): Selection | null {
	if (value.startsWith('live:')) return { kind: 'race', provaId: value.slice(5) };
	if (value.startsWith('r:')) {
		const resultadoId = value.slice(2);
		const listed = event.resultados.find((resultado) => resultado.id === resultadoId);
		return { kind: listed?.type === 'tournament' ? 'tournament' : 'table', resultadoId };
	}
	return null;
}

/** A resultado's name with its class, unless the name already says it: "Skid Pad - Elétrico". */
export function nameWithClass(name: string, className: string): string {
	return name.includes(className) ? name : `${name} - ${className}`;
}

/**
 * The name to show as the heading for a choice.
 *
 * @param classes classNames(): both classes have a "Skid Pad", so the heading says which one it is
 */
export function labelForSelectionValue(value: string, menu: MenuGroup[], classes: string[] = []): string {
	for (const group of menu) {
		const entry = group.entries.find((candidate) => candidate.value === value);
		if (!entry) continue;
		if (group.title === LIVE_GROUP_TITLE) return `${entry.label} ao vivo`;
		return group.title !== null && classes.includes(group.title) ? nameWithClass(entry.label, group.title) : entry.label;
	}
	return 'Resultado';
}
