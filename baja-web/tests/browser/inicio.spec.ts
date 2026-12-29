/*
 * Início, the front page: the pages each person's roles open.
 *
 * Which role opens what is tested in PHP (HomeTest.php), for every role. Here
 * the question is whether the page shows what the server answered, and what it
 * says when there is nothing to show.
 */
import { expect, expectLoggedInAs, logIn, test } from './fixtures';
import { accountOf } from './volunteers';

test('a visitor is invited to log in and sees no error', async ({ page }) => {
	await page.goto('/');
	await expect(page.locator('main').getByRole('link', { name: 'Entrar' })).toBeVisible();
	await expect(page.getByRole('alert')).toHaveCount(0);
});

test('a judge sees the links of their roles, and a link opens', async ({ page }) => {
	await logIn(page, 'juiz1');
	await page.goto('/?evt=26BR');
	const { items } = await (await page.request.get('/api/app/home?evt=26BR')).json();
	expect(items.length).toBeGreaterThan(0);
	await expect(page.locator('main li a')).toHaveText(items.map((item: { label: string }) => item.label));

	// The link leads to the judge area, on another host. The same login must
	// be good there: nobody should type the password twice.
	await page.locator('main li a').first().click();
	await expect(page).toHaveURL(items[0].url);
	await expect(page.getByLabel('Senha', { exact: true })).toHaveCount(0);
	await expect(page.locator('body')).toContainText('Voltar');
});

test('the event menu changes the event and the address', async ({ page }) => {
	await logIn(page, 'superadmin');
	const { event, events } = await (await page.request.get('/api/app/home')).json();
	const other = events.find((candidate: { id: string }) => candidate.id !== event.id);

	await page.getByRole('button', { name: event.title }).click();
	await page.getByRole('dialog').getByRole('button', { name: other.title, exact: true }).click();
	await expect(page).toHaveURL(`/?evt=${other.id}`);
	await expect(page.getByRole('button', { name: other.title })).toBeVisible();

	// In the address, so "back" and a shared link work.
	await page.goBack();
	await expect(page.getByRole('button', { name: event.title })).toBeVisible();
});

test('somebody without roles reads that there is nothing yet, not that something failed', async ({ page }) => {
	// Most volunteers: they have a forum account and no role so far.
	await logIn(page, 'orientador1');
	await expect(page.locator('main')).toContainText('Por enquanto não há nada aqui para você');
	await expect(page.getByRole('alert')).toHaveCount(0);
});

/*
 * The caterer has one permission, and who leads an activity has another. Both
 * read "não há nada aqui para você" here, although each has a page.
 */
for (const [who, name, heading] of [['bufe', 'Lista da cozinha', 'Lista da cozinha'], ['lider', 'Atividades que lidero', 'Atividades que lidero']]) {
	test(`somebody with a small role finds their page: ${name}`, async ({ page }, info) => {
		await logIn(page, accountOf(who, info));
		const main = page.locator('main');
		await expect(main).not.toContainText('não há nada aqui para você');
		await main.getByRole('link', { name, exact: true }).click();
		await expect(page.getByRole('heading', { level: 1, name: heading })).toBeVisible();
	});
}

test('an event without permission says so and offers the way back', async ({ page }) => {
	await logIn(page, 'juiz1');
	await page.goto('/?evt=99ZZ');
	await expect(page.locator('main')).toContainText('Você não tem acesso a este evento');
	await page.getByRole('link', { name: 'Ver os meus eventos' }).click();
	await expect(page).toHaveURL('/');
	await expect(page.locator('main li a').first()).toBeVisible();
});

test('with the server down, the page says so, and "Tentar de novo" works', async ({ page }) => {
	await logIn(page, 'juiz1');
	await page.route('**/api/app/**', (route) => route.abort());
	await page.goto('/');
	await expect(page.locator('main')).toContainText('Sem conexão com o servidor');

	await page.unroute('**/api/app/**');
	await page.getByRole('button', { name: 'Tentar de novo' }).click();
	await expect(page.locator('main li a').first()).toBeVisible();
	await expectLoggedInAs(page, 'juiz1');
});

for (const username of ['juiz1', 'orientador1']) {
	test(`nothing moves while slow answers arrive, for ${username}`, async ({ page }) => {
		// The bar and the list are drawn before the server has answered.
		// fixtures.ts fails the test if the answers push anything around.
		await logIn(page, username);
		await page.route('**/api/app/**', async (route) => {
			await new Promise((done) => setTimeout(done, route.request().url().includes('/session') ? 300 : 700));
			await route.continue();
		});
		await page.goto('/');
		await expect(page.getByRole('status', { name: 'Carregando' })).toBeVisible();
		await expectLoggedInAs(page, username);
		await expect(page.getByRole('status', { name: 'Carregando' })).toHaveCount(0);
	});
}
