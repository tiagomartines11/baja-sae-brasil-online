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

/**
 * SITUATION: the event has three queues. One is open with cars in it, one opens
 * tomorrow, and one is closed and empty. A minute later the open one has closed.
 * The answers are invented here, because no event on both sites has queues, and
 * so is the browser's clock, so that the test does not wait a minute.
 */
test('the queues that matter now, and what changed in them a minute later', async ({ page, site }) => {
	await page.clock.install();
	const start = await page.evaluate(() => Date.now());
	let asked = 0;
	let isOpen = true;
	await page.route('**/api/resultados/filas.php*', async (route) => {
		asked++;
		const queue = (id: number, name: string, changes: object) => ({
			event: { id: site.event, title: 'Evento', finished: false, test: false }, id, name, open: false, opens_at_ms: null, closes_at_ms: null,
			allows_swap: true, allows_multiple: false, calls_while_waiting: true, wait_seconds: 120, waiting_count: 0, at_door_count: 0, ...changes
		});
		await route.fulfill({
			json: { queues: [queue(1, 'Combustível', isOpen ? { open: true, waiting_count: 3, at_door_count: 1 } : {}), queue(2, 'Freios', { opens_at_ms: start + 86_400_000 }), queue(3, 'Ruído', {})] }
		});
	});
	await page.goto(`/evento?evt=${site.event}`);
	const queues = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Filas', exact: true }) });
	await expect(queues.getByRole('listitem')).toHaveCount(2);
	const fuel = queues.getByRole('link', { name: 'Combustível' });
	await expect(fuel).toContainText('Fila aberta · 3 carros na fila, 1 na porta');
	await expect(queues.getByRole('link', { name: 'Freios' })).toContainText('Fila fechada. Abre: ');
	// The queues are in Baja's app, also for a Fórmula event.
	const address = `${site.program === 'BAJA' ? '/fila' : '/ir/fila'}?evt=${site.event}&fila=1`;
	await expect(fuel).toHaveAttribute('href', address);

	isOpen = false;
	const before = asked;
	await page.clock.runFor(50_000);
	expect(asked).toBe(before);
	await page.clock.runFor(20_000);
	await expect(fuel).toContainText('Fila fechada');
	expect(asked).toBe(before + 1);

	// Without signal the last state stays, and says when it was seen.
	await page.route('**/api/resultados/filas.php*', (route) => route.abort());
	await page.clock.runFor(70_000);
	await expect(queues.getByRole('status')).toContainText('Sem sinal. Como estava às');
	await expect(queues.getByRole('listitem')).toHaveCount(2);
});
