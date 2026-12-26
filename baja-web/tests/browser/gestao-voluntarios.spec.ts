/*
 * HR's pages about the registrations, in a real browser against the real
 * forum, API and database.
 *
 * WHO IS WHO (seed-volunteers.php). "rh" and "rh2" decide; "rh" may also read
 * CPFs and sensitive texts. "gerente" sees and does not decide. "aero" is HR
 * of another program. The volunteers have the device in their names, because
 * the phone and the computer run at the same time in one database: each test
 * searches for its own people, as HR would.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { accountOf, linksOf, openAs, slowAnswers } from './volunteers';

const LIST = '/gestao/voluntarios?prog=BAJA';
const record = (info: TestInfo) => `/gestao/voluntarios/cadastro?prog=BAJA&id=${linksOf(info).record}`;

async function search(page: Page, text: string) {
	await page.getByLabel('Nome, apelido ou e-mail').fill(text);
	await page.getByRole('button', { name: 'Buscar' }).click();
}

/** Finds somebody in the list and opens their record. */
async function openRecord(page: Page, name: string) {
	await search(page, name);
	await page.getByRole('link', { name }).click();
	await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();
}

const decision = (page: Page) => page.getByRole('region', { name: 'Decisão' });

test.beforeEach(({ page }) => slowAnswers(page));

test('HR approves somebody with the suggested rank, and the person reads it', async ({ page, browser }, info) => {
	const name = `Dalva Decidida de ${info.project.name}`;
	await logIn(page, accountOf('rh', info));
	await page.getByRole('main').getByRole('link', { name: 'Voluntários', exact: true }).click();
	await openRecord(page, name);
	// The name was searched, and is in no address: those stay in logs and in the history.
	expect(page.url()).not.toContain('Dalva');
	await expect(page.getByText('Sugerido: Assessor Técnico')).toBeVisible();

	await decision(page).getByRole('button', { name: 'Aprovar', exact: true }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByLabel('Cargo')).toHaveValue(/\d+/);
	await dialog.getByLabel(/^Anotação/).fill('Só o RH pode ler isto');
	await dialog.getByRole('button', { name: 'Aprovar' }).click();
	await expect(decision(page).getByText('Aprovado')).toBeVisible();
	await expect(page.getByText('Só para o RH: Só o RH pode ler isto')).toBeVisible();

	// She is not waiting any more. The search is as HR left it.
	await page.getByRole('link', { name: 'Voltar para a lista' }).click();
	await expect(page.getByLabel('Nome, apelido ou e-mail')).toHaveValue(name);
	await expect(page.getByText('Ninguém está esperando, com esses filtros.')).toBeVisible();

	const hers = await browser.newPage();
	await openAs(hers, accountOf('decidir', info));
	await expect(hers.getByText('Aprovado', { exact: true })).toBeVisible();
	await expect(hers.getByText('Só o RH pode ler isto')).toHaveCount(0);
	await hers.close();
});

test('two people of HR: the second one is told that it was already decided', async ({ page, browser }, info) => {
	const name = `Duda Disputada de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), LIST);
	await openRecord(page, name);
	await decision(page).getByRole('button', { name: 'Aprovar', exact: true }).click();

	// Meanwhile a colleague, on another computer, does not approve her.
	const colleague = await (await browser.newContext()).newPage();
	await openAs(colleague, accountOf('rh2', info), LIST);
	await openRecord(colleague, name);
	await decision(colleague).getByRole('button', { name: 'Não aprovar' }).click();
	// Each text says who reads it, and both are needed.
	await colleague.getByRole('dialog').getByLabel(/a pessoa vai ler/).fill('Não foi possível aprovar.');
	await colleague.getByRole('dialog').getByRole('button', { name: 'Não aprovar' }).click();
	await expect(colleague.getByRole('alert')).toHaveText('Escreva o motivo, só para o RH.');
	await colleague.getByRole('dialog').getByLabel(/^Motivo/).fill('Motivo interno');
	await colleague.getByRole('dialog').getByRole('button', { name: 'Não aprovar' }).click();
	await expect(decision(colleague).getByText('Não aprovado')).toBeVisible();
	await colleague.context().close();

	// The first one presses "Aprovar", twice. It never goes through.
	const dialog = page.getByRole('dialog');
	for (let press = 0; press < 2; press++) {
		await dialog.getByRole('button', { name: 'Aprovar' }).click();
		await expect(dialog.getByRole('alert')).toContainText('agora está “Não aprovado”. Nada foi feito.');
	}
	await dialog.getByRole('button', { name: 'Cancelar' }).click();
	await expect(page.getByText('Só para o RH: Motivo interno')).toBeVisible();
	await expect(decision(page).getByRole('button', { name: 'Reabrir o cadastro' })).toBeVisible();
});

test('asking for something, which the person answers', async ({ page, browser }, info) => {
	const name = `Pedro Perguntado de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), LIST);
	await openRecord(page, name);
	await decision(page).getByRole('button', { name: 'Pedir uma informação' }).click();
	await page.getByLabel(/a pessoa vai ler/).fill('Em que ano você se formou?');
	await page.getByRole('button', { name: 'Enviar para a pessoa' }).click();
	await expect(decision(page).getByText('Falta informação')).toBeVisible();

	const his = await (await browser.newContext()).newPage();
	await openAs(his, accountOf('pergunta', info));
	await expect(his.getByText('Em que ano você se formou?').first()).toBeVisible();
	await his.context().close();
});

