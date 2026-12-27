/**
 * The list of things a visitor can open for an event: each results table,
 * each tournament, and the live race of each lap-counted prova.
 *
 * A choice is written as a short text, used both in the page's address and in
 * the <select>:  "r:26BR_GER" is a resultado, "live:END" is a live race.
 */
import type { EventAnswer } from '#lib/api/types.ts';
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
 * What to open when the address names nothing: the overall standings (their
 * id ends in "_GER"), else the first resultado of the menu.
 */
export function defaultSelectionValue(event: EventAnswer): string | null {
	const overall = event.resultados.find((resultado) => resultado.id.endsWith('_GER'));
	const chosen = overall ?? event.resultados[0];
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

/** The name to show as the heading for a choice. */
export function labelForSelectionValue(value: string, menu: MenuGroup[]): string {
	for (const group of menu) {
		const entry = group.entries.find((candidate) => candidate.value === value);
		if (entry) return group.title === LIVE_GROUP_TITLE ? `${entry.label} ao vivo` : entry.label;
	}
	return 'Resultado';
}
