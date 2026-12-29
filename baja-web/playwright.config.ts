/**
 * The browser tests: a real browser opens the real stack (forum, PHP,
 * database, nginx) and does what a person would do.
 *
 *     baja-infra/tests/app-stack/stack.sh up
 *     baja-infra/tests/app-stack/stack.sh browser
 *
 * Every test runs twice: as a phone and as a desktop computer. The tests of
 * the public pages run on each site (tests/browser/sites.ts).
 */
import { defineConfig, devices } from '@playwright/test';
import { sites, type SiteOption } from './tests/browser/sites.ts';

const phone = devices['Pixel 7'];
const computer = { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 768 } };

/** A test file of one site only is named after it. */
const baja = { testIgnore: 'formula.spec.ts', use: { baseURL: sites.baja.address, site: sites.baja } };
const formula = { testMatch: ['resultados.spec.ts', 'torneio.spec.ts', 'evento.spec.ts', 'relogio.spec.ts', 'equipes-publicas.spec.ts', 'formula.spec.ts'], use: { baseURL: sites.formula.address, site: sites.formula } };

export default defineConfig<SiteOption>({
	testDir: 'tests/browser',
	outputDir: 'test-results',
	fullyParallel: true,
	workers: 4,
	forbidOnly: !!process.env.CI,
	// No second chance: a test that passes only sometimes is a problem to fix.
	retries: 0,
	reporter: [['list']],
	use: {
		locale: 'pt-BR',
		timezoneId: 'America/Sao_Paulo',
		trace: 'retain-on-failure',
		// The tests' stack has no https, and a browser gives service workers
		// (opening without signal) only to https sites. Production has it.
		// It takes the whole Chromium: the small one tests use by default ignores this.
		channel: 'chromium',
		launchOptions: { args: ['--unsafely-treat-insecure-origin-as-secure=http://app.baja.local'] }
	},
	projects: [
		{ name: 'celular', ...baja, use: { ...phone, ...baja.use } },
		{ name: 'computador', ...baja, use: { ...computer, ...baja.use } },
		{ name: 'formula-celular', ...formula, use: { ...phone, ...formula.use } },
		{ name: 'formula-computador', ...formula, use: { ...computer, ...formula.use } }
	]
});
