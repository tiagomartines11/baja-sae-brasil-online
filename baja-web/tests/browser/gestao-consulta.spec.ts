/*
 * SAE's staff, who see HR's volunteer pages and change nothing (BAJAAPP-155).
 * In a real browser, against the real API and database.
 *
 * WHO IS WHO (seed-volunteers.php). "consulta" has the role "Consulta de
 * voluntários" and nothing else. "Nacional das Atividades" has its result out:
 * Wanda and four others have a place, and were told what they do.
 *
 * What the server sends them, and what it refuses, is in ReaderTest. Here: that
 * the pages work for a person with less, WITH NO BUTTON THEY CANNOT USE. So
 * onlyReads() looks at every page they can open, and at every answer: a 403
 * means that a page asked for something that is not theirs.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { accountOf, linksOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

const EVENT_NAME = 'Nacional das Atividades';
/** How a button that changes something begins. */
const CHANGES = /^(adicionar|anotar|aprovar|avisar|baixar|chamar|conferir|copiar|corrigir|criar|dar|desfazer|editar|enviar|excluir|fechar a linha|incluir|juntar|liberar|marcar|mudar|nomear|nova?|pedir|preencher|promover|publicar|reabrir|recusar|registrar|remover|rodar|salvar|sem impedimento|tirar|trocar)( |$)/i;
/** Where to leave a picture of each page, to look at them. Without it, none is made. */
const PICTURES = process.env.PICTURES;
const step = (page: Page, name: string) => page.getByRole('listitem').getByRole('link', { name, exact: true });

/** Once the page shows this text of its own: the line at the top, and nothing to press that changes something. */
async function onlyReads(page: Page, text: string) {
	const main = page.getByRole('main');
	await expect(main).toContainText(text);
	await expect(page.getByText('Você está só consultando', { exact: true })).toBeVisible();
	const names = [...(await main.getByRole('button').allInnerTexts()), ...(await main.getByRole('link').allInnerTexts())].map((name) => name.trim());
	expect(names, 'the page is there').toContain('Cadastros');
	expect(names.filter((name) => CHANGES.test(name)), page.url()).toEqual([]);
	await expect(main.locator('textarea, input[type=checkbox]')).toHaveCount(0);
	if (PICTURES !== undefined) await page.screenshot({ path: `${PICTURES}/${new URL(page.url()).pathname.replace(/\W+/g, '-')}-${test.info().project.name}.png`, fullPage: true });
	// Nothing hangs out of the screen on a phone.
	expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${page.url()} fits`).toBe(true);
}

let refused: string[];
test.beforeEach(async ({ page }) => {
	await slowAnswers(page);
	refused = [];
	page.on('response', (answer) => answer.url().includes('/api/app/') && answer.status() >= 400 && refused.push(`${answer.status()} ${answer.url()}`));
});
test.afterEach(() => expect(refused).toEqual([]));

/** The steps of an event, as somebody opens them. Returns what the addresses of its pages end with. */
async function openSteps(page: Page, info: TestInfo, round = `${EVENT_NAME}: Competição`): Promise<string> {
	await openAs(page, accountOf('consulta', info), STEPS);
	await roundPicker(page).selectOption({ label: round });
	await expect(page).toHaveURL(/rodada=\d+/);
	return new URL(page.url()).search;
}
const read = async (page: Page, address: string, text: string) => {
	await page.goto(`/gestao/voluntarios/${address}`);
	await onlyReads(page, text);
};

test('the registrations: the list, and one person', async ({ page }, info) => {
	await logIn(page, accountOf('consulta', info));
	await page.getByRole('main').getByRole('link', { name: 'Gestão de voluntários' }).click();
	const name = `Fabi Fichada de ${info.project.name}`;
	await page.getByLabel('Nome, apelido ou e-mail').fill(name);
	await page.getByRole('button', { name: 'Buscar' }).click();
	await expect(page.getByText('1 pessoa', { exact: true })).toBeVisible();
	await onlyReads(page, name);
	for (const theirs of ['Preparar', 'Repetidos']) await expect(page.getByRole('link', { name: theirs, exact: true })).toHaveCount(0);

	await page.getByRole('link', { name }).click();
	await onlyReads(page, 'O que já aconteceu');
	const main = page.getByRole('main');
	await expect(main).toContainText('(11) 90000-0000');
	await expect(main.getByRole('link', { name: 'WhatsApp' })).toBeVisible();
	// The CPF, and what HR wrote for itself.
	await expect(main).not.toContainText('CPF');
	await expect(main).not.toContainText('Motivo que poucos podem ler');
});

test('the steps, from the demand to the result', async ({ page }, info) => {
	const round = await openSteps(page, info);
	await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(7);
	for (const theirs of ['Ajustes', 'Pedidos dos juízes', 'Regras']) await expect(step(page, theirs)).toHaveCount(0);
	await onlyReads(page, 'Pessoas da rodada');
	await step(page, 'Demanda').click();
	await onlyReads(page, 'Projeto');
	await read(page, `selecao/demanda/evento${round}`, 'Cada lugar é uma pessoa em um dia');
	await read(page, `selecao/publicar${round}`, 'Selecionados');
});

test('after the result: what is missing, and everybody', async ({ page }, info) => {
	const round = await openSteps(page, info);
	await read(page, `selecao/pendencias${round}`, 'Falta confirmar');
	await read(page, `selecao/pessoas${round}`, 'Wanda de Teste');
	await read(page, 'inscricoes?prog=BAJA', 'Quem se inscreveu');
	await read(page, 'evento?prog=BAJA', 'As inscrições abrem');
});

test('what the selection decided, and the waitlist', async ({ page }, info) => {
	const round = await openSteps(page, info, `Nacional da Espera de ${info.project.name}: Relatórios`);
	await read(page, `selecao/resultado${round}`, 'Alba');
	await read(page, `selecao/espera${round}`, 'com lugar');
});

test('who does what, and who came', async ({ page }, info) => {
	const round = await openSteps(page, info);
	await step(page, 'Alocação').click();
	await onlyReads(page, 'Wanda de Teste');
	const pages = page.getByRole('navigation', { name: 'Alocação' });
	await expect(pages.getByRole('link')).toHaveCount(3);

	// Pressing a name opens a window to read, not the one that changes the place.
	await page.getByRole('main').getByRole('button', { name: /^Wanda de Teste/ }).first().click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Projeto');
	await expect(dialog.getByRole('button')).toHaveText(['Fechar']);
	await dialog.getByRole('button').click();
	await expect(dialog).toHaveCount(0);

	await pages.getByRole('link', { name: 'Presença' }).click();
	await onlyReads(page, 'Não conferido');
	await read(page, `selecao/alocacao/pessoas${round}`, 'Wanda de Teste');
});

test('a page of who prepares, by its address, says that it is not theirs', async ({ page }, info) => {
	const round = await openSteps(page, info);
	for (const address of [`selecao/ajustes${round}`, `selecao/regras${round}`, `selecao/alocacao/avisos${round}`, 'repetidos?prog=BAJA', 'preparar?prog=BAJA']) {
		await page.goto(`/gestao/voluntarios/${address}`);
		await expect(page.getByText('Esta página não faz parte da consulta')).toBeVisible();
	}
});

test('HR sees no such line', async ({ page }, info) => {
	await openAs(page, accountOf('rh2', info), `/gestao/voluntarios/cadastro?prog=BAJA&id=${linksOf(info).record}`);
	await expect(page.getByRole('heading', { level: 1, name: /^Fabi Fichada/ })).toBeVisible();
	await expect(page.getByText('Você está só consultando')).toHaveCount(0);
});