test('approving several: only those with nothing to look at can be marked', async ({ page }, info) => {
	await openAs(page, accountOf('rh', info), LIST);
	await search(page, `de ${info.project.name}`);
	await expect(page.getByRole('link', { name: `Luz Lotada de ${info.project.name}` })).toBeVisible();
	// Luz said that she has no CPF, so somebody has to open her registration.
	await expect(page.getByLabel(`Marcar Luz Lotada de ${info.project.name}`)).toHaveCount(0);
	for (const name of ['Lia', 'Leo']) await page.getByLabel(`Marcar ${name} Lotad`).check();
	await page.getByRole('button', { name: 'Aprovar os 2 marcados' }).click();
	await expect(page.getByRole('dialog')).toContainText('Assessor Técnico: 2 pessoas');
	await page.getByRole('dialog').getByRole('button', { name: 'Aprovar' }).click();
	await expect(page.getByText('2 cadastros aprovados.')).toBeVisible();
	await expect(page.getByRole('link', { name: 'Lia Lotada' })).toHaveCount(0);
	await expect(page.getByRole('link', { name: 'Luz Lotada' })).toBeVisible();
	await page.getByLabel('Situação').selectOption('Aprovado');
	await expect(page.getByRole('link', { name: 'Lia Lotada' })).toBeVisible();
});

test('a record: what is there, and what has to be asked for', async ({ page }, info) => {
	const cpf = linksOf(info).cpf.ficha;
	await openAs(page, accountOf('rh', info), record(info));
	await expect(page.getByText('Equipe Inventada').first()).toBeVisible();
	await expect(page.getByText('2020, Nacional de Antes: Projeto (confirmado)')).toBeVisible();
	await expect(page.getByText(/^Em observação, desde/)).toBeVisible();
	// None of the three restricted things came with the page.
	for (const secret of [cpf, 'Motivo que poucos podem ler', 'Vegana']) await expect(page.locator('main')).not.toContainText(secret);

	const dialog = page.getByRole('dialog');
	for (const [button, secret] of [['Ver o CPF completo', cpf], ['Ver o motivo da situação', 'Motivo que poucos podem ler'], ['Ver respostas reservadas', 'Vegana']]) {
		await page.getByRole('button', { name: button }).click();
		await dialog.getByRole('button', { name: 'Ver' }).click();
		await expect(dialog.getByRole('alert')).toHaveText('Diga para que você precisa ver isto.');
		await dialog.getByLabel('Para que você precisa ver isto?').fill('Teste');
		await dialog.getByRole('button', { name: 'Ver' }).click();
		await expect(dialog).toContainText(secret);
		await dialog.getByRole('button', { name: 'Fechar' }).click();
		// Closed, and nowhere on the page.
		await expect(page.locator('main')).not.toContainText(secret);
	}
});

