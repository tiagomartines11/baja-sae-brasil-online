/*
 * Tests on the files `npm run build` made: `npm run test:build`, after it.
 *
 * The situation: Fórmula's site shows results and nothing else. The login,
 * Início and the pages for judges and volunteers belong to Baja's app. Hiding
 * a link to them would not be enough: whatever is in the files can be read by
 * anybody and opened by its address. So these tests look at the files.
 */
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { SITES } from '../src/lib/sites/all.ts';

const filesOf = (site) => readdirSync(join('build', site.id), { recursive: true, encoding: 'utf8' }).map((file) => file.replaceAll('\\', '/'));
const textOf = (site, pattern) =>
	filesOf(site)
		.filter((file) => pattern.test(file))
		.map((file) => readFileSync(join('build', site.id, file), 'utf8'))
		.join('\n');
const CODE = /\.(js|html|css|json|txt)$/;

const app = SITES.find((site) => site.id === 'baja');
const resultsOnly = SITES.filter((site) => site.pages === 'results');

test('every page has its title in the file itself, before any JavaScript', () => {
	for (const site of SITES) {
		for (const file of filesOf(site).filter((name) => name.endsWith('.html') && name !== '404.html')) {
			const html = readFileSync(join('build', site.id, file), 'utf8');
			assert.match(html, new RegExp(`<title>[^<]+ - ${site.name}</title>`), `${site.id}/${file}`);
		}
	}
});

for (const site of resultsOnly) {
	test(`${site.name}: only what the public sees is there`, () => {
		// 404.html is what an unknown address shows.
		assert.deepEqual(filesOf(site).filter((file) => file.endsWith('.html')).sort(), ['404.html', 'equipe.html', 'equipes.html', 'evento.html', 'index.html', 'relogio.html']);
	});

	test(`${site.name}: nothing of the login is in the files`, () => {
		const code = textOf(site, CODE);
		const appCode = textOf(app, CODE);
		// "}/app$" is how the address of the logged-in API is put together: `${API_BASE}/app${path}`.
		for (const word of ['}/app$', '/entrar', 'Lembrar-me', '-sessao']) {
			// In Baja's files it must be found. If not, this test looks for the wrong word.
			assert.ok(appCode.includes(word), `"${word}" is not even in the files of ${app.name}`);
			assert.ok(!code.includes(word), `"${word}" is in the files`);
		}
	});

	test(`${site.name}: Baja is named only in the link to its site`, () => {
		assert.doesNotMatch(textOf(site, /\.(html|css|json|txt)$/), /baja/i);
		const { name, address } = site.otherSites.BAJA;
		const rest = textOf(site, /\.js$/).replaceAll(name, '').replaceAll(address, '').replaceAll('BAJA:', '');
		assert.doesNotMatch(rest, /.{0,60}baja.{0,60}/i);
	});

	test(`${site.name}: no service worker, which only Baja's app uses`, () => {
		// A service worker is a script the browser keeps and runs even without signal.
		const workers = (files) => files.filter((file) => /worker/.test(file) && !file.includes('/')).sort();
		assert.deepEqual(workers(filesOf(app)), ['avisos-worker.js', 'service-worker-off.js', 'service-worker.js']);
		assert.deepEqual(workers(filesOf(site)), []);
	});

	test(`${site.name}: no image of another site is there`, () => {
		assert.deepEqual(filesOf(site).filter((file) => file.startsWith('img/')), [site.logo.light.slice(1)]);
	});
}
