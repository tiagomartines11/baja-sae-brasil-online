/*
 * Tests for loginTrip.ts: where the person ends up after logging in.
 *
 * The situation: a judge opens a link, has to log in first, and then expects
 * the page of the link. The address of that page travels in the login page's
 * own address (/entrar?para=...), which anybody can write. So a false link
 * could use OUR login page to deliver the judge to somebody else's site.
 */
import { describe, expect, it } from 'vitest';
import { loginAddress, pathInsideTheApp, tripFromAddress } from './loginTrip';

describe('pathInsideTheApp', () => {
	it.each(['/', '/resultados', '/resultados?evt=26BR&r=26BR_GER', '/?evt=26BR'])('keeps a page of the app: %s', (path) => {
		expect(pathInsideTheApp(path)).toBe(path);
	});

	it.each([
		['nothing', null],
		['an empty text', ''],
		['another site', 'https://site-falso.example/'],
		['another site without the scheme', '//site-falso.example/'],
		['a page of another site, without the scheme', '//site-falso.example/entre'],
		['a backslash, which browsers read as a slash', '/\\site-falso.example/'],
		['a line break, which browsers skip', '/\n/site-falso.example/'],
		['two slashes hidden behind a dot', '/.//site-falso.example/'],
		['a script', 'javascript:alert(1)'],
		['a word', 'resultados'],
		['the login page itself, which would go in circles', '/entrar?para=/entrar'],
		['the page the forum returns to', '/entrar/retorno'],
		['the API, which is not a page', '/api/app/session']
	])('goes to the front page instead for %s', (_, text) => {
		expect(pathInsideTheApp(text)).toBe('/');
	});

	it('does not confuse a page whose name merely starts the same', () => {
		expect(pathInsideTheApp('/entrares')).toBe('/entrares');
	});
});

describe('loginAddress and tripFromAddress', () => {
	it('come back to the same page, with everything after the "?"', () => {
		const address = loginAddress('/resultados?evt=26BR&r=26BR_GER');
		expect(address).toBe('/entrar?para=%2Fresultados%3Fevt%3D26BR%26r%3D26BR_GER');
		const trip = tripFromAddress(new URL(address, 'https://app.example.test').searchParams);
		expect(trip).toEqual({ wanted: '/resultados?evt=26BR&r=26BR_GER', isSecondWindow: false });
	});

	it('keep the address short for the front page', () => {
		expect(loginAddress('/')).toBe('/entrar');
	});

	it('recognise the second window', () => {
		expect(tripFromAddress(new URLSearchParams('janela=1')).isSecondWindow).toBe(true);
	});
});
