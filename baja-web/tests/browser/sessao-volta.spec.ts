/*
 * The session ends under an open page, and "Lembrar-me" brings it back.
 *
 * THE SITUATION. Somebody ticked "Lembrar-me", opened a form, and went to
 * another tab for two hours. The forum ended the session meanwhile, but it can
 * open a new one without the password. So the page asks the forum in the
 * background, and the person never sees "Sua sessão terminou". That message is
 * only for when it does not work.
 *
 * The real forum answers here. What happens with several saves at once, or an
 * old browser, is in src/lib/session/bringBack.spec.ts.
 */
import type { BrowserContext, Page, TestInfo } from '@playwright/test';
import { endSession, expect, expectLoggedInAs, fillLogin, logIn, PASSWORD, test } from './fixtures';
import { accountOf, cardOf } from './volunteers';

/** The address of the forum that the page requests in the background. */
const IN_THE_BACKGROUND = '**/app.php/baja/keepalive';

/** Opens "Meu perfil" with a clock the test controls, logging in on the way. */
async function openProfile(page: Page, info: TestInfo, rememberMe: boolean, who = 'lembrada') {
	await page.clock.install();
	await page.goto('/entrar?para=%2Fperfil');
	await fillLogin(page, accountOf(who, info), PASSWORD, rememberMe);
	await expect(cardOf(page, 'Identificação')).toBeVisible();
}

const nickname = (page: Page) => page.getByLabel('Como prefere ser chamado');

async function typeNickname(page: Page, text: string) {
	await cardOf(page, 'Identificação').getByRole('button', { name: 'Editar' }).click();
	await nickname(page).fill(text);
}

async function saveNickname(page: Page, text: string) {
	await cardOf(page, 'Identificação').getByRole('button', { name: 'Salvar' }).click();
	await expect(cardOf(page, 'Identificação')).toContainText('Salvo');
	await expect(cardOf(page, 'Identificação')).toContainText(text);
}

/** Writes down if any dialog opens from now on, also one that closes at once. */
async function watchForDialogs(page: Page) {
	await page.evaluate(() => {
		new MutationObserver(() => {
			if (document.querySelector('dialog[open]')) document.documentElement.dataset.dialogOpened = 'yes';
		}).observe(document.body, { subtree: true, attributes: true, attributeFilter: ['open'] });
	});
}
const expectNoDialogOpened = (page: Page) => expect(page.locator('html')).not.toHaveAttribute('data-dialog-opened');

/** The page asks every five minutes whether the person is still logged in. */
const letTimePass = (page: Page) => page.clock.fastForward('05:01');

/** Counts the requests to the forum, of every tab. */
function countVisits(context: BrowserContext): { count: number } {
	const visits = { count: 0 };
	context.on('request', (request) => {
		if (request.url().endsWith('/app.php/baja/keepalive')) visits.count++;
	});
	return visits;
}

test('with "Lembrar-me" it comes back in silence, and what was typed is saved', async ({ page, context }, info) => {
	await openProfile(page, info, true);
	await typeNickname(page, 'Lê');
	await watchForDialogs(page);
	await endSession(context);

	const forumAnswered = page.waitForResponse(IN_THE_BACKGROUND);
	await letTimePass(page);
	await forumAnswered;
	await expect(nickname(page)).toHaveValue('Lê');
	await saveNickname(page, 'Lê');
	await expectNoDialogOpened(page);
	await expectLoggedInAs(page, accountOf('lembrada', info));
});

test('without "Lembrar-me" the message opens, and the forum is not asked', async ({ page, context }, info) => {
	await openProfile(page, info, false);
	await typeNickname(page, 'Leninha');
	const visits = countVisits(context);
	await endSession(context);
	await letTimePass(page);
	await expect(page.getByRole('dialog')).toContainText('Sua sessão terminou');
	await expect(nickname(page)).toHaveValue('Leninha');
	expect(visits.count).toBe(0);
});

test('the forum does not answer: the message opens after a few seconds', async ({ page, context }, info) => {
	await openProfile(page, info, true);
	await typeNickname(page, 'Leninha');
	await context.route(IN_THE_BACKGROUND, () => {}); // never answers
	await endSession(context);

	const forumAsked = page.waitForRequest(IN_THE_BACKGROUND);
	await letTimePass(page);
	await forumAsked;
	const dialog = page.getByRole('dialog');
	await expect(dialog).toBeHidden();
	await page.clock.fastForward('00:06');
	await expect(dialog).toContainText('Sua sessão terminou');
	await expect(nickname(page)).toHaveValue('Leninha');
});

test('two tabs at once: only one asks the forum, and both go on', async ({ page, context }, info) => {
	// The forum changes the key when it is used. If both tabs showed the old
	// one, the second would log the person out of both.
	await openProfile(page, info, true, 'duasabas');
	const other = await context.newPage();
	await other.clock.install();
	await other.goto('/perfil');
	// One card in each tab, because two versions of the same one would be another test.
	await typeNickname(page, 'Dudinha');
	const contact = cardOf(other, 'Contato');
	await contact.getByRole('button', { name: 'Adicionar Contato' }).click();
	await contact.getByRole('textbox').fill('11 91111-1111');
	await watchForDialogs(page);
	await watchForDialogs(other);
	const visits = countVisits(context);
	await endSession(context);

	// For each tab it is over when our server says that somebody is logged in.
	const isBack = (tab: Page) =>
		tab.waitForResponse(async (response) => response.url().endsWith('/api/app/session') && (await response.json()).logged_in === true);
	await Promise.all([isBack(page), isBack(other), letTimePass(page), letTimePass(other)]);
	expect(visits.count).toBe(1);

	await saveNickname(page, 'Dudinha');
	await contact.getByRole('button', { name: 'Salvar' }).click();
	await expect(contact).toContainText('(11) 91111-1111');
	await expectNoDialogOpened(page);
	await expectNoDialogOpened(other);
	const key = (await context.cookies()).find((cookie) => cookie.name.endsWith('_k'));
	expect(key?.value, '"Lembrar-me" still works the next time').toBeTruthy();
});

test("somebody else's session comes back: the page says who, and keeps what was typed", async ({ page, context }, info) => {
	await openProfile(page, info, false);
	await typeNickname(page, 'Leninha');
	// juiz2 logs in, with "Lembrar-me", and this page does not notice: its
	// questions fail meanwhile, as with a bad connection.
	await page.route('**/api/app/session', (route) => route.abort());
	const other = await context.newPage();
	await context.clearCookies();
	await logIn(other, 'juiz2', true);
	await other.close();
	await endSession(context);
	await page.unroute('**/api/app/session');

	await letTimePass(page);
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Outra pessoa entrou neste navegador');
	await expect(dialog).toContainText('juiz2');
	await expect(nickname(page)).toHaveValue('Leninha');
});
