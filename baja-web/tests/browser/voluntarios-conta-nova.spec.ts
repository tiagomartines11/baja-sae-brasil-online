/*
 * Somebody with no forum account at all: the only test that creates one for
 * real. The forum (phpBB) sends its confirmation e-mail to Mailpit, a mail
 * server inside the test stack that keeps everything and delivers nothing.
 *
 * WHY IT MATTERS. Volunteers are asked for a forum account first. The forum
 * does not bring anybody back to us, so this is where people would give up.
 */
import { type APIRequestContext } from '@playwright/test';
import { expect, expectLoggedInAs, test } from './fixtures';

const MAILBOX = 'http://mailpit:8025/api/v1';

/** Waits for the e-mail to this address, and returns the first link in it. */
async function linkInEmail(request: APIRequestContext, to: string): Promise<string> {
	let id: string | undefined;
	await expect(async () => {
		const found = await (await request.get(`${MAILBOX}/search?query=${encodeURIComponent(`to:"${to}"`)}`)).json();
		id = found.messages[0]?.ID;
		expect(id, `an e-mail to ${to}`).toBeDefined();
	}).toPass({ timeout: 20_000 });
	const { Text } = await (await request.get(`${MAILBOX}/message/${id}`)).json();
	const link = /https?:\/\/\S*mode=activate\S*/.exec(Text)?.[0];
	expect(link, 'the confirmation link').toBeDefined();
	return link!;
}

test('creating the forum account, confirming it and coming back', async ({ page, context, request }) => {
	test.slow();
	const username = `nova${Date.now()}${Math.floor(Math.random() * 1000)}`;
	const email = `${username}@exemplo.invalid`;
	const password = 'Senha-inventada-1';

	await page.goto('/voluntarios');
	await page.getByRole('link', { name: 'Quero ser voluntário' }).click();
	const [forum] = await Promise.all([context.waitForEvent('page'), page.getByRole('link', { name: 'Abrir o fórum em outra aba' }).click()]);

	// ---- On the forum: its own pages, found by the names of their fields
	// phpBB refuses a form sent in the same second it was opened: no person is
	// that fast. Hence the two short waits.
	await forum.locator('[name="agreed"]').waitFor();
	await forum.waitForTimeout(1100);
	await forum.locator('[name="agreed"]').click();
	await forum.locator('[name="username"]').fill(username);
	await forum.locator('[name="email"]').fill(email);
	await forum.locator('[name="new_password"]').fill(password);
	await forum.locator('[name="password_confirm"]').fill(password);
	await forum.waitForTimeout(1100);
	await forum.locator('input[type="submit"][name="submit"]').click();
	const confirmation = await linkInEmail(request, email);

	// ---- They come back too early: the account is not confirmed yet
	const logIn = async () => {
		await page.getByLabel('Usuário').fill(username);
		await page.getByLabel('Senha', { exact: true }).fill(password);
		await page.locator('main').getByRole('button', { name: 'Entrar' }).click();
	};
	await logIn();
	await expect(page.getByRole('alert')).toContainText('abra antes o link de confirmação');
	// The three steps are still there, under the form.
	await expect(page.getByRole('heading', { name: 'Ainda não tem conta?' })).toBeVisible();

	// ---- Confirmed, and now it works, on the page they wanted
	await forum.goto(confirmation);
	await logIn();
	await expect(page).toHaveURL(/\/voluntarios$/);
	await expectLoggedInAs(page, username);
	await expect(page.getByRole('button', { name: 'É minha primeira vez' })).toBeVisible();
});
