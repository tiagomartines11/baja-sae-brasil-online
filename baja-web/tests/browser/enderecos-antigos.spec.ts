/*
 * The old results site, resultados.<domain>, and the old queue pages,
 * fila.<domain>, in a real browser.
 *
 * Its pages are in the app now, but years of posts, favourites and
 * notifications link to them. These tests open old links as a visitor does,
 * and look at what is on the screen in the end: the same result, in the app.
 * What each kind of address gets from the server, strange ones included, is in
 * baja-infra/tests/app-host/run-tests.sh.
 *
 * Only on Baja's site (playwright.config.ts): both old sites are Baja's.
 */
import { expect, test } from './fixtures';

const OLD_SITE = 'http://resultados.baja.local';
const APP = 'http://app.baja.local';

test('an old link to a table opens that table in the app', async ({ page }) => {
	// As it comes from Facebook, which adds a parameter of its own.
	await page.goto(`${OLD_SITE}/26BR/prova.php?id=26BR_GER&fbclid=IwAR0abc`);
	await expect(page).toHaveURL(`${APP}/resultados?evt=26BR&r=26BR_GER`);
	await expect(page.locator('main table tbody tr').first()).toBeVisible();
	const shown = await page.locator('main table tbody').first().innerText();

	// The very same table as whoever finds it in the app.
	await page.goto(`${APP}/resultados?evt=26BR&r=26BR_GER`);
	await expect(page.locator('main table tbody tr').first()).toBeVisible();
	expect(await page.locator('main table tbody').first().innerText()).toBe(shown);
});

test('an old link to a bracket opens that bracket, also with no event in it', async ({ page }) => {
	// 26BR does not list its tournament in the event's menu. It must open all the same.
	for (const old of ['/26BR/torneio.php?id=26BR_SPR', '/torneio.php?id=26BR_SPR&overlay=1', '/26BR/prova.php?id=26BR_SPR']) {
		await page.goto(OLD_SITE + old);
		await expect(page).toHaveURL(`${APP}/resultados?evt=26BR&r=26BR_SPR`);
		await expect(page.locator('main')).toContainText('Quartas de final');
		await expect(page.getByRole('alert')).toHaveCount(0);
	}
});

test('an old link to an event opens the event', async ({ page }) => {
	// The page of the track map is gone: its event opens.
	for (const old of ['/25SU', '/25SU/mapa.php']) {
		await page.goto(OLD_SITE + old);
		await expect(page).toHaveURL(`${APP}/resultados?evt=25SU`);
		await expect(page.locator('main table tbody tr').first()).toBeVisible();
	}
});

test('an old link to something that does not exist says so', async ({ page }) => {
	// Not an empty page, and not another event's numbers.
	await page.goto(`${OLD_SITE}/99ZZ/`);
	await expect(page.getByRole('alert')).toContainText('Este evento não existe');
	await page.goto(`${OLD_SITE}/26BR/prova.php?id=26BR_ZZZ`);
	await expect(page.getByRole('alert')).toContainText('Este resultado não existe');
});

test('the notifications open from the menu, at every width', async ({ page }) => {
	// They are still a page of the old site, and its menu is no longer there to
	// lead to them. The bar has no room, so they are in the menu's panel only.
	await page.goto('/resultados');
	await expect(page.getByRole('link', { name: 'Notificações' })).toBeHidden();
	await page.getByRole('button', { name: 'Menu', exact: true }).click();
	await page.getByRole('link', { name: 'Notificações', exact: true }).click();
	await expect(page).toHaveURL(`${OLD_SITE}/notificacoes.php`);
	await expect(page.locator('body')).toContainText('Ativar Notificações Gerais');
});

test("the old clock's address opens the app's clock", async ({ page }) => {
	for (const old of ['/clock.php', '/26BR/clock.php']) {
		await page.goto(OLD_SITE + old);
		await expect(page).toHaveURL(`${APP}/relogio`);
		await expect(page.getByRole('heading', { level: 1 })).toHaveText('Horário oficial de Brasília');
	}
});

/*
 * The old queue pages, fila.<domain>. Their addresses may be on signs printed
 * for an event.
 */
test('the address on a printed sign opens that queue in the app', async ({ page }) => {
	// 24BR's second queue, of a finished event: its numbers never change.
	await page.goto('http://fila.baja.local/fila.php?evento=24BR&fila=2');
	await expect(page).toHaveURL(`${APP}/fila?evt=24BR&fila=2`);
	await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
	await expect(page.getByRole('alert')).toHaveCount(0);

	// An event's address: its queues.
	await page.goto('http://fila.baja.local/24BR/');
	await expect(page).toHaveURL(`${APP}/filas?evt=24BR`);
	await expect(page.locator('main a[href="/fila?evt=24BR&fila=2"]')).toBeVisible();
});
