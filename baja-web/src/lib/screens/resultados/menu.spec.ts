/*
 * Tests for menu.ts: the list of things a visitor can open for an event.
 *
 * `event` is a cut-down copy of the 26BR example in docs/results-api.md,
 * plus a tournament entry so that kind is covered too.
 */
import { describe, expect, it } from 'vitest';
import type { EventAnswer } from '#lib/api/types.ts';
import {
	buildMenu,
	classNames,
	defaultSelectionValue,
	groupsOfTeam,
	labelForSelectionValue,
	parseSelectionValue
} from './menu';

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

/** How the ids of overall standings end, on each site (src/lib/sites/). */
const ONE_OVERALL = ['GER'];
const ONE_PER_CLASS = ['GEC', 'GEE'];

/**
 * An invented Fórmula event. Combustion and electric cars compete apart, in
 * the same event: each class has its own Skid Pad and its own overall.
 */
const eventWithClasses: EventAnswer = {
	...event,
	resultados: [
		{ id: '97FO_GEC', name: 'Geral - Combustão', group: 'Combustão', type: 'table', provas: ['SKC'] },
		{ id: '97FO_SKC', name: 'Skid Pad', group: 'Combustão', type: 'table', provas: ['SKC'] },
		{ id: '97FO_GEE', name: 'Geral - Elétrico', group: 'Elétrico', type: 'table', provas: ['SKE'] },
		{ id: '97FO_SKE', name: 'Skid Pad', group: 'Elétrico', type: 'table', provas: ['SKE'] }
	],
	provas: []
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
		expect(defaultSelectionValue(event, ONE_OVERALL)).toBe('r:26BR_GER');
	});

	it('is the first overall when each class has its own', () => {
		expect(defaultSelectionValue(eventWithClasses, ONE_PER_CLASS)).toBe('r:97FO_GEC');
	});

	it('is the first resultado when the event has no overall standings', () => {
		const withoutOverall = { ...event, resultados: event.resultados.slice(0, 2) };
		expect(defaultSelectionValue(withoutOverall, ONE_OVERALL)).toBe('r:26BR_SGE');
	});

	it('is nothing when the event has no resultados at all', () => {
		expect(defaultSelectionValue({ ...event, resultados: [] }, ONE_OVERALL)).toBeNull();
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

	it('adds the class, because both classes have a prova of the same name', () => {
		// Two tables headed just "Skid Pad" could not be told apart.
		const classes = classNames(eventWithClasses, ONE_PER_CLASS);
		const label = (value: string) => labelForSelectionValue(value, buildMenu(eventWithClasses), classes);
		expect(label('r:97FO_SKC')).toBe('Skid Pad - Combustão');
		expect(label('r:97FO_SKE')).toBe('Skid Pad - Elétrico');
	});

	it('does not repeat a class the name already says', () => {
		const classes = classNames(eventWithClasses, ONE_PER_CLASS);
		expect(labelForSelectionValue('r:97FO_GEE', buildMenu(eventWithClasses), classes)).toBe('Geral - Elétrico');
	});
});

describe('classNames (which groups of the menu are classes)', () => {
	it('is each group with overall standings of its own', () => {
		expect(classNames(eventWithClasses, ONE_PER_CLASS)).toEqual(['Combustão', 'Elétrico']);
	});

	it('is nothing for an event with a single overall, as every Baja event', () => {
		// "Segurança" and "Enduro" are groups of provas that every team runs.
		expect(classNames(event, ONE_OVERALL)).toEqual([]);
	});
});

describe('groupsOfTeam (what the page of one team lists)', () => {
	const groups = [
		{ title: 'Combustão', provas: [{ resultadoId: '97FO_GEC', name: 'Geral' }, { resultadoId: '97FO_SKC', name: 'Skid Pad' }] },
		{ title: 'Elétrico', provas: [{ resultadoId: '97FO_GEE', name: 'Geral' }, { resultadoId: '97FO_SKE', name: 'Skid Pad' }] },
		{ title: null, provas: [{ resultadoId: '97FO_PRE', name: 'Prêmios' }] }
	];
	const classes = ['Combustão', 'Elétrico'];
	/** The team is in these tables and in no other. */
	const isIn = (...ids: string[]) => (id: string) => ids.includes(id);

	it('leaves out the class the team did not run in', () => {
		const titles = groupsOfTeam(groups, classes, isIn('97FO_GEE')).map((group) => group.title);
		// The group with no title is not a class, so it stays.
		expect(titles).toEqual(['Elétrico', null]);
	});

	it('keeps a prova the team did not run, in its own class', () => {
		// The dash there says something: the class ran it and this team did not.
		expect(groupsOfTeam(groups, classes, isIn('97FO_GEE'))[0].provas).toHaveLength(2);
	});

	it('keeps everything when the team is in no class', () => {
		expect(groupsOfTeam(groups, classes, isIn('97FO_PRE'))).toEqual(groups);
	});

	it('keeps everything in an event without classes', () => {
		expect(groupsOfTeam(groups, [], isIn('97FO_GEE'))).toEqual(groups);
	});
});
