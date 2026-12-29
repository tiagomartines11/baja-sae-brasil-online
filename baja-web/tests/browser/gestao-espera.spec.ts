/*
 * After the result is out: HR calls people from the waitlist, and writes down
 * what somebody said by phone. In a real browser, against the real API and
 * database.
 *
 * WHO IS WHO (seed-volunteers.php). "rh" and "rh2" decide; "gerente" only
 * prepares. Each device has an event of its own, "Nacional da Espera de
 * celular", with a round for each test. In all of them Alba has a place, and
 * Bento and Clara wait. There are more places than when the selection ran.
 * After it, Clara said that she graduated last year, which is against a rule.
 */
import type { Locator, Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

const person = (page: Page, name: string): Locator => page.getByRole('main').getByRole('listitem').filter({ hasText: name });
const places = (page: Page): Locator => page.getByRole('combobox', { name: 'Lugar para preencher' });

async function open(page: Page, who: string, info: TestInfo, round: string, step: string) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `Nacional da Espera de ${info.project.name}: ${round}` });
	await page.getByRole('listitem').getByRole('link', { name: step, exact: true }).click();
	await expect(page.getByRole('heading', { level: 1, name: step })).toBeVisible();
}
/** Chooses the open place whose text has these words. */
async function choose(page: Page, words: string) {
	const option = places(page).getByRole('option').filter({ hasText: words });
	await places(page).selectOption((await option.getAttribute('value')) ?? '');
}

test.beforeEach(({ page }) => slowAnswers(page));

