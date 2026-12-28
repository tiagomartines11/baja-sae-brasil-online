/*
 * At the event's desk somebody is missing, and a person who never signed up can
 * work. HR gives them a place. In a real browser, against the real API and
 * database (seed-allocation.php makes the event "Balcão": one place is free in
 * Projeto, and Sara and Tomé work already).
 *
 * "balcao" has the extra role "Inclusão de última hora". "rh2" does not.
 */
import type { Locator, Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

const button = (where: Page | Locator, name: string | RegExp): Locator => where.getByRole('button', { name });

async function openPeople(page: Page, who: string, info: TestInfo) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `Balcão de ${info.project.name}: Etapa presencial` });
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await page.getByRole('link', { name: 'Pessoas', exact: true }).click();
	await expect(button(page, /^Sara Escalada/).first()).toBeVisible();
}
async function search(dialog: Locator, by: string, typed: string) {
	await dialog.getByRole('radio', { name: by }).check();
	await dialog.getByRole('textbox', { name: `${by} da pessoa` }).fill(typed);
	await button(dialog, 'Procurar').click();
}

test.beforeEach(({ page }) => slowAnswers(page));

/*
 * The whole way, with somebody new:
 *
 *   1. HR searches by e-mail. Sara is found, and has a place already
 *   2. searches for the new person: nobody. Only now does the form open
 *   3. one field is wrong, and its message is beside it
 *   4. HR chooses Projeto, reads what this means, and has to say why
 *   5. it is saved. The person is marked in both lists, and gets the link at another address,
 *      because the first one was mistyped
 */
test('somebody who never signed up gets a place', async ({ page }, info) => {
	await openPeople(page, 'balcao', info);
	await button(page, '+ Incluir quem não se inscreveu').click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByText('Isto pula a inscrição normal.')).toBeVisible();

	await search(dialog, 'E-mail', `vol-balcao1-${info.project.name}@exemplo.invalid`);
	await expect(dialog.getByText('Já tem lugar nesta parte do evento.')).toBeVisible();
	await expect(button(dialog, 'É esta pessoa')).toHaveCount(0);
	await button(dialog, 'Voltar').click();

	const email = `urso-${info.project.name}@exemplo.invalid`;
	await search(dialog, 'E-mail', email);
	await expect(dialog.getByRole('heading', { name: 'Quem é a pessoa?' })).toBeFocused();
	await expect(dialog.getByLabel('E-mail')).toHaveValue(email);
	await dialog.getByLabel('Nome').fill(`Úrsula Urgente ${info.project.name}`);
	await dialog.getByLabel('Celular').fill('12');
	await dialog.getByLabel('É de outro país e não tem CPF').check();
	await dialog.getByRole('radio', { name: 'Não' }).check();
	await button(dialog, 'Continuar').click();
	await button(dialog, /^Projeto/).click();

	// Back in the form, with what was typed still there.
	await expect(dialog.getByRole('heading', { name: 'Quem é a pessoa?' })).toBeFocused();
	await expect(dialog.getByLabel('Nome')).toHaveValue(/^Úrsula/);
	await dialog.getByLabel('Celular').fill(info.project.name === 'celular' ? '11 93333-1111' : '11 93333-2222');
	await button(dialog, 'Continuar').click();
	await button(dialog, /^Projeto/).click();

	await expect(dialog.getByRole('heading', { name: 'Confira antes de salvar' })).toBeFocused();
	await expect(dialog.getByText('continua “em análise”')).toBeVisible();
	await button(dialog, 'Salvar e avisar').click();
	await expect(dialog.getByText('Escolha o motivo.')).toBeVisible();
	await dialog.getByRole('group', { name: 'Só o RH lê' }).getByRole('radio', { name: 'Faltou alguém' }).check();
	await button(dialog, 'Salvar e avisar').click();
	await expect(dialog.getByRole('heading', { name: 'Mudança salva' })).toBeFocused();
	await expect(dialog.getByRole('listitem').filter({ hasText: 'Úrsula' })).toContainText('Aviso enviado');
	await button(dialog, 'Pronto').click();

	await expect(button(page, /^Úrsula Urgente.*Não disse se pode/).first()).toBeVisible();

	// "Só quem falta completar o cadastro" leaves only her.
	await button(page, 'Só quem falta completar o cadastro').click();
	await expect(button(page, /^Sara Escalada/)).toHaveCount(0);
	await button(page, /^Úrsula Urgente/).first().click();
	await expect(dialog.getByText('falta completar o cadastro')).toBeVisible();
	await button(dialog, 'Mandar de novo o link do cadastro').click();
	const link = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: 'Mandar de novo o link do cadastro?' }) });
	// The first link still waits to leave. But its address was wrong.
	await button(link, 'Mandar o link').click();
	await expect(link.getByText('O link já está na fila')).toBeVisible();
	await link.getByRole('textbox').fill(`ursula-${info.project.name}@exemplo.invalid`);
	await button(link, 'Mandar o link').click();
	await expect(link.getByText('O link sai em alguns minutos.')).toBeVisible();
	await button(link, 'Pronto').click();
	await button(dialog, 'Fechar').click();
	// Nothing of a person is ever in an address.
	expect(page.url()).not.toMatch(/urso|rsula/i);
});

/* HR without the extra role sees no button, and reads who can do it. */
test('who may not include people reads who can', async ({ page }, info) => {
	await openPeople(page, 'rh2', info);
	await expect(page.getByText('Inclusão de última hora')).toBeVisible();
	await expect(button(page, '+ Incluir quem não se inscreveu')).toHaveCount(0);
});
