/*
 * What only Fórmula SAE's site has, in a real browser.
 *
 * The event is invented (baja-infra/tests/app-stack/formula-event.sql). In it,
 * combustion cars and electric cars compete apart: two classes, each with its
 * own provas and its own overall standings.
 */
import { expect, test } from './fixtures';

test('the first answer already has the right title, logo and colours', async ({ browser, site }) => {
	// The situation: a phone on a weak connection shows the page before its
	// JavaScript arrives. If the page were Baja's until then, visitors would
	// see the wrong logo for a moment. So JavaScript never runs in this test.
	const context = await browser.newContext({ javaScriptEnabled: false, baseURL: site.address, colorScheme: 'dark' });
	const page = await context.newPage();
	const files: string[] = [];
	page.on('response', (response) => files.push(`${response.status()} ${new URL(response.url()).pathname}`));
	await page.goto('/', { waitUntil: 'networkidle' });

	await expect(page).toHaveTitle('Resultados - Fórmula SAE BRASIL');
	await expect(page.locator('.logo')).toHaveCSS('background-image', /logo-formula\.svg/);
	expect(files).toContain('200 /img/logo-formula.svg');
	// Light, also on a device set to dark: the logo has a white background.
	await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
	// The line under the current section has the look's main colour, not Baja's.
	const action = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--action').trim());
	expect(action).toBe('#006a7a');
	await expect(page.locator('body')).not.toContainText('Baja');
	await context.close();
});

test('the page never calls the logged-in API, nor another site', async ({ page, site }) => {
	// This site has no login. A call to /api/app/ would mean code of the login
	// came along, and would be refused by the server anyway.
	const calls: string[] = [];
	page.on('request', (request) => calls.push(request.url()));
	await page.goto('/');
	await expect(page.getByRole('table').first()).toBeVisible();
	await page.goto('/?evt=98FO&equipe=101');
	await expect(page.getByRole('heading', { name: 'TUCANO ELETRICO' })).toBeVisible();

	expect(calls.length).toBeGreaterThan(0);
	expect(calls.filter((url) => url.includes('/api/app'))).toEqual([]);
	expect(calls.filter((url) => !url.startsWith(`${site.address}/`) && !url.startsWith('data:'))).toEqual([]);
	await expect(page.getByRole('link', { name: 'Entrar' })).toHaveCount(0);
});

test('every page says that it is a demonstration', async ({ page }) => {
	// The situation: SAE BRASIL publishes Fórmula's official results. Nobody
	// may take the numbers here for them.
	for (const address of ['/', '/?evt=98FO&equipe=1', '/?evt=99ZZ']) {
		await page.goto(address);
		await expect(page.getByText('Demonstração', { exact: true })).toBeVisible();
		await expect(page.getByText('Os resultados oficiais são os publicados pela SAE BRASIL.')).toBeVisible();
	}
	await page.goto('/');
	await expect(page.getByText('Resultado de demonstração')).toBeVisible();
	await expect(page.getByText('Resultado oficial', { exact: true })).toHaveCount(0);
});

test('the heading says which class a table is about', async ({ page }) => {
	// Both classes have a "Skid Pad". The name alone would not tell which cars
	// are in the table.
	await page.goto('/');
	await expect(page.getByRole('heading', { level: 2 })).toHaveText('Geral - Combustão');
	await page.goto('/?evt=98FO&r=98FO_SKE');
	await expect(page.getByRole('heading', { level: 2 })).toHaveText('Skid Pad - Elétrico');
	await expect(page.getByRole('table').first()).toContainText('PEQUI ELETRICO');
	await expect(page.getByRole('table').first()).not.toContainText('CAPIVARA RACING');
});

test('the page of a team shows only its own class', async ({ page }) => {
	// The situation: electric car 101 did not run in any combustion prova.
	// Without this, half its page would be dashes, as if it had failed them.
	await page.goto('/?evt=98FO&equipe=101');
	const main = page.locator('section');
	await expect(main.getByRole('heading', { name: 'Elétrico' })).toBeVisible();
	await expect(main.getByRole('heading', { name: 'Combustão' })).toHaveCount(0);
	// Its overall position is among the two electric cars, and not among all six.
	await expect(main.locator('.summary')).toContainText('Geral - Elétrico');
	await expect(main.locator('.summary')).toContainText('de 2');
});

test('before the first event there is a message, and nothing moves', async ({ page }) => {
	// The situation: the site is up and its event has not been loaded yet.
	// (That nothing moved is checked in fixtures.ts, after every test.)
	await page.route('**/api/resultados/eventos.php*', (route) => route.fulfill({ json: { events: [] } }));
	await page.goto('/');
	await expect(page.getByText('Ainda não há eventos aqui')).toBeVisible();
	await expect(page.locator('.placeholder')).toHaveCount(0);
});

test('the links to the other sites lead there', async ({ request, site }) => {
	// Their addresses change between test and production, so nginx knows them
	// and the page does not. The event asked for goes along.
	const goesTo = async (address: string) => {
		const answer = await request.get(address, { maxRedirects: 0 });
		// "//forum..." means: with http or https, as this page was opened.
		return new URL(answer.headers().location, site.address).href;
	};
	expect(await goesTo('/ir/forum')).toBe('http://forum.formula.local/');
	expect(await goesTo('/ir/fila?evt=98FO&fila=1')).toBe('http://app.baja.local/fila?evt=98FO&fila=1');
	expect(await goesTo('/ir/baja?evt=26BR')).toBe('http://app.baja.local/resultados?evt=26BR');
});
