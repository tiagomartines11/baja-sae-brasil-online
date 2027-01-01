/*
 * Who leads an activity moves their own people, on a computer and standing with a
 * phone, and everybody who has to know reads it (BAJAAPP-174). In a real browser,
 * against the real API and database.
 *
 * WHO IS WHO (seed-allocation.php, the event "lidera"). Lena leads Projeto, and
 * with it Suspensão, which is part of it. HR already told everybody:
 *
 *     Projeto      1 of 2   Nara
 *     Suspensão    1 of 1   Ravi
 *     Final        1 of 1   Otto, who is none of Lena's business
 */
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

const button = (where: Page | Locator, name: string | RegExp): Locator => where.getByRole('button', { name });
/** The name is only for who cannot see the page, and the browser puts a space before it. */
const moveButton = (page: Page, name = ''): Locator => button(page, new RegExp(`^Mudar de lugar ?: ${name}`));
const activity = (page: Page, name: string): Locator => page.getByRole('main').locator('section').filter({ has: page.getByRole('heading', { level: 2, name: new RegExp(`^${name}`) }) });

test.beforeEach(({ page }) => slowAnswers(page));

/*
 * 1. Nara and Ravi swap: two touches, the review, and "Salvar". Before the last
 *    one nothing is saved.
 * 2. Ravi goes back to Suspensão, which is full by then. Nobody has to leave: it has
 *    two people where one was asked for.
 * 3. "Mudanças" has the three moves. Lena turns its e-mail off for herself.
 * 4. HR reads the same three moves, and who made them.
 *
 * Nothing moves without a touch in the whole test: fixtures.ts watches that.
 */
test('a leader swaps two people, fills a full place, and HR reads who did it', async ({ page, browser }, info) => {
	test.slow();
	await openAs(page, accountOf('lideranca', info), '/voluntarios/lideranca');
	await expect(activity(page, 'Projeto')).toContainText('1 de 2');
	await expect(activity(page, 'Projeto')).toContainText('Nara Liderada');
	await expect(activity(page, 'Suspensão')).toContainText('1 de 1');
	await expect(page.getByRole('main')).not.toContainText('Otto Alheio');

	// Looks at it, and gives up.
	const dialog = page.getByRole('dialog');
	await moveButton(page, 'Nara').click();
	await button(dialog, 'Trocar com alguém').click();
	await button(dialog, /^Ravi Liderado/).click();
	await expect(dialog.getByRole('heading', { name: 'Confira antes de salvar' })).toBeFocused();
	await expect(dialog).toContainText(/Nara Liderada .*: Projeto, 08:00 às 18:00 → Suspensão, 08:00 às 18:00/);
	await expect(dialog).toContainText('O RH vê quem mudou, e pode desfazer.');
	await button(dialog, 'Fechar').click();
	await expect(activity(page, 'Projeto')).toContainText('Nara Liderada');

	// The same again, and saves.
	await moveButton(page, 'Nara').click();
	await button(dialog, 'Trocar com alguém').click();
	await button(dialog, /^Ravi Liderado/).click();
	await button(dialog, 'Salvar e avisar Nara e Ravi').click();
	// Both read something new, so both are told at once. How many others HR has to tell is not for Lena.
	await expect(dialog.getByText(/^Aviso enviado/)).toHaveCount(2);
	await expect(dialog.getByRole('link', { name: 'Ver quem' })).toHaveCount(0);
	await button(dialog, 'Pronto').click();
	await expect(activity(page, 'Suspensão')).toContainText('Nara Liderada');
	await expect(activity(page, 'Projeto')).toContainText('Ravi Liderado');

	// A full activity takes one more.
	await moveButton(page, 'Ravi').click();
	await button(dialog, /^Suspensão/).click();
	await expect(dialog).toContainText('Suspensão: 1 de 1 → 2 de 1');
	await button(dialog, /^Salvar/).click();
	await button(dialog, 'Pronto').click();
	await expect(activity(page, 'Suspensão')).toContainText('2 de 1');
	await expect(activity(page, 'Projeto')).toContainText('0 de 2');

	// The list of changes, and the e-mail about it.
	await button(page, 'Mudanças').click();
	await expect(page.getByText('3 mudanças')).toBeVisible();
	await expect(page.getByRole('row').filter({ hasText: 'Ravi Liderado' })).toHaveCount(2);
	await expect(page.getByText(/vai para vol-lideranca-.*@exemplo\.invalid/)).toBeVisible();
	await button(page, 'Não quero este e-mail').click();
	await button(dialog, 'Parar').click();
	await button(dialog, 'Pronto').click();
	await expect(page.getByText(/^Você desligou o e-mail sobre mudanças/)).toBeVisible();
	// The address that the e-mail has opens this same list.
	await page.goto(`${new URL(page.url()).pathname}?ver=mudancas`);
	await expect(button(page, 'Quero receber o e-mail')).toBeVisible();

	// HR has no volunteer record in these tests, so it also reads why it gets no e-mail.
	const hr = await (await browser.newContext()).newPage();
	await slowAnswers(hr);
	await openAs(hr, accountOf('rh', info), STEPS);
	await roundPicker(hr).selectOption({ label: `Alocação de Quem Lidera de ${info.project.name}: Etapa presencial` });
	await hr.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await hr.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name: 'Mudanças' }).click();
	await expect(hr.getByText(/não tem um cadastro de voluntário ligado à sua conta/)).toBeVisible();
	await expect(hr.getByRole('link', { name: 'Criar o meu cadastro' })).toBeVisible();
	await hr.getByLabel('Mostrar').selectOption({ label: 'Quem lidera' });
	await expect(hr.getByText('3 mudanças')).toBeVisible();
	await expect(hr.getByRole('row').filter({ hasText: /vol-lideranca-.* \(quem lidera\)/ })).toHaveCount(3);
	await hr.context().close();
});

/* With the keyboard only: the window opens, Escape closes it, and the focus is back where it was. */
test('the window of a move, without a mouse', async ({ page }, info) => {
	await openAs(page, accountOf('lideranca', info), '/voluntarios/lideranca');
	await button(page, 'Quem vai trabalhar').click();
	const first = moveButton(page).first();
	await first.focus();
	await page.keyboard.press('Enter');
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('heading', { level: 2 })).toBeFocused();
	await page.keyboard.press('Escape');
	await expect(dialog).toHaveCount(0);
	await expect(first).toBeFocused();
});
