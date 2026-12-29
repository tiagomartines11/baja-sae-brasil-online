/*
 * Início, the front page: the pages each person's roles open.
 *
 * Which role opens what is tested in PHP (HomeTest.php), for every role. Here
 * the question is whether the page shows what the server answered, and what it
 * says when there is nothing to show.
 */
import type { Locator, Page } from '@playwright/test';
import { barPlaces, expect, expectBarFits, expectLoggedInAs, fillLogin, logIn, resizeWindow, test } from './fixtures';
import { accountOf } from './volunteers';

/*
 * Somebody who is not logged in.
 *
 * The page itself has only a welcome and no buttons: it says to use the menu.
 * So the menu has to work for everybody. If "Entrar" or "Resultados" could not
 * be reached from here, a visitor would be stuck on the first page they see.
 * Every test below runs on a phone, where the sections are inside the menu
 * button, and on a computer, where they are in the bar. Reaching the results
 * by pressing the link is tested for every site, in resultados.spec.ts.
 */
const WELCOME = 'Bem-vindo ao portal Baja SAE BRASIL. Selecione uma opção no menu.';

/** The link to the results that is on the screen; on a phone, only after the menu is opened. */
const resultsLink = (page: Page) => page.getByRole('link', { name: 'Resultados', exact: true });
const menuButton = (page: Page) => page.getByRole('button', { name: 'Menu', exact: true });

test('a visitor reads the welcome, and nothing else', async ({ page }) => {
	await page.goto('/');
	await expect(page.locator('main p')).toHaveText(WELCOME);
	await expect(page.getByRole('heading', { name: 'Início' })).toBeVisible();
	await expect(page.locator('main').getByRole('link')).toHaveCount(0);
	await expect(page.locator('main').getByRole('button')).toHaveCount(0);
	await expect(page.getByRole('alert')).toHaveCount(0);
});

test('a visitor reaches the login from the front page, and comes back logged in', async ({ page }) => {
	// "Entrar" is in the bar at every width, so a phone needs no menu for it.
	await page.goto('/');
	await page.getByRole('link', { name: 'Entrar' }).click();
	await expect(page).toHaveURL(/\/entrar/);
	await fillLogin(page, 'juiz1');
	await expect(page).toHaveURL('/');
	await expectLoggedInAs(page, 'juiz1');
});

/**
 * Presses Tab, as somebody without a mouse does, until the keyboard is on the
 * wanted element. Fails when Tab never gets there.
 */
async function tabTo(page: Page, wanted: Locator) {
	const isThere = () => wanted.evaluate((element) => element === document.activeElement);
	for (let presses = 0; presses < 15; presses++) {
		await page.keyboard.press('Tab');
		if (await isThere()) return;
	}
	throw new Error('15 presses of Tab did not reach it');
}

test('the keyboard alone reaches the results', async ({ page, isMobile }) => {
	// Some people cannot use a mouse or a touch screen, and screen readers
	// move the same way: Tab goes to the next link or button, Enter presses it.
	await page.goto('/');
	await expect(page.locator('main p')).toHaveText(WELCOME);
	if (isMobile) {
		await tabTo(page, menuButton(page));
		await page.keyboard.press('Enter');
	}
	await tabTo(page, resultsLink(page));
	await page.keyboard.press('Enter');
	await expect(page).toHaveURL(/\/resultados/);
});

test('the keyboard alone reaches the login', async ({ page }) => {
	await page.goto('/');
	const logInLink = page.getByRole('link', { name: 'Entrar' });
	await expect(logInLink).toBeVisible();
	await tabTo(page, logInLink);
	await page.keyboard.press('Enter');
	await expect(page).toHaveURL(/\/entrar/);
});

