/*
 * Logging in and out, in a real browser, against the real forum.
 *
 * HOW IT WORKS. The app has no accounts of its own: they are the forum's. The
 * form on /entrar is sent to the forum, which checks the password and sends
 * the browser back to /entrar/retorno. That page takes the person to where
 * they wanted to go, or shows what went wrong.
 *
 * The names used here (juiz1, orientador1...) exist only in the development
 * database.
 */
import type { BrowserContext } from '@playwright/test';
import { expect, expectLoggedInAs, fillLogin, logIn, test } from './fixtures';

const RESULTS = '/resultados?evt=26BR&r=26BR_GER';

test('after the login the person is back on the page they were reading', async ({ page }) => {
	await page.goto(RESULTS);
	await page.locator('.bar').getByRole('link', { name: 'Entrar' }).click();
	await expect(page).toHaveURL(/\/entrar\?para=/);
	await fillLogin(page, 'juiz1');
	await expect(page).toHaveURL(RESULTS);
	await expectLoggedInAs(page, 'juiz1');
});

test('"back" after a login does not return to the login form', async ({ page }) => {
	await page.goto(RESULTS);
	await page.locator('.bar').getByRole('link', { name: 'Entrar' }).click();
	await fillLogin(page, 'juiz1');
	await expect(page).toHaveURL(RESULTS);
	await page.goBack();
	// The form's page sees that the person is logged in and goes on by itself.
	await expect(page).toHaveURL(RESULTS);
	await expectLoggedInAs(page, 'juiz1');
});

test('"Lembrar-me" starts unticked', async ({ page }) => {
	// At an event people share computers. Staying logged in must be a choice.
	await page.goto('/entrar');
	await expect(page.getByLabel('Lembrar-me neste aparelho')).not.toBeChecked();
});

test('a wrong password says so, and the next try works', async ({ page }) => {
	// capitao1 and not juiz1: the forum locks an account after three wrong
	// passwords, and the other tests need juiz1. The right password at the
	// end sets the forum's count back to zero.
	await page.goto(`/entrar?para=${encodeURIComponent(RESULTS)}`);
	await fillLogin(page, 'capitao1', 'senha-errada');
	await expect(page.getByRole('alert')).toContainText('Usuário ou senha incorretos');
	await expect(page.getByLabel('Senha', { exact: true })).toHaveValue('');

	await fillLogin(page, 'capitao1');
	// The page wanted at the start is not forgotten because of the mistake.
	await expect(page).toHaveURL(RESULTS);
	await expectLoggedInAs(page, 'capitao1');
});

test('a user that does not exist gets the same words as a wrong password', async ({ page }) => {
	// Different words would let anybody find out who has an account.
	await page.goto('/entrar');
	await fillLogin(page, 'ninguem-com-este-nome', 'senha-errada');
	await expect(page.getByRole('alert')).toContainText('Usuário ou senha incorretos');
});

test('a link to the login cannot send the person to another site', async ({ page }) => {
	// The situation: somebody sends a judge this link. After a real login,
	// the judge would land on a copy of our page that asks for more.
	await page.goto(`/entrar?para=${encodeURIComponent('https://site-falso.example/')}`);
	await fillLogin(page, 'juiz1');
	await expect(page).toHaveURL('/');
	await expectLoggedInAs(page, 'juiz1');
});

test('logging out ends the session here and on the forum', async ({ page, isMobile, context }) => {
	await logIn(page, 'juiz1');
	const cookiesBefore = await context.cookies();
	// On a phone only the name fits in the bar; "Sair" is in the menu.
	if (isMobile) await page.getByRole('button', { name: 'Menu' }).click();
	await page.getByRole('button', { name: 'Sair' }).click();
	// To the forum, which ends its session, and back here.
	await expect(page.locator('main').getByRole('link', { name: 'Entrar' })).toBeVisible();
	const answer = await page.request.get('/api/app/session');
	expect((await answer.json()).logged_in).toBe(false);

	// Forgetting the cookies would look the same from here. With the old
	// cookies back, the session must still be over.
	await context.addCookies(cookiesBefore);
	const withOldCookies = await page.request.get('/api/app/session');
	expect((await withOldCookies.json()).logged_in).toBe(false);
});

test('the menu button has its place before the account beside it is there', async ({ page }) => {
	// The situation: on a slow phone the browser may draw the top bar when it
	// has read only half of it. The account ("Entrar", or the person's name)
	// comes last. If the menu button stood at the end of the bar until then,
	// it would jump away from the finger that is about to press it.
	await page.goto('/resultados');
	await expect(page.locator('.bar-end .account')).toBeVisible();
	const places = await page.evaluate(() => {
		const button = document.querySelector('.bar-end button')!;
		const account = document.querySelector<HTMLElement>('.bar-end .account')!;
		const withAccount = button.getBoundingClientRect().left;
		account.style.display = 'none'; // as if it had not been read yet
		const withoutAccount = button.getBoundingClientRect().left;
		account.style.display = '';
		return { withAccount, withoutAccount };
	});
	expect(places.withoutAccount).toBe(places.withAccount);
});

test('with "Lembrar-me", the session comes back by itself', async ({ page, context }) => {
	// The situation: a judge logged in yesterday with "Lembrar-me". The
	// forum's session is over, but the forum still knows this browser. Opening
	// the app must be enough: it passes by the forum and comes back.
	await logIn(page, 'juiz1', true);
	await endSession(context);
	await page.goto('/?evt=26BR');
	await expectLoggedInAs(page, 'juiz1');
	await expect(page).toHaveURL('/?evt=26BR');
});

test('without "Lembrar-me", it does not', async ({ page, context }) => {
	await logIn(page, 'juiz1');
	await endSession(context);
	await page.goto('/');
	await expect(page.locator('main').getByRole('link', { name: 'Entrar' })).toBeVisible();
});

test('with the cookies of the forum refused, the page explains it', async ({ page }) => {
	// Without this message the person would type the right password again and
	// again, and only see the form come back empty.
	await page.goto('/entrar');
	await expect(page.locator('main').getByRole('button', { name: 'Entrar' })).toBeEnabled();
	// What the forum does after a correct password, in a browser that kept
	// none of its cookies: back to this page, without an error.
	await page.goto('/entrar/retorno');
	await expect(page.getByRole('alert')).toContainText('O login não foi guardado');
});

test('with the server down, the login page says so and recovers', async ({ page }) => {
	await page.route('**/api/app/**', (route) => route.abort());
	await page.goto('/entrar');
	await expect(page.getByRole('alert')).toContainText('Sem conexão com o servidor');
	await expect(page.locator('main').getByRole('button', { name: 'Entrar' })).toBeDisabled();

	await page.unroute('**/api/app/**');
	await page.getByRole('button', { name: 'Tentar de novo' }).click();
	await fillLogin(page, 'juiz1');
	await expectLoggedInAs(page, 'juiz1');
});

/**
 * Ends the session the way time does: the browser still has its cookie, but
 * the forum has thrown the session away. A made-up session number does the
 * same. (Deleting the cookie would not: phpBB then ignores "Lembrar-me" too.)
 */
async function endSession(context: BrowserContext) {
	const cookies = (await context.cookies()).filter((cookie) => cookie.name.endsWith('_sid'));
	expect(cookies.length, 'the forum has a session cookie').toBeGreaterThan(0);
	await context.addCookies(cookies.map((cookie) => ({ ...cookie, value: '0'.repeat(32) })));
}
