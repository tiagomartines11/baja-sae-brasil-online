/*
 * The links we send by e-mail. Whoever has one can connect an account to
 * somebody's record, so what matters here is who it gets connected to, and
 * that the secret does not stay where others could see it.
 */
import { expect, fillLogin, test } from './fixtures';
import { accountOf, linksOf, openAs } from './volunteers';

test('an invitation connects the account, after the person says it is them', async ({ page }, info) => {
	const asked: string[] = [];
	page.on('request', (request) => asked.push(request.url()));
	const secret = linksOf(info).invitation;
	await page.goto(`/voluntarios/entrar#${secret}`);
	await expect(page.getByRole('heading', { name: 'Falta entrar na sua conta' })).toBeVisible();
	// Out of the address bar at once, and out of the history.
	await expect(page).toHaveURL(/\/voluntarios\/entrar$/);

	await page.locator('main').getByRole('link', { name: 'Entrar' }).click();
	const username = accountOf('convidada', info);
	await fillLogin(page, username);
	await expect(page.getByRole('heading', { name: 'Este convite foi enviado para Clara' })).toBeVisible();
	await expect(page.locator('main')).toContainText(username);
	await page.getByRole('button', { name: 'Sou eu, continuar' }).click();
	await expect(page.getByText('Olá, Clara.')).toBeVisible();

	// The same link again, by the same person: nothing to ask.
	await page.goto(`/voluntarios/entrar#${secret}`);
	await expect(page).toHaveURL(/\/voluntarios$/);
	// Playwright shows an address with its "#", which browsers never send. It
	// must be nowhere else: not in the login's address, not in a call.
	expect(asked.map((url) => url.split('#')[0]).filter((url) => url.includes(secret))).toEqual([]);
});

test('a forwarded invitation does not connect the wrong person', async ({ page }, info) => {
	// Davi sent his invitation to a friend, who opens it with their own
	// account and says so.
	await openAs(page, accountOf('errada', info));
	await expect(page.getByRole('button', { name: 'É minha primeira vez' })).toBeVisible();
	await page.goto(`/voluntarios/entrar#${linksOf(info).forwarded}`);
	await expect(page.getByRole('heading', { name: 'Este convite foi enviado para Davi' })).toBeVisible();
	await expect(page.getByRole('link', { name: 'Usar outra conta' })).toBeVisible();
	await page.getByRole('button', { name: 'Não sou eu' }).click();
	await expect(page.getByRole('button', { name: 'É minha primeira vez' })).toBeVisible();
	// And the page forgot the link.
	await page.goto('/voluntarios/entrar');
	await expect(page.getByRole('heading', { name: 'Este link está incompleto' })).toBeVisible();
});

test('a link that does not work says so, and what to do', async ({ page }, info) => {
	await openAs(page, accountOf('conectada', info));
	await expect(page.getByRole('button', { name: 'É minha primeira vez' })).toBeVisible();
	await page.goto('/voluntarios/entrar#um-segredo-inventado');
	await expect(page.getByRole('alert')).toContainText('não vale mais');
	await expect(page.getByText('pedir um link novo')).toBeVisible();
});

test('"stop inviting me" works without a login, and only when the button is pressed', async ({ page }, info) => {
	const sent: string[] = [];
	page.on('request', (request) => {
		if (request.method() !== 'GET') sent.push(request.url());
	});
	await page.goto(`/voluntarios/parar#${linksOf(info).stop}`);
	await expect(page.getByRole('heading', { name: 'Parar de receber convites?' })).toBeVisible();
	await expect(page).toHaveURL(/\/voluntarios\/parar$/);
	// Mail programs open links by themselves, to check them.
	expect(sent).toEqual([]);
	await page.getByRole('button', { name: 'Parar de receber' }).click();
	await expect(page.getByRole('heading', { name: 'Pronto' })).toBeVisible();
});
