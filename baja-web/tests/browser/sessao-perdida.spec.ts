/*
 * The session ends while somebody is typing.
 *
 * THE SITUATION. A judge fills in a long form. Meanwhile the forum ends the
 * session, or a colleague logs in on the same computer in another tab. If the
 * page went to the login by itself, everything typed would be gone. So the
 * page stays, a message opens over it, and the login happens in a second
 * window.
 *
 * Each test puts a text field into the page and types in it: what matters is
 * that the page behind is never redrawn. That send() refuses to save meanwhile
 * is tested in session.spec.ts.
 *
 * With "Lembrar-me" none of this is needed: sessao-volta.spec.ts.
 */
import type { BrowserContext, Page } from '@playwright/test';
import { expect, expectLoggedInAs, fillLogin, logIn, PASSWORD, test } from './fixtures';

const TYPED = 'Freio traseiro com vazamento, refazer o teste';

/** Opens Início with a clock the test controls, and types in a field. */
async function typeSomething(page: Page) {
	await page.clock.install();
	await page.goto('/?evt=26BR');
	await expect(page.locator('main li a').first()).toBeVisible();
	await page.evaluate(() => {
		const field = document.createElement('textarea');
		field.setAttribute('aria-label', 'Observação');
		// Over the page, so that adding it does not push anything around.
		field.style.cssText = 'position: fixed; bottom: 0; left: 0';
		document.querySelector('main')!.append(field);
	});
	await page.getByLabel('Observação').fill(TYPED);
}

/** The page asks every five minutes whether the person is still logged in. */
async function letTimePass(page: Page) {
	await page.clock.fastForward('05:01');
}

/** Presses the link of the dialog and returns the second window. */
async function openSecondWindow(page: Page, context: BrowserContext, name: string) {
	const [second] = await Promise.all([
		context.waitForEvent('page'),
		page.getByRole('dialog').getByRole('link', { name }).click()
	]);
	return second;
}

test('the session ends: nothing typed is lost, and the login happens in another window', async ({ page, context }) => {
	await logIn(page, 'juiz1');
	await typeSomething(page);
	await context.clearCookies();
	await letTimePass(page);

	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Sua sessão terminou');
	await expect(page.locator('main li a').first()).toBeAttached();

	const second = await openSecondWindow(page, context, 'Entrar de novo');
	await fillLogin(second, 'juiz1');
	await expect(second.getByRole('heading', { name: 'Pronto, juiz1' })).toBeVisible();

	// Nothing is pressed in the first window: it notices by itself.
	await expect(dialog).toBeHidden();
	await expect(page.getByLabel('Observação')).toHaveValue(TYPED);
	await expectLoggedInAs(page, 'juiz1');
});

test('a wrong password in the second window can be corrected there', async ({ page, context }) => {
	await logIn(page, 'capitao2');
	await page.clock.install();
	await page.goto('/');
	await expectLoggedInAs(page, 'capitao2');
	await context.clearCookies();
	await letTimePass(page);

	const second = await openSecondWindow(page, context, 'Entrar de novo');
	await fillLogin(second, 'capitao2', 'senha-errada');
	await expect(second.getByRole('alert')).toContainText('Usuário ou senha incorretos');
	await fillLogin(second, 'capitao2');
	await expect(second.getByRole('heading', { name: 'Pronto, capitao2' })).toBeVisible();
	await expect(page.getByRole('dialog')).toBeHidden();
});

test('somebody else logs in: the page says who, and keeps what was typed', async ({ page, context }) => {
	await logIn(page, 'juiz1');
	await typeSomething(page);
	await context.clearCookies();
	await letTimePass(page);

	// The colleague logs in in the second window instead.
	const second = await openSecondWindow(page, context, 'Entrar de novo');
	await fillLogin(second, 'juiz2');
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Outra pessoa entrou neste navegador');
	await expect(dialog).toContainText('juiz1');
	await expect(dialog).toContainText('juiz2');
	await expect(page.getByLabel('Observação')).toHaveValue(TYPED);
	await second.close();

	// juiz1 can take the page back, although juiz2 is logged in.
	const third = await openSecondWindow(page, context, 'Entrar como juiz1');
	await fillLogin(third, 'juiz1');
	await expect(dialog).toBeHidden();
	await expect(page.getByLabel('Observação')).toHaveValue(TYPED);
	await expectLoggedInAs(page, 'juiz1');
});

test('the other person can also give up the page and go on as themselves', async ({ page, context }) => {
	await logIn(page, 'juiz1');
	await typeSomething(page);
	await context.clearCookies();
	const other = await context.newPage();
	await logIn(other, 'juiz2');

	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Outra pessoa entrou neste navegador');
	await dialog.getByRole('button', { name: 'Descartar e continuar como juiz2' }).click();
	await expectLoggedInAs(page, 'juiz2');
	await expect(page.getByLabel('Observação')).toHaveCount(0);
});

