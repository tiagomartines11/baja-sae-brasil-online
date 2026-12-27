/*
 * Tests for eventsMenu.ts: the list of events to switch between.
 *
 * The entries below are copied from a real answer of eventos.php (November
 * 2026), cut down to the fields the page uses.
 */
import { describe, expect, it } from 'vitest';
import type { EventListEntry } from '#lib/api/types.ts';
import { buildEventsMenu, defaultEventId, shortEventLabel } from './eventsMenu';

function entry(id: string, year: number, type: string, isDefault = false, listed = true): EventListEntry {
	return {
		event: { id, name: `name of ${id}`, title: `title of ${id}`, year, type, listed },
		status: { default_event: isDefault, finished: true, spoilers_active: false }
	};
}

const events: EventListEntry[] = [
	entry('26BR', 2026, 'Nacional'),
	entry('26SE', 2026, 'Sudeste'),
	entry('26SU', 2026, 'Sul', true), // the site's default event
	entry('25BR', 2025, 'Nacional'),
	entry('06NE', 2006, 'Nordeste')
];

/** Baja's regional stages (src/lib/sites/baja.ts). */
const STAGES = ['Sudeste', 'Nordeste', 'Sul'];

describe('shortEventLabel', () => {
	it('never says "Etapa" on a site whose competition has no stages', () => {
		// Fórmula has one event a year. "Etapa" would promise others.
		expect(shortEventLabel('Sul', [])).toBe('Sul');
	});

	it('calls the regional events "Etapa ..."', () => {
		expect(shortEventLabel('Sudeste', STAGES)).toBe('Etapa Sudeste');
		expect(shortEventLabel('Sul', STAGES)).toBe('Etapa Sul');
	});

	it('leaves other kinds as they are', () => {
		expect(shortEventLabel('Nacional', STAGES)).toBe('Nacional');
		// A kind the page has never seen, such as another SAE program's.
		expect(shortEventLabel('Fórmula', STAGES)).toBe('Fórmula');
	});
});

describe('buildEventsMenu', () => {
	it('groups events by year, in the order the API sends them (newest first)', () => {
		const menu = buildEventsMenu(events, STAGES);
		expect(menu.map((year) => year.year)).toEqual([2026, 2025, 2006]);
		expect(menu[0].entries).toEqual([
			{ eventId: '26BR', label: 'Nacional' },
			{ eventId: '26SE', label: 'Etapa Sudeste' },
			{ eventId: '26SU', label: 'Etapa Sul' }
		]);
	});

	it('leaves out events the organisers keep unlisted', () => {
		const notListed = false;
		const withHiddenEvent = [...events, entry('00NE', 2000, 'Nordeste', false, notListed)];
		const allIds = buildEventsMenu(withHiddenEvent, STAGES).flatMap((year) => year.entries.map((e) => e.eventId));
		expect(allIds).not.toContain('00NE');
	});
});

describe('defaultEventId (the event opened when the address names none)', () => {
	it('is the event marked as the site\'s default', () => {
		expect(defaultEventId(events)).toBe('26SU');
	});

	it('is the newest event when none is marked', () => {
		const noneMarked = events.map((e) => entry(e.event.id, e.event.year, e.event.type));
		expect(defaultEventId(noneMarked)).toBe('26BR');
	});

	it('is nothing for an empty list', () => {
		expect(defaultEventId([])).toBeNull();
	});
});
