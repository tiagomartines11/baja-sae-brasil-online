/*
 * HR runs the selection of a round, decides, approves and publishes, in a real
 * browser against the real API and database.
 *
 * WHO IS WHO (seed-volunteers.php). "rh" and "rh2" decide; "gerente" only
 * prepares. Each device has an event of its own, "Nacional da Escolha de
 * celular", with a round for each test. Two places in each. The rules give
 * them to Ana and Beto, who graduated first. Cris waits. Nobody evaluated what
 * Dani answered about teams, so a person has to decide. Enzo graduated last
 * year, and a rule keeps him out.
 */
import type { Locator, Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

const row = (page: Page, name: string): Locator => page.getByRole('row').filter({ hasText: name });
const tab = (page: Page, name: string): Locator => page.getByRole('group', { name: 'Resultado' }).getByRole('button', { name });
const summary = (page: Page): Locator => page.getByRole('region', { name: 'Situação da seleção' });

/** Opens the page of the selection the way HR does: the tab, the round, the step. */
async function openSelection(page: Page, who: string, info: TestInfo, round: string) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `Nacional da Escolha de ${info.project.name}: ${round}` });
	await page.getByRole('listitem').getByRole('link', { name: 'Seleção', exact: true }).click();
	await expect(page).toHaveURL(/\/selecao\/resultado\?/);
}
async function runIt(page: Page, button = 'Rodar a seleção') {
	await page.getByRole('button', { name: button }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Rodar' }).click();
	// It takes a while, and says so. Nobody can start a second one.
	await expect(page.getByRole('dialog').getByRole('button', { name: 'Rodando…' })).toBeDisabled();
	await expect(page.getByRole('dialog')).toHaveCount(0);
}
async function decide(page: Page, decision: string, reason: string) {
	await page.getByRole('button', { name: /^Decidir/ }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByRole('radio', { name: decision }).check();
	await dialog.getByLabel(/^Motivo/).fill(reason);
	await dialog.getByRole('button', { name: 'Guardar a decisão' }).click();
}

test.beforeEach(({ page }) => slowAnswers(page));

test('from running it to everybody reading the result', async ({ page, browser }, info) => {
	await openSelection(page, 'rh', info, 'Etapa presencial');
	await runIt(page);
	await expect(summary(page)).toContainText(`por ${accountOf('rh', info)}, com a versão 1 das regras.`);
	await expect(summary(page)).toContainText('Todas preenchidas');
	for (const [name, count] of [['Precisa de decisão', 1], ['Selecionados', 2], ['Espera', 1], ['Não elegíveis', 1], ['Todas', 5]] as const) await expect(tab(page, name)).toHaveText(`${name} ${count}`);

	// It opens on Dani. HR may read the answer first; or leave her waiting, and nothing better.
	await expect(row(page, 'Dani Dividida').getByRole('link', { name: /^Avaliar o vínculo/ })).toHaveAttribute('href', /\/cadastro\?prog=BAJA&id=\d+$/);
	await expect(page.getByRole('button', { name: 'Aprovar a seleção' })).toBeDisabled();
	await expect(summary(page)).toContainText('Falta decidir sobre 1 pessoa.');
	await page.getByRole('checkbox', { name: /^Marcar Dani/ }).check();
	await decide(page, 'Selecionar', 'Combinado com o comitê');
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('alert')).toContainText('só pode ficar na lista de espera');
	await dialog.getByRole('radio', { name: 'Lista de espera' }).check();
	await dialog.getByRole('button', { name: 'Guardar a decisão' }).click();

	// She stays where she was, although this is not her tab any more.
	await expect(row(page, 'Dani Dividida')).toContainText('Antes: precisa de decisão');
	await expect(tab(page, 'Precisa de decisão')).toHaveText('Precisa de decisão 0');
	await expect(page.getByText('Guardado. O resultado de mais ninguém mudou.')).toBeVisible();
	await page.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(page.getByText('Ninguém, com esses filtros.')).toBeVisible();

	// A place for Cris is one less for Beto. The page says who.
	await tab(page, 'Todas').click();
	await expect(row(page, 'Beto Bastante')).toContainText('Prioridade 2, Formados há algum tempo');
	await expect(row(page, 'Ana Antiga')).toContainText('Projeto');
	// The other way round by name. A decision then changes two rows, and moves none.
	const firstNames = async () => (await page.locator('tbody .name a, tbody .name strong').allTextContents()).map((name) => name.trim().split(' ')[0]);
	if (info.project.name === 'celular') await page.getByLabel('Ordem').selectOption('Nome, ao contrário');
	else for (let press = 0; press < 2; press++) await page.getByRole('columnheader', { name: 'Nome' }).getByRole('button').click();
	const reversed = ['Enzo', 'Dani', 'Cris', 'Beto', 'Ana'];
	await expect.poll(firstNames).toEqual(reversed);
	await page.getByRole('checkbox', { name: /^Marcar Cris/ }).check();
	await decide(page, 'Selecionar', 'Fala inglês');
	await expect(row(page, 'Cris Corrente')).toContainText('Antes: lista de espera');
	expect(await firstNames()).toEqual(reversed);
	await expect(row(page, 'Beto Bastante')).toContainText('Antes: selecionado');
	await page.getByRole('button', { name: 'Ver quem' }).click();
	await expect(dialog.getByRole('listitem')).toHaveText([`Beto Bastante ${info.project.name}: agora lista de espera (antes: selecionado)`]);
	await dialog.getByRole('button', { name: 'Fechar' }).click();

	// On second thought.
	await page.getByRole('button', { name: /^Desfazer a decisão sobre Cris/ }).click();
	await dialog.getByRole('button', { name: 'Desfazer' }).click();
	await expect(row(page, 'Beto Bastante').getByText('Selecionado', { exact: true })).toBeVisible();
	await expect(page.getByRole('button', { name: /^Desfazer a decisão sobre Cris/ })).toHaveCount(0);

	// Enzo, out by a rule: found by name, and the name is in no address.
	await page.getByRole('searchbox').fill('enzo');
	await page.getByRole('searchbox').press('Enter');
	await expect(page.getByText('1 pessoa', { exact: true })).toBeVisible();
	await expect(row(page, 'Enzo Estreante').getByText('Não elegível', { exact: true })).toBeVisible();
	expect(page.url()).not.toContain('nzo');

	await page.getByRole('button', { name: 'Aprovar a seleção' }).click();
	await expect(dialog.getByRole('listitem')).toHaveText(['Selecionados: 2', 'Espera: 2', 'Não elegíveis: 1']);
	await dialog.getByRole('button', { name: 'Aprovar' }).click();
	await expect(summary(page)).toContainText(`Aprovada por ${accountOf('rh', info)}`);
	await expect(page.getByRole('checkbox', { name: /^Marcar Enzo/ })).toBeDisabled();

	// Approved is not published: Ana still reads what she read yesterday.
	const ana = await (await browser.newContext()).newPage();
	await openAs(ana, accountOf('escolha1', info));
	await expect(ana.getByRole('main')).toContainText(/Etapa presencial\s*Inscrito/);

	await page.getByRole('link', { name: 'publicação' }).click();
	await expect(page.getByRole('heading', { level: 1, name: 'Publicação' })).toBeVisible();
	const name = page.getByLabel(/^Para publicar, digite o nome da rodada/);
	await name.fill('Relatórios');
	await name.press('Enter');
	await expect(page.getByRole('alert')).toHaveText('Digite “Etapa presencial”, o nome desta rodada.');
	await name.fill('etapa presencial');
	await page.getByRole('button', { name: 'Publicar o resultado' }).click();
	await expect(page.getByRole('heading', { name: new RegExp(`^Publicado em .* por ${accountOf('rh', info)}$`) })).toBeFocused();
	await expect(name).toHaveCount(0);

	await ana.reload();
	await expect(ana.getByRole('main')).toContainText(/Etapa presencial\s*Selecionado/);
	await ana.context().close();
	await page.goBack();
	await expect(summary(page)).toContainText('O resultado foi publicado em');
	await expect(page.getByRole('button', { name: /^Rodar/ })).toHaveCount(0);
});

test('two people of HR at once, and a limit that changes', async ({ page, browser }, info) => {
	await openSelection(page, 'rh', info, 'Relatórios');
	await runIt(page);
	await tab(page, 'Espera').click();
	await expect(row(page, 'Cris Corrente')).toBeVisible();
	await page.getByRole('checkbox', { name: /^Marcar Cris/ }).check();

	// Meanwhile a colleague decides about the same person.
	const colleague = await (await browser.newContext()).newPage();
	await openSelection(colleague, 'rh2', info, 'Relatórios');
	await tab(colleague, 'Espera').click();
	await colleague.getByRole('checkbox', { name: /^Marcar Cris/ }).check();
	await decide(colleague, 'Selecionar', 'Já fez este relatório');
	await expect(row(colleague, 'Cris Corrente')).toContainText('Antes: lista de espera');

	await decide(page, 'Lista de espera', 'Sem tempo');
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('alert')).toContainText('Nada foi feito.');
	await dialog.getByRole('button', { name: 'Cancelar' }).click();
	await page.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(tab(page, 'Espera')).toHaveText('Espera 1');
	await expect(row(page, 'Beto Bastante')).toBeVisible();
	await expect(row(page, 'Cris Corrente')).toHaveCount(0);

	// The colleague gives the round one more place, and then runs it again.
	await colleague.getByRole('link', { name: 'Todos os passos' }).click();
	await colleague.getByRole('listitem').getByRole('link', { name: 'Ajustes', exact: true }).click();
	await colleague.getByRole('button', { name: 'Mudar o limite' }).click();
	await colleague.getByRole('dialog').getByLabel('Quantas pessoas a rodada recebe').fill('3');
	await colleague.getByRole('dialog').getByRole('button', { name: 'Salvar' }).click();
	await expect(colleague.getByText('3 pessoas', { exact: true })).toBeVisible();
	await page.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(summary(page)).toContainText('Isto mudou depois: O limite de pessoas mudou.');
	await colleague.getByRole('link', { name: 'Todos os passos' }).click();
	await colleague.getByRole('listitem').getByRole('link', { name: 'Seleção', exact: true }).click();
	await expect(summary(colleague)).toContainText('Isto mudou depois');
	await runIt(colleague, 'Rodar de novo');
	await expect(summary(colleague)).toContainText('Nada mudou desde então.');
	await expect(summary(colleague)).toContainText('de 3');
	await colleague.context().close();

	// What this person has on the screen is a run that does not count any more.
	await page.getByRole('checkbox', { name: /^Marcar Beto/ }).check();
	await decide(page, 'Selecionar', 'Sobra lugar');
	await expect(dialog.getByRole('alert')).toContainText('Alguém rodou a seleção de novo.');
	await dialog.getByRole('button', { name: 'Cancelar' }).click();
	await page.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(summary(page)).toContainText(`por ${accountOf('rh2', info)}`);
	// The decision about Cris came along.
	await tab(page, 'Selecionados').click();
	await expect(row(page, 'Cris Corrente')).toContainText('Já fez este relatório');
});

