/*
 * The results page, in a real browser, with the development database.
 *
 * Anybody can open this page, without logging in. It is the page an audience
 * keeps open on their phones during an event.
 */
import { expect, test } from './fixtures';

/** An event of the development database that is over, so its numbers do not change. */
const TABLE_ADDRESS = '/resultados?evt=26BR&r=26BR_GER';

test('the front page takes a visitor to the results', async ({ page }) => {
	// There is no front page yet. Whoever types only the site's name must
	// still arrive somewhere useful.
	await page.goto('/');
	await expect(page).toHaveURL(/\/resultados$/);
	await expect(page.getByRole('heading', { level: 1 })).not.toBeEmpty();
	await expect(page.getByRole('table').first()).toBeVisible();
});

test('a table shows every column the API sends, on a phone too', async ({ page, request }) => {
	// The situation: 9 or more columns do not fit on a phone. Hiding some
	// would hide results, so the table slides sideways instead.
	const answer = await request.get('/api/resultados/resultado.php?evt=26BR&id=26BR_GER&display=1');
	const { columns, rows } = await answer.json();

	await page.goto(TABLE_ADDRESS);
	const table = page.getByRole('table').first();
	await expect(table.locator('tbody tr')).toHaveCount(rows.length);
	await expect(table.locator('thead').first().locator('th')).toHaveCount(columns.length);

	// The last column can really be reached, not only found in the page's code.
	const lastHeader = table.locator('thead').first().locator('th').last();
	await lastHeader.scrollIntoViewIfNeeded();
	await expect(lastHeader).toBeInViewport();
});

test('nothing moves while the data is on its way, however slow the connection', async ({ page }) => {
	// The placeholders shown while loading must have the size of what replaces
	// them. Each answer is held back, so that every loading state is really
	// drawn. The check itself is in fixtures.ts and runs after each test.
	await page.route('**/api/resultados/**', async (route) => {
		await new Promise((done) => setTimeout(done, 400));
		await route.continue();
	});
	await page.goto(TABLE_ADDRESS);
	await expect(page.getByRole('table').first()).toBeVisible();
});

test('without the results server, the page says so and does not stay blank', async ({ page }) => {
	await page.route('**/api/resultados/**', (route) => route.abort());
	await page.goto(TABLE_ADDRESS);
	await expect(page.getByRole('alert')).toContainText('Sem conexão com o servidor de resultados');
});

test('an event that does not exist gives a clear message', async ({ page }) => {
	await page.goto('/resultados?evt=99ZZ');
	await expect(page.getByRole('alert')).toContainText('Este evento não existe');
});

test('an address that does not exist gives our own page, with a way out', async ({ page }) => {
	const response = await page.goto('/nada-aqui');
	expect(response?.status()).toBe(404);
	await expect(page.getByRole('alert')).toContainText('Esta página não existe');
	await page.getByRole('link', { name: 'Ver os resultados' }).click();
	await expect(page).toHaveURL(/\/resultados$/);
});

test('the links to the other sites stay on this domain', async ({ page }) => {
	// The same files run in development, staging and production. A link with
	// the production address in it would take a tester to the real forum.
	await page.goto('/resultados');
	await expect(page.getByRole('link', { name: 'Entrar' })).toHaveAttribute('href', 'http://juiz.baja.local');
	await expect(page.locator('a', { hasText: 'Fórum' }).first()).toHaveAttribute('href', 'http://forum.baja.local');
});

test('the chosen theme is kept for the next visit', async ({ page }) => {
	await page.goto('/resultados');
	await page.getByRole('button', { name: 'Menu' }).click();
	await page.getByRole('button', { name: 'Claro' }).click();
	await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
	await page.reload();
	await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
});

test('a script that is not ours does not run', async ({ page }) => {
	// The situation: somebody manages to put a script into the page, for
	// example inside a team's name. The Content-Security-Policy is the last
	// line of defence: the browser itself must refuse to run it.
	await page.goto('/resultados');
	const ran = await page.evaluate(() => {
		const script = document.createElement('script');
		script.textContent = 'window.attackerWasHere = true';
		document.body.append(script);
		return 'attackerWasHere' in window;
	});
	expect(ran).toBe(false);
	// This refusal is the point of the test, so it is not a problem to report.
	await expect.poll(() => page.evaluate(() => window.__refused.length)).toBe(1);
	await page.evaluate(() => (window.__refused = []));
});
