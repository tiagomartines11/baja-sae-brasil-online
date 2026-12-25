/*
 * Tests for navigation.ts: the links of the bar at the top of every page.
 *
 * How to read a test file, if you have never seen one:
 *  - "describe" names the thing being tested and groups its tests.
 *  - "it" is one test: a sentence saying what should happen, then the code that checks it.
 *  - "expect(a).toBe(b)" fails the test when a is not equal to b.
 * Run them all with:  npm test
 */
import { describe, expect, it } from 'vitest';
import { addressFrontPageSendsTo, isCurrentSection, siteLinks, type SiteLink } from './navigation';

const SITE_LINKS = siteLinks('https://forum.example.test');

/** Finds one of the bar's links by the text it shows. */
function linkNamed(label: string): SiteLink {
	const link = SITE_LINKS.find((candidate) => candidate.label === label);
	if (!link) throw new Error(`There is no link named ${label}`);
	return link;
}

describe('siteLinks (the sections in the bar)', () => {
	it('lists the front page, the results and the forum, in that order', () => {
		expect(SITE_LINKS.map((link) => link.label)).toEqual(['Início', 'Resultados', 'Fórum']);
	});

	it('sends the forum link to the forum site', () => {
		expect(linkNamed('Fórum').address).toBe('https://forum.example.test');
		expect(linkNamed('Fórum').isAnotherSite).toBe(true);
	});
});

describe('isCurrentSection (which link the bar marks as "you are here")', () => {
	it('marks Resultados on the results page', () => {
		expect(isCurrentSection(linkNamed('Resultados'), '/resultados')).toBe(true);
	});

	it('still marks Resultados when the address ends with a slash', () => {
		// Some servers add a "/" at the end of an address. It is the same page.
		expect(isCurrentSection(linkNamed('Resultados'), '/resultados/')).toBe(true);
	});

	it('marks Resultados on a page under it', () => {
		// No such page exists yet; when one does, it belongs to the same section.
		expect(isCurrentSection(linkNamed('Resultados'), '/resultados/equipe')).toBe(true);
	});

	it('does not mark Resultados on a different page whose name merely starts the same', () => {
		expect(isCurrentSection(linkNamed('Resultados'), '/resultados-antigos')).toBe(false);
	});

	it('marks Início only on the front page itself', () => {
		expect(isCurrentSection(linkNamed('Início'), '/')).toBe(true);
		// Every path starts with "/", so without care Início would be marked everywhere.
		expect(isCurrentSection(linkNamed('Início'), '/resultados')).toBe(false);
	});

	it('never marks the forum, which is another site', () => {
		expect(isCurrentSection(linkNamed('Fórum'), '/')).toBe(false);
		expect(isCurrentSection(linkNamed('Fórum'), '/resultados')).toBe(false);
	});
});

describe('addressFrontPageSendsTo (the front page does not exist yet and sends visitors on)', () => {
	it('sends a visitor of the bare front page to the results', () => {
		expect(addressFrontPageSendsTo('')).toBe('/resultados');
	});

	it('keeps the rest of the address, so links shared before the move still open the same result', () => {
		// Before, results lived on the front page: "/?evt=26BR&r=26BR_GER".
		expect(addressFrontPageSendsTo('?evt=26BR&r=26BR_GER')).toBe('/resultados?evt=26BR&r=26BR_GER');
	});
});