test('two people are called, and one of them for two days', async ({ page, browser }, info) => {
	// Before: Bento reads that he waits.
	const bento = await (await browser.newContext()).newPage();
	await openAs(bento, accountOf('espera2', info));
	await expect(bento.getByRole('main')).toContainText(/Etapa presencial\s*Lista de espera/);

	await open(page, 'rh', info, 'Etapa presencial', 'Lista de espera');
	await expect(page.getByText('1 de 3 pessoas com lugar.')).toBeVisible();
	await choose(page, 'Faltam 2 de 2, 2 pessoas cabem');
	await expect(person(page, 'Bento Benquisto')).toContainText('1º da espera');
	await expect(person(page, 'Bento Benquisto').getByRole('link', { name: /WhatsApp/ })).toBeVisible();
	await person(page, 'Bento Benquisto').getByRole('button', { name: /^Chamar/ }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByRole('button', { name: 'Chamar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escreva o motivo.');
	await dialog.getByLabel(/^Também em/).selectOption({ label: 'Projeto' });
	await dialog.getByLabel(/^Motivo/).fill('Faltou gente');
	await dialog.getByRole('button', { name: 'Chamar' }).click();
	await expect(dialog).toHaveCount(0);

	// He stays in the list, marked. The other day has nobody missing any more.
	await expect(person(page, 'Bento Benquisto')).toContainText('Chamada feita');
	await expect(page.getByText('2 de 3 pessoas com lugar.')).toBeVisible();
	await expect(places(page).getByRole('option')).toHaveText(['Escolha', /Falta 1 de 2, 1 pessoa cabe$/]);
	await bento.goto(`/voluntarios/inscricao?evento=teste-espera-${info.project.name}`);
	await expect(bento.getByRole('main')).toContainText(/Etapa presencial\s*Selecionado/);
	await expect(bento.getByRole('listitem').filter({ hasText: 'Etapa presencial' }).getByRole('button', { name: 'Confirmar que vou' })).toBeVisible();
	await bento.context().close();

	// Clara does not meet a rule now. HR reads that, and has to say so.
	await expect(person(page, 'Clara Corrigida')).toContainText('Não atende à regra');
	await person(page, 'Clara Corrigida').getByRole('button', { name: /^Chamar/ }).click();
	await dialog.getByLabel(/^Motivo/).fill('Já ajudou antes');
	await dialog.getByRole('button', { name: 'Chamar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Marque que leu os avisos, ou cancele.');
	await dialog.getByRole('checkbox', { name: 'Li os avisos e quero chamar mesmo assim' }).check();
	await dialog.getByRole('button', { name: 'Chamar' }).click();
	await expect(dialog).toHaveCount(0);
	await expect(page.getByText('3 de 3 pessoas com lugar.')).toBeVisible();
	await expect(page.getByText('A rodada está cheia')).toBeVisible();
	await expect(page.getByText('Este lugar está completo.')).toBeVisible();
	await expect(person(page, 'Clara Corrigida').getByRole('button', { name: /^Chamada feita/ })).toBeVisible();
	expect(page.url()).not.toMatch(/ento|lara/);
});

test('what somebody said by phone, while a colleague has the old list', async ({ page, browser }, info) => {
	await open(page, 'rh', info, 'Relatórios', 'Pessoas da rodada');
	await expect(page.getByText('3 pessoas', { exact: true })).toBeVisible();
	const colleague = await (await browser.newContext()).newPage();
	await open(colleague, 'rh2', info, 'Relatórios', 'Pessoas da rodada');
	await expect(person(colleague, 'Alba Aceita')).toContainText('Selecionado');

	const decide = async (on: Page, name: string, decision: string, reason: string) => {
		await person(on, name).getByRole('button', { name: /^Decidir/ }).click();
		await on.getByRole('dialog').getByRole('radio', { name: decision }).check();
		await on.getByRole('dialog').getByLabel(/^Motivo/).fill(reason);
		await on.getByRole('dialog').getByRole('button', { name: 'Guardar' }).click();
	};
	await decide(page, 'Alba Aceita', 'Desistiu', 'Vai viajar');
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expect(person(page, 'Alba Aceita').getByText('Desistiu', { exact: true })).toBeVisible();
	await expect(page.getByText('agora desistiu.')).toBeVisible();

	await decide(colleague, 'Alba Aceita', 'Confirmou', 'Ligou para mim');
	await expect(colleague.getByRole('dialog').getByRole('alert')).toContainText('Nada foi feito.');
	await colleague.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
	await colleague.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(person(colleague, 'Alba Aceita').getByText('Desistiu', { exact: true })).toBeVisible();
	await colleague.context().close();

	await person(page, 'Alba Aceita').getByRole('button', { name: /^Histórico/ }).click();
	await expect(page.getByRole('dialog').getByRole('listitem').first()).toContainText(`De Selecionado para Desistiu, por ${accountOf('rh', info)} (RH)`);
	await expect(page.getByRole('dialog').getByRole('listitem').first()).toContainText('Vai viajar');
	await page.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();

	// Found by state and by name. Neither is in an address.
	await page.getByLabel('Situação').selectOption({ label: 'Lista de espera' });
	await expect(page.getByText('2 pessoas', { exact: true })).toBeVisible();
	await page.getByRole('searchbox').fill('clara');
	await page.getByRole('searchbox').press('Enter');
	await expect(page.getByText('1 pessoa', { exact: true })).toBeVisible();
	expect(page.url()).not.toContain('lara');

	// Her place is one more to fill.
	await page.getByRole('link', { name: 'Todos os passos' }).click();
	await page.getByRole('listitem').getByRole('link', { name: 'Lista de espera', exact: true }).click();
	await expect(page.getByText('0 de 3 pessoas com lugar.')).toBeVisible();
	await expect(places(page).getByRole('option')).toHaveCount(3);
});

test('somebody is called with the keyboard alone', async ({ page }, info) => {
	await open(page, 'rh', info, 'Relatório de custos', 'Lista de espera');
	await places(page).focus();
	await page.keyboard.press('ArrowDown');
	const call = person(page, 'Bento Benquisto').getByRole('button', { name: /^Chamar/ });
	await expect(call).toBeVisible();
	await call.press('Enter');
	const dialog = page.getByRole('dialog');
	await dialog.getByLabel(/^Motivo/).focus();
	await page.keyboard.type('Faltou gente');
	await page.keyboard.press('Tab');
	await page.keyboard.press('Enter');
	await expect(dialog).toHaveCount(0);
	await expect(person(page, 'Bento Benquisto')).toContainText('Chamada feita');
	// The keyboard goes on from here, not from the top of the page.
	await expect(person(page, 'Bento Benquisto').getByRole('button', { name: /^Chamada feita/ })).toBeFocused();
});

test('whoever only prepares reads both pages, and calls nobody', async ({ page }, info) => {
	await open(page, 'gerente', info, 'Relatório de projeto', 'Lista de espera');
	await choose(page, 'Falta 1 de 1');
	await expect(person(page, 'Bento Benquisto')).toBeVisible();
	await expect(page.getByRole('button', { name: /^Chamar/ })).toHaveCount(0);
	await page.getByRole('link', { name: 'Todos os passos' }).click();
	await page.getByRole('listitem').getByRole('link', { name: 'Pessoas da rodada', exact: true }).click();
	await expect(person(page, 'Alba Aceita')).toBeVisible();
	await expect(page.getByRole('button', { name: /^Histórico/ })).toHaveCount(3);
	await expect(page.getByRole('button', { name: /^Decidir/ })).toHaveCount(0);
});
