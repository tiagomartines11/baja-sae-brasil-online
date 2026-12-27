/*
 * Tests for the settings of each site (src/lib/sites/).
 *
 * The situation: the same code makes the site of several competitions. A
 * visitor of Fórmula's site who reads "Baja" somewhere, or gets a broken logo,
 * thinks they are in the wrong place. These tests find that before anybody
 * does. They read the files, without a browser.
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { SITES } from '../src/lib/sites/all.ts';
import { fillTemplate, siteNamed } from './prepareSite.ts';

/** The source files that can put text on a screen. */
function sourceFiles(): string[] {
	return readdirSync('src', { recursive: true, encoding: 'utf8' })
		.map((file) => join('src', file).replaceAll('\\', '/'))
		.filter((file) => /\.(svelte|ts|css|html)$/.test(file))
		.filter((file) => !file.startsWith('src/lib/sites/')) // the settings: the one place for names
		.filter((file) => !/\.spec\.ts$|\.d\.ts$/.test(file)); // tests, and generated types
}

/** The text without its comments. Those may name a competition: nobody but us reads them. */
function withoutComments(text: string): string {
	return text
		.replace(/<!--[\s\S]*?-->/g, '')
		.replace(/\/\*[\s\S]*?\*\//g, '')
		.replace(/(^|\s)\/\/.*$/gm, '$1'); // not the "//" inside "https://"
}

const COMPETITION = /baja|f[óo]rmula sae|fsae|sae brasil/i;

/** SAE BRASIL is also an association people join. This text is about that one, on every site. */
const ASSOCIATION = 'Associado à SAE BRASIL';

describe('the name of a competition', () => {
	it('is written in the settings of its site and nowhere else', () => {
		// To fix a failure: use site.name, from '#site', or add a setting.
		const found = sourceFiles().flatMap((file) =>
			withoutComments(readFileSync(file, 'utf8'))
				.split('\n')
				.filter((line) => COMPETITION.test(line.replace(ASSOCIATION, '')))
				.map((line) => `${file}: ${line.trim()}`)
		);
		expect(found).toEqual([]);
	});

	it('would be found by the test above', () => {
		// If the search stopped working, the test above would pass for ever.
		expect(sourceFiles().length).toBeGreaterThan(50);
		expect(COMPETITION.test(withoutComments('<title>Entrar - Baja SAE BRASIL</title>'))).toBe(true);
		expect(COMPETITION.test(withoutComments("const FORUM = 'https://forum.bajasaebrasil.net';"))).toBe(true);
		expect(COMPETITION.test(withoutComments('<!-- as in the Baja app -->'))).toBe(false);
	});
});

describe.each(SITES)('the settings of $name', (site) => {
	it('name files that exist', () => {
		const images = `static-${site.id}`;
		const files = [
			`src/lib/sites/${site.id}.ts`,
			`src/lib/sites/looks/${site.look}.css`,
			`src/routes${site.pages === 'app' ? '' : `-${site.pages}`}/+layout.svelte`,
			...[site.logo.dark, site.logo.light, '/favicon.ico', '/favicon-192.png', '/apple-touch-icon.png'].map((file) => images + file)
		];
		expect(files.filter((file) => !existsSync(file))).toEqual([]);
	});

	it('name the other sites as those name themselves', () => {
		for (const [program, { name }] of Object.entries(site.otherSites)) {
			expect(SITES.find((other) => other.program === program)?.name).toBe(name);
		}
	});

	it('fill in every word of the page template', () => {
		// A word left between percent signs would break the script that sets the theme.
		const page = fillTemplate(readFileSync('src/app.html', 'utf8'), site);
		expect(page).not.toMatch(/%site\./);
		expect(page).toContain(`localStorage.getItem('${site.id}-theme')`);
	});
});

describe('the sites together', () => {
	it('have an id and a program each', () => {
		// The id names the folder of the built files, and the program is how the
		// server chooses it. Two the same, and one site would replace another.
		for (const key of ['id', 'program'] as const) {
			expect(new Set(SITES.map((site) => site[key])).size).toBe(SITES.length);
		}
	});

	it('refuse a name that is not a site, instead of building Baja\'s', () => {
		expect(() => siteNamed('formla')).toThrow('there is no such site');
	});
});
