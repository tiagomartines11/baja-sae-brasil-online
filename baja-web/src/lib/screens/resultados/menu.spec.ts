/*
 * Tests for menu.ts: the list of things a visitor can open for an event.
 *
 * `event` is a cut-down copy of the 26BR example in docs/results-api.md,
 * plus a tournament entry so that kind is covered too.
 */
import { describe, expect, it } from 'vitest';
import type { EventAnswer } from '#lib/api/types.ts';
import { buildMenu, defaultSelectionValue, labelForSelectionValue, parseSelectionValue } from './menu';

const event: EventAnswer = {
	event: { id: '26BR', name: 'x', title: 'x', year: 2026, type: 'Nacional', location: 'x', dates: 'x' },
	status: { default_event: true, finished: true, spoilers_active: false },
	resultados: [
		{ id: '26BR_SGE', name: 'Segurança Estática', group: 'Segurança', type: 'table', provas: ['SGE'] },
		{ id: '26BR_END', name: 'Enduro', group: 'Enduro', type: 'table', provas: ['END'] },
		{ id: '26BR_SPR', name: 'Super Prime', group: null, type: 'tournament', provas: ['SPR'] },
		{ id: '26BR_GER', name: 'Geral', group: null, type: 'table', provas: ['SGE', 'END'] }
	],
	provas: [
		{ id: 'SGE', name: 'Segurança Estática', status: 'final', lap_counted: false },
		{ id: 'END', name: 'Enduro', status: 'final', lap_counted: true }
	]
};

describe('buildMenu', () => {
	const menu = buildMenu(event);

	it('puts live races first, one per prova that has lap counting', () => {
		expect(menu[0]).toEqual({ title: 'Ao vivo', entries: [{ value: 'live:END', label: 'Enduro' }] });
	});

	it('keeps the organisers\' submenus, and gathers top-level entries under no title', () => {
		expect(menu.map((group) => group.title)).toEqual(['Ao vivo', 'Segurança', 'Enduro', null]);
		const topLevel = menu.find((group) => group.title === null);
		expect(topLevel?.entries.map((entry) => entry.label)).toEqual(['Super Prime', 'Geral']);
	});
});

describe('defaultSelectionValue (what opens when the address names nothing)', () => {
	it('is the overall standings, whose id ends in _GER', () => {
		expect(defaultSelectionValue(event)).toBe('r:26BR_GER');
	});

	it('is the first resultado when the event has no overall standings', () => {
		const withoutOverall = { ...event, resultados: event.resultados.slice(0, 2) };
		expect(defaultSelectionValue(withoutOverall)).toBe('r:26BR_SGE');
	});

	it('is nothing when the event has no resultados at all', () => {
		expect(defaultSelectionValue({ ...event, resultados: [] })).toBeNull();
	});
});

describe('parseSelectionValue (from the text in the address to what to fetch)', () => {
	it('reads a live race', () => {
		expect(parseSelectionValue('live:END', event)).toEqual({ kind: 'race', provaId: 'END' });
	});

	it('reads a results table', () => {
		expect(parseSelectionValue('r:26BR_GER', event)).toEqual({ kind: 'table', resultadoId: '26BR_GER' });
	});

	it('knows from the menu that a resultado is a tournament', () => {
		expect(parseSelectionValue('r:26BR_SPR', event)).toEqual({ kind: 'tournament', resultadoId: '26BR_SPR' });
	});

	it('treats a resultado that is not in the menu as a table', () => {
		// The API serves some resultados the organisers left out of the menu.
		expect(parseSelectionValue('r:26BR_XYZ', event)).toEqual({ kind: 'table', resultadoId: '26BR_XYZ' });
	});

	it('refuses text it does not understand', () => {
		expect(parseSelectionValue('nonsense', event)).toBeNull();
	});
});

describe('labelForSelectionValue (the heading above the table)', () => {
	const menu = buildMenu(event);

	it('uses the resultado\'s name', () => {
		expect(labelForSelectionValue('r:26BR_GER', menu)).toBe('Geral');
	});

	it('says "ao vivo" for a live race, so it is not confused with the table of the same name', () => {
		expect(labelForSelectionValue('live:END', menu)).toBe('Enduro ao vivo');
	});
});
