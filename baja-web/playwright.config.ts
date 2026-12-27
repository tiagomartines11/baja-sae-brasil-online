/**
 * The browser tests: a real browser opens the real stack (forum, PHP,
 * database, nginx) and does what a person would do.
 *
 *     baja-infra/tests/app-stack/stack.sh up
 *     baja-infra/tests/app-stack/stack.sh browser
 *
 * Every test runs twice: as a phone and as a desktop computer.
 */
import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
	testDir: 'tests/browser',
	outputDir: 'test-results',
	fullyParallel: true,
	workers: 4,
	forbidOnly: !!process.env.CI,
	// No second chance: a test that passes only sometimes is a problem to fix.
	retries: 0,
	reporter: [['list']],
	use: {
		baseURL: 'http://app.baja.local',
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
		{ name: 'celular', use: { ...devices['Pixel 7'] } },
		{ name: 'computador', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 768 } } }
	]
});