test('nothing moves for a visitor when a slow answer about the login arrives', async ({ page }) => {
	// The page is drawn before it knows whether somebody is logged in. When
	// the answer comes, the welcome takes the place of the grey boxes. The
	// heading above must not jump, and fixtures.ts fails the test if anything
	// else on the page is pushed around.
	await page.route('**/api/app/**', async (route) => {
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
	await page.goto('/');
	const heading = page.getByRole('heading', { name: 'Início' });
	await expect(page.getByRole('status', { name: 'Carregando' })).toBeVisible();
	const before = await heading.boundingBox();
	await expect(page.locator('main p')).toHaveText(WELCOME);
	expect(await heading.boundingBox()).toEqual(before);
});

test('the base domain opens the front page of the app', async ({ page }) => {
	// What people type is baja.local (bajasaebrasil.net in production), and
	// old links have paths that no longer exist. All of them must end on the
	// app's front page, and on its address, not only with its content.
	for (const address of ['http://baja.local/', 'http://baja.local/pagina-antiga?x=1']) {
		await page.goto(address);
		await expect(page).toHaveURL('http://app.baja.local/');
		await expect(page.locator('main p')).toHaveText(WELCOME);
	}
});

test('a judge sees the links of their roles, and a link opens', async ({ page }) => {
	await logIn(page, 'juiz1');
	await page.goto('/?evt=26BR');
	const { items } = await (await page.request.get('/api/app/home?evt=26BR')).json();
	expect(items.length).toBeGreaterThan(0);
	await expect(page.locator('main li a:not(.second)')).toHaveText(items.map((item: { label: string }) => item.label));

	// A prova whose scores are typed in the app opens there, and today's page
	// stays one press away.
	const scored = items.find((item: { scores_prova: string | null; counts_laps: boolean }) => item.scores_prova !== null && !item.counts_laps);
	const row = page.locator('main li').filter({ has: page.getByRole('link', { name: scored.label, exact: true }) }).first();
	await expect(row.getByRole('link', { name: scored.label, exact: true })).toHaveAttribute('href', `/notas?evt=26BR&p=${scored.scores_prova}`);

	// The other link leads to the judge area, on another host. The same login
	// must be good there: nobody should type the password twice.
	await row.getByRole('link', { name: 'Página antiga' }).click();
	await expect(page).toHaveURL(scored.url);
	await expect(page.getByLabel('Senha', { exact: true })).toHaveCount(0);
	await expect(page.locator('body')).toContainText('Voltar');
});

/*
 * The volunteers' side has roles too: HR, whoever leads an activity, and the
 * kitchen, which reads one list and nothing else. Each finds their own pages
 * here, beside the links of the event's roles, and nobody else's.
 */
for (const { who, sees, not } of [
	{ who: 'rh', sees: ['Gestão de voluntários', 'Lista da cozinha'], not: ['Atividades que lidero'] },
	{ who: 'lider', sees: ['Atividades que lidero'], not: ['Gestão de voluntários', 'Lista da cozinha'] },
	{ who: 'bufe', sees: ['Lista da cozinha'], not: ['Gestão de voluntários', 'Atividades que lidero'] }
]) {
	test(`the volunteers' pages, for the account "${who}"`, async ({ page }, info) => {
		await logIn(page, accountOf(who, info));
		const link = (name: string) => page.getByRole('main').getByRole('link', { name, exact: true });
		for (const name of sees) await expect(link(name)).toBeVisible();
		for (const name of not) await expect(link(name)).toHaveCount(0);
	});
}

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

test('the certificates open from the menu, on this domain', async ({ page, isMobile }) => {
	// People who took part in an event look for their certificate here, most of
	// them on a phone and without an account. It is another site, like the
	// forum, so the press must really leave the app and arrive there.
	await page.goto('/');
	if (isMobile) await page.getByRole('button', { name: 'Menu', exact: true }).click();
	await page.getByRole('link', { name: 'Certificados', exact: true }).click();
	await expect(page).toHaveURL(/^http:\/\/certificado\.baja\.local\//);
	await expect(page).toHaveTitle(/Certificados/);
});

test('in the narrowest window, the bar fits and does not move when the name arrives', async ({ page, isMobile }) => {
	// The bar is drawn before the server says who is logged in. The name, long
	// here, then needs room beside links that already fill the bar. It must be
	// cut short instead of pushing them: somebody may be about to press one.
	await logIn(page, 'orientador1');
	await page.route('**/api/app/**', async (route) => {
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
	// Beside an account the sections are in the bar from 840px up: that is
	// where it is fullest. One pixel less, and they are only in the menu.
	for (const { width, sections } of isMobile ? [{ width: 320, sections: 0 }] : [{ width: 720, sections: 0 }, { width: 839, sections: 0 }, { width: 840, sections: 5 }, { width: 904, sections: 5 }]) {
		await resizeWindow(page, width);
		await page.goto('/');
		await expect(page.getByRole('status', { name: 'Carregando' })).toBeVisible();
		await expect(page.locator('.bar-inner > .sections a:visible')).toHaveCount(sections);
		const before = await barPlaces(page);
		await expectLoggedInAs(page, 'orientador1');
		await expectBarFits(page);
		expect(await barPlaces(page)).toEqual(before);
		// "Sair" is in the bar on a computer; it must not be pushed out of its box.
		const cutOff = await page.locator('.bar .bar-end > .account').evaluate((box) => box.scrollWidth - box.clientWidth);
		expect(cutOff).toBe(0);
	}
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
