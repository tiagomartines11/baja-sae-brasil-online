/*
 * Tests for siblingSites.ts: finding the forum and the judge area.
 *
 * The situation: the same built files run on three domains. If a link to the
 * forum had the production domain written in it, somebody testing on staging
 * would end up logging in on the real forum without noticing.
 */
import { describe, expect, it } from 'vitest';
import { siblingSite } from './siblingSites';

describe('siblingSite', () => {
	it('stays on the domain the page is on', () => {
		expect(siblingSite('forum', { protocol: 'https:', hostname: 'app.example.test' })).toBe(
			'https://forum.example.test'
		);
	});

	it('keeps http in development, where there is no certificate', () => {
		expect(siblingSite('juiz', { protocol: 'http:', hostname: 'app.baja.local' })).toBe('http://juiz.baja.local');
	});

	it('uses the public sites when the page is not on an "app." address', () => {
		// "npm run dev" runs on localhost, which has no forum of its own.
		expect(siblingSite('forum', { protocol: 'http:', hostname: 'localhost' })).toBe(
			'https://forum.bajasaebrasil.net'
		);
	});

	it('uses the public sites while the pages are being built, when there is no browser', () => {
		expect(siblingSite('forum', null)).toBe('https://forum.bajasaebrasil.net');
	});
});
