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
import { isCurrentSection, siteLinks, type SiteLink } from './navigation';

const SITE_LINKS = siteLinks(
	[
		{ label: 'Início', address: '/' },
		{ label: 'Resultados', address: '/resultados' },
		{ label: 'Voluntários', address: '/voluntarios' },
		{ label: 'Fórum', address: { siblingSite: 'forum' } },
		{ label: 'Certificados', address: { siblingSite: 'certificado' } }
	],
	{ protocol: 'https:', hostname: 'app.example.test' }
);

/** Finds one of the bar's links by the text it shows. */
function linkNamed(label: string): SiteLink {
	const link = SITE_LINKS.find((candidate) => candidate.label === label);
	if (!link) throw new Error(`There is no link named ${label}`);
	return link;
}

describe('siteLinks (the sections in the bar)', () => {
	it('lists the sections of the site\'s settings, in the same order', () => {
		expect(SITE_LINKS.map((link) => link.label)).toEqual(['Início', 'Resultados', 'Voluntários', 'Fórum', 'Certificados']);
	});

	it('sends the forum link to the forum site', () => {
		expect(linkNamed('Fórum').address).toBe('https://forum.example.test');
		expect(linkNamed('Fórum').isAnotherSite).toBe(true);
	});

	it('sends the certificates link to the certificates of the same domain', () => {
		// On staging it must open staging's certificates, not the real ones.
		expect(linkNamed('Certificados').address).toBe('https://certificado.example.test');
		expect(linkNamed('Certificados').isAnotherSite).toBe(true);
	});

	it('links to one page of another site, on the same domain', () => {
		// The notifications are a page of the old results site. On staging it
		// must open staging's.
		const broadcast = siteLinks([{ label: 'Transmissão', address: { siblingSite: 'resultados', path: '/overlay.php' } }], {
			protocol: 'https:',
			hostname: 'app.example.test'
		});
		expect(broadcast).toEqual([{ label: 'Transmissão', address: 'https://resultados.example.test/overlay.php', isAnotherSite: true }]);
	});

	it('knows that an address starting with /ir/ leads to another site', () => {
		// Fórmula's forum has another address in each environment, so the page
		// links to /ir/forum and the server sends the visitor on.
		expect(siteLinks([{ label: 'Fórum', address: '/ir/forum' }], null)).toEqual([
			{ label: 'Fórum', address: '/ir/forum', isAnotherSite: true }
		]);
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
