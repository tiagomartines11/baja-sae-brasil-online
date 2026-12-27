/*
 * Tests for eventProblems.ts: an address that names an event this site cannot show.
 *
 * The situation: two competitions, each with its own site, and events whose
 * codes look alike (26BR, 26FO). People send each other links and type codes
 * by hand, so sooner or later somebody opens one's event on the other's site.
 * They must find out where the event is, and never see it under the wrong logo.
 *
 * The sites here are invented, so that a change in the real settings
 * (src/lib/sites/) does not change what these tests check.
 */
import { describe, expect, it } from 'vitest';
import type { EventAnswer } from '#lib/api/types.ts';
import { eventOfAnotherProgram, unknownEvent } from './eventProblems';

/** As Baja's: its API opens every program's events. */
const boats = {
	name: 'Barcos',
	program: 'BOATS',
	otherSites: { KITES: { name: 'Pipas', address: '/ir/pipas' } },
	refusesOtherPrograms: false,
	fallbackEventId: '26BO'
};
/** As Fórmula's: its API answers "no such event" for the others'. */
const kites = {
	name: 'Pipas',
	program: 'KITES',
	otherSites: { BOATS: { name: 'Barcos', address: '/ir/barcos' } },
	refusesOtherPrograms: true,
	fallbackEventId: '26KI'
};

function eventOf(program: EventAnswer['event']['program']): EventAnswer {
	return {
		event: { id: '97XX', name: 'x', title: 'x', year: 2097, type: 'Nacional', program, location: null, dates: null },
		status: { default_event: false, finished: true, spoilers_active: false },
		resultados: [],
		provas: []
	};
}

describe('eventOfAnotherProgram (the API gave us the event, but it is not ours)', () => {
	it('says whose it is and links to the same event on the right site', () => {
		const problem = eventOfAnotherProgram(eventOf({ id: 'KITES', name: 'Pipas', site: 'KITES' }), boats);
		expect(problem?.title).toContain('Pipas');
		expect(problem?.links).toEqual([{ label: 'Pipas', address: '/ir/pipas?evt=97XX' }]);
	});

	it('has nothing to say about an event of this site, or of a region of it', () => {
		// "site" is the program at the top. A regional event is of the program
		// BOATS_SOUTH, and its site is BOATS.
		expect(eventOfAnotherProgram(eventOf({ id: 'BOATS_SOUTH', name: 'Sul', site: 'BOATS' }), boats)).toBeNull();
	});

	it('still refuses an event of a competition that has no site', () => {
		const problem = eventOfAnotherProgram(eventOf({ id: 'PLANES', name: 'Aviões', site: 'PLANES' }), boats);
		expect(problem).not.toBeNull();
		expect(problem?.links).toEqual([]);
	});

	it('shows the event when the answer does not say whose it is', () => {
		// An answer kept by a cache from before the API said it: ours, then.
		expect(eventOfAnotherProgram(eventOf(undefined), boats)).toBeNull();
	});
});

describe('unknownEvent (the API says there is no such event)', () => {
	it('offers the other sites where the API only knows its own events', () => {
		expect(unknownEvent('26BO', kites).links).toEqual([{ label: 'Barcos', address: '/ir/barcos?evt=26BO' }]);
	});

	it('offers none where the API knows them all: the event is nowhere', () => {
		const problem = unknownEvent('99ZZ', boats);
		expect(problem.links).toEqual([]);
		expect(problem.text).toContain('26BO');
	});
});