test("another page does not show the other person's data under the first one's name", async ({ page, context, isMobile }) => {
	// juiz2 logs in over juiz1, who closes the message with "Agora não" and
	// goes to Início. The bar still says juiz1, so the list must not be
	// juiz2's. On other screens this would be somebody's personal data.
	await logIn(page, 'juiz1');
	await page.goto('/resultados?evt=26BR');
	await expectLoggedInAs(page, 'juiz1');
	const loaded: string[] = [];
	page.on('request', (request) => {
		if (request.url().includes('/api/app/home')) loaded.push(request.url());
	});
	await context.clearCookies();
	const other = await context.newPage();
	await logIn(other, 'juiz2');

	const dialog = page.getByRole('dialog', { name: 'Outra pessoa entrou neste navegador' });
	await dialog.getByRole('button', { name: 'Agora não' }).click();
	await expect(dialog).toBeHidden();
	if (isMobile) await page.getByRole('button', { name: 'Menu' }).click();
	await page.getByRole('link', { name: 'Início', exact: true }).click();
	await expect(page).toHaveURL('/');

	await expect(dialog).toBeVisible();
	await expect(page.locator('main')).toContainText('outra pessoa entrou neste navegador');
	await expect(page.locator('main li a')).toHaveCount(0);
	expect(loaded, 'the list was not even asked for').toEqual([]);

	// Once juiz1 is back, their own list appears by itself.
	const second = await openSecondWindow(page, context, 'Entrar como juiz1');
	await fillLogin(second, 'juiz1');
	await expect(dialog).toBeHidden();
	const { items } = await (await page.request.get('/api/app/home')).json();
	await expect(page.locator('main li a:not(.second)')).toHaveText(items.map((item: { label: string }) => item.label));
});

test('a login made in the judge area is noticed before any data is shown', async ({ page, context, isMobile }) => {
	// The app's own login tells the other tabs. The judge area's and the
	// forum's do not, so juiz1's page knows nothing about juiz2 when it asks
	// for the list. The server must notice, and send nothing of juiz2's.
	await logIn(page, 'juiz1');
	await page.goto('/resultados?evt=26BR');
	await expectLoggedInAs(page, 'juiz1');
	const received: number[] = [];
	page.on('response', (response) => {
		if (response.url().includes('/api/app/home')) received.push(response.status());
	});
	await context.clearCookies();
	const other = await context.newPage();
	await other.goto('http://juiz.baja.local/login.php');
	await other.locator('#username').fill('juiz2');
	await other.locator('#password').fill(PASSWORD);
	await other.getByRole('button', { name: 'Entrar' }).click();
	await expect(other.locator('#password')).toHaveCount(0);
	await expect(page.getByRole('dialog')).toHaveCount(0);

	if (isMobile) await page.getByRole('button', { name: 'Menu' }).click();
	await page.getByRole('link', { name: 'Início', exact: true }).click();
	await expect(page.getByRole('dialog', { name: 'Outra pessoa entrou neste navegador' })).toBeVisible();
	await expect(page.locator('main li a')).toHaveCount(0);
	expect(received, 'asked once, and refused').toEqual([403]);
});

test('"Agora não" closes the message, and the bar still offers the login', async ({ page, context }) => {
	await logIn(page, 'juiz1');
	await typeSomething(page);
	await context.clearCookies();
	await letTimePass(page);
	const dialog = page.getByRole('dialog');
	await dialog.getByRole('button', { name: 'Agora não' }).click();
	await expect(dialog).toBeHidden();

	// Whoever closed it is not asked again every five minutes.
	const asked = page.waitForResponse('**/api/app/session');
	await letTimePass(page);
	await asked;
	await expect(dialog).toBeHidden();
	await expect(page.getByLabel('Observação')).toHaveValue(TYPED);

	await page.locator('.bar').getByRole('button', { name: 'Entrar' }).click();
	await expect(dialog).toContainText('Sua sessão terminou');
});

test('a failed question does not count as a lost session', async ({ page }) => {
	// The connection at an event comes and goes. That alone must not tell a
	// judge that they were logged out.
	await logIn(page, 'juiz1');
	await typeSomething(page);
	await page.route('**/api/app/**', (route) => route.abort());
	const failed = page.waitForEvent('requestfailed');
	await letTimePass(page);
	await failed;
	await expect(page.getByRole('dialog')).toBeHidden();
	await expectLoggedInAs(page, 'juiz1');
	await expect(page.getByLabel('Observação')).toHaveValue(TYPED);
});
