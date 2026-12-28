/*
 * The public page of an event, /evento, in a real browser, on each site.
 *
 * Anybody may open it. It leads to the results, to what the organisers put
 * there (links to other sites) and to the official clock. Which links the
 * public may see is tested with the database (EventLinksTest.php).
 * fixtures.ts makes every test here fail when something moves by itself.
 */
import { expect, expectBarFits, resizeWindow, test } from './fixtures';

test('from the menu to the page of the event, and on to its results and back', async ({ page, site }) => {
	await page.goto(site.results);
	await page.getByRole('button', { name: 'Menu', exact: true }).click();
	await page.getByRole('link', { name: 'Evento', exact: true }).click();
	await expect(page).toHaveURL('/evento');
	await expect(page.getByRole('heading', { level: 1 })).not.toBeEmpty();

	await page.goto(`/evento?evt=${site.event}`);
	const name = await page.getByRole('heading', { level: 1 }).innerText();
	await page.getByRole('link', { name: 'Ver os resultados' }).click();
	await expect(page).toHaveURL(`${site.results}?evt=${site.event}`);
	await expect(page.getByRole('table').first()).toBeVisible();
	await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);

	await page.getByRole('link', { name: 'Página do evento' }).click();
	await expect(page).toHaveURL(`/evento?evt=${site.event}`);
	await expect(page.getByRole('link', { name: 'Ver os resultados' })).toBeVisible();
});

test('a link says which site it leads to, and opens in another tab', async ({ page, site }) => {
	await page.goto(`/evento?evt=${site.event}`);
	const section = page.locator('section').filter({ has: page.getByRole('heading', { name: site.link.section, exact: true }) });
	const link = section.getByRole('link', { name: site.link.name });
	await expect(link).toContainText(site.link.leadsTo);
	await expect(link).toHaveAttribute('target', '_blank');
	await expect(link).toHaveAttribute('href', new RegExp(`^https://(www\\.)?${site.link.leadsTo}/`));
	// No title without a link under it.
	await expect(page.locator('section')).toHaveCount(1);
});

test("the clock is there on both sites, the notifications only on Baja's", async ({ page, site }) => {
	await page.goto(`/evento?evt=${site.event}`);
	const during = page.getByRole('navigation', { name: 'Durante o evento' });
	await expect(during.getByRole('link', { name: 'Notificações' })).toHaveCount(site.program === 'BAJA' ? 1 : 0);
	await during.getByRole('link', { name: 'Relógio Oficial' }).click();
	await expect(page).toHaveURL('/relogio');
});

test('nothing moves while the event is on its way, and it fits in every window', async ({ page, site, isMobile }) => {
	await page.route('**/api/resultados/**', async (route) => {
		// Longer than 500 ms: for that long after a window changes size, the
		// browser does not report what moves.
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
	for (const width of isMobile ? [320, 360, 412] : [768, 1366]) {
		await resizeWindow(page, width);
		await page.goto(`/evento?evt=${site.event}`);
		await expect(page.getByRole('link', { name: 'Ver os resultados' })).toBeVisible();
		await expectBarFits(page);
		expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
	}
});

test('an event that is not there, and one of another competition', async ({ page, site }) => {
	await page.goto('/evento?evt=99ZZ');
	await expect(page.getByRole('alert')).toContainText('Este evento não existe');
	await page.goto(`/evento?evt=${site.foreign.event}`);
	await expect(page.getByText(site.foreign.message)).toBeVisible();
	await expect(page.getByRole('link', { name: site.foreign.link }).last()).toHaveAttribute('href', site.foreign.address);
});