test('all of it with the keyboard alone', async ({ page }, info) => {
	await openSelection(page, 'rh', info, 'Relatório de custos');
	const press = async (name: string | RegExp, key = 'Enter') => page.getByRole('button', { name }).press(key);
	const dialog = page.getByRole('dialog');
	await press('Rodar a seleção');
	await dialog.getByRole('button', { name: 'Rodar' }).press('Enter');
	await expect(dialog).toHaveCount(0);

	const dani = page.getByRole('checkbox', { name: /^Marcar Dani/ });
	await dani.press('Space');
	await expect(dani).toBeChecked();
	await press('Decidir (1)', 'Space');
	await dialog.getByRole('radio', { name: 'Selecionar' }).press('ArrowDown');
	await page.keyboard.press('ArrowDown');
	await expect(dialog.getByRole('radio', { name: 'Lista de espera' })).toBeChecked();
	await page.keyboard.press('Tab');
	await expect(dialog.getByLabel(/^Motivo/)).toBeFocused();
	await page.keyboard.type('Falta ler a resposta');
	await page.keyboard.press('Tab');
	await page.keyboard.press('Enter');
	await expect(dialog).toHaveCount(0);
	// Back on the button that opened it, for the next person.
	await expect(page.getByRole('button', { name: /^Decidir/ })).toBeFocused();
	await expect(row(page, 'Dani Dividida')).toContainText('Falta ler a resposta');

	await press('Aprovar a seleção');
	await dialog.getByRole('button', { name: 'Aprovar' }).press('Enter');
	await expect(summary(page)).toContainText('Aprovada por');
	await page.getByRole('link', { name: 'publicação' }).press('Enter');
	await page.getByLabel(/^Para publicar, digite o nome da rodada/).fill('Relatório de custos');
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: /^Publicado em/ })).toBeFocused();
});

