/*
 * The old results site, resultados.<domain>, in a real browser.
 *
 * Its pages are in the app now, but years of posts, favourites and
 * notifications link to them. These tests open old links as a visitor does,
 * and look at what is on the screen in the end: the same result, in the app.
 * What each kind of address gets from the server, strange ones included, is in
 * baja-infra/tests/app-host/run-tests.sh.
 *
 * Only on Baja's site (playwright.config.ts): the old site is Baja's.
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

test('the notifications and the official clock open from the menu, at every width', async ({ page }) => {
	// They are still pages of the old site, and its menu is no longer there to
	// lead to them. The bar has no room, so they are in the menu's panel only.
	const pages = [
		{ link: 'Notificações', opens: `${OLD_SITE}/notificacoes.php`, shows: 'Ativar Notificações Gerais' },
		{ link: 'Relógio Oficial', opens: `${OLD_SITE}/clock.php`, shows: 'Horário Oficial' }
	];
	for (const { link, opens, shows } of pages) {
		await page.goto('/resultados');
		await expect(page.getByRole('link', { name: link })).toBeHidden();
		await page.getByRole('button', { name: 'Menu', exact: true }).click();
		await page.getByRole('link', { name: link, exact: true }).click();
		await expect(page).toHaveURL(opens);
		await expect(page.locator('body')).toContainText(shows);
	}
});