test('checking the identity against a document', async ({ page }, info) => {
	await openAs(page, accountOf('gerente', info), record(info));
	await page.getByRole('button', { name: 'Conferir a identidade' }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByLabel('Pessoalmente, com um documento com foto').check();
	await dialog.getByLabel('CPF que está no documento').fill(linksOf(info).cpf.lote1);
	await dialog.getByRole('button', { name: 'Confere' }).click();
	await expect(dialog.getByRole('alert')).toContainText('Não é o CPF que está neste cadastro.');
	await dialog.getByLabel('CPF que está no documento').fill(linksOf(info).cpf.ficha);
	await dialog.getByRole('button', { name: 'Confere' }).click();
	await expect(page.getByText(/^Conferida em .*, por vol-gerente/)).toBeVisible();
	// A manager checks identities. The forum account is for who approves.
	await expect(page.getByRole('button', { name: /conta do fórum/ })).toHaveCount(0);
});

test('changing the forum account of a person', async ({ page }, info) => {
	await openAs(page, accountOf('rh', info), record(info));
	await page.getByRole('button', { name: 'Desligar a conta do fórum' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText(accountOf('ficha', info));
	await dialog.getByLabel(/^Motivo/).fill('Perdeu a senha e o e-mail antigos');
	await dialog.getByRole('button', { name: 'Desligar' }).click();

	await page.getByRole('button', { name: 'Ligar uma conta do fórum' }).click();
	const username = dialog.getByLabel('Nome de usuário no fórum');
	await username.fill('ninguem-com-este-nome');
	await dialog.getByRole('button', { name: 'Procurar' }).click();
	await expect(dialog.getByRole('status')).toHaveText('Nenhuma conta ativa do fórum tem este nome de usuário.');
	await username.fill(accountOf('contanova', info));
	await dialog.getByRole('button', { name: 'Procurar' }).click();
	await expect(dialog.getByRole('status')).toContainText('tenha certeza de que é da mesma pessoa');
	await dialog.getByLabel(/^Motivo/).fill('Conta nova da mesma pessoa');
	await dialog.getByRole('button', { name: 'Ligar esta conta' }).click();
	await expect(page.getByText(accountOf('contanova', info), { exact: true }).first()).toBeVisible();
	await expect(page.getByRole('button', { name: 'Desligar a conta do fórum' })).toBeVisible();
});

test('a manager sees the registrations and has no button to decide', async ({ page }, info) => {
	await openAs(page, accountOf('gerente', info), LIST);
	await expect(page.getByRole('table')).toBeVisible();
	await expect(page.getByRole('checkbox')).toHaveCount(0);
	await search(page, `Luz Lotada de ${info.project.name}`);
	await page.getByRole('link', { name: `Luz Lotada de ${info.project.name}` }).click();
	await expect(page.getByText('Quem decide é o RH de voluntários.')).toBeVisible();
	await expect(decision(page).getByRole('button')).toHaveCount(0);
	await expect(page.getByRole('button', { name: 'Ver o CPF completo' })).toHaveCount(0);
	await expect(page.getByRole('button', { name: /conta do fórum/ })).toHaveCount(0);
});

test('HR of another program, a volunteer and a visitor get nothing', async ({ page }, info) => {
	await page.goto(LIST);
	await expect(page.getByText('Entre com a sua conta do fórum para cuidar dos voluntários.')).toBeVisible();
	await openAs(page, accountOf('conectada', info), LIST);
	await expect(page.getByText('Você não tem acesso a esta página')).toBeVisible();
	await page.context().clearCookies();
	await openAs(page, accountOf('aero', info), record(info));
	await expect(page.getByText('Você não tem acesso a esta página')).toBeVisible();
	// The number of a registration of Baja under the name of their own program.
	const answer = await page.request.get(`/api/app/manage/volunteers/registration?prog=AERO&id=${linksOf(info).record}`);
	expect(answer.status()).toBe(403);
});

test('approving with the keyboard only', async ({ page }, info) => {
	test.skip(info.project.name !== 'computador', 'a phone has no Tab key');
	await openAs(page, accountOf('rh', info), LIST);
	await page.getByLabel('Nome, apelido ou e-mail').focus();
	await page.keyboard.type(`Telma Teclada de ${info.project.name}`);
	await page.keyboard.press('Enter');
	const link = page.getByRole('link', { name: `Telma Teclada de ${info.project.name}` });
	await expect(link).toBeVisible();
	for (let i = 0; i < 20 && !(await link.evaluate((node) => node === document.activeElement)); i++) await page.keyboard.press('Tab');
	await page.keyboard.press('Enter');
	const approve = decision(page).getByRole('button', { name: 'Aprovar', exact: true });
	await expect(approve).toBeVisible();
	for (let i = 0; i < 30 && !(await approve.evaluate((node) => node === document.activeElement)); i++) await page.keyboard.press('Tab');
	await page.keyboard.press('Enter');
	// The rank is already the suggested one: past the note, to the button.
	for (let i = 0; i < 2; i++) await page.keyboard.press('Tab');
	await expect(page.getByRole('dialog').getByRole('button', { name: 'Aprovar' })).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(decision(page).getByText('Aprovado')).toBeVisible();
	// The button is gone, and the keyboard is not lost: it is at the name.
	await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
});