test('whoever only prepares runs it and reads it, and decides nothing', async ({ page }, info) => {
	await openSelection(page, 'gerente', info, 'Relatório de projeto');
	await runIt(page);
	await expect(row(page, 'Dani Dividida')).toBeVisible();
	await expect(page.getByRole('checkbox')).toHaveCount(0);
	await expect(page.getByRole('button', { name: /^Decidir/ })).toHaveCount(0);

	// Three places and a limit of two: one stays empty, and the page says that Cris fits it.
	await expect(summary(page)).toContainText('Um lugar específico ficou vazio, e há quem caiba na lista de espera.');
	await page.getByRole('button', { name: 'Ver quem cabe' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('listitem')).toHaveText([new RegExp(`falta 1 de 3\\s*Cabe: Cris Corrente ${info.project.name} \\(1º da espera\\)\\.$`)]);
	await expect(dialog).toContainText('limite de 2');
	await dialog.getByRole('button', { name: 'Ver a lista de espera' }).click();
	await expect(tab(page, 'Espera')).toBeFocused();
	await expect(row(page, 'Cris Corrente')).toBeVisible();

	await expect(page.getByRole('button', { name: 'Aprovar a seleção' })).toBeDisabled();
	await expect(summary(page)).toContainText('Quem aprova é o RH de voluntários.');
	await page.getByRole('link', { name: 'Todos os passos' }).click();
	await page.getByRole('listitem').getByRole('link', { name: 'Publicação', exact: true }).click();
	await expect(page.getByText('A seleção desta rodada ainda não foi aprovada.')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Publicar o resultado' })).toHaveCount(0);
});
