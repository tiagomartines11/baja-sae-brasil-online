/*
 * HR prepares the selection of a round, in a real browser against the real
 * API and database: the steps, the settings, the requests by head judges and
 * the rules.
 *
 * WHO IS WHO (seed-volunteers.php). "rh" and "rh2" may publish; "gerente"
 * prepares and does not publish; "aero" is HR of another program.
 *
 * WHERE. Each device has an event of its own, "Nacional da Seleção de
 * celular", with a round for each test that changes something: all of them
 * run at the same time in one database. Two people signed up for it, Saulo
 * and Selma, and it closed.
 */
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, openStep, roundPicker, slowAnswers, STEPS } from './volunteers';

const PUBLIC_TEXT = 'Quem se formou há menos de 3 anos não participa desta vez.';

/** The card of one rule, by its title. */
const cardOf = (page: Page, title: string): Locator => page.getByRole('listitem').filter({ has: page.getByRole('heading', { level: 4, name: title }) });
/** The titles of the cards, in the order they are in: "1. Encaixe". */
const titles = (page: Page) => page.getByRole('heading', { level: 4 });

test.beforeEach(({ page }) => slowAnswers(page));

test('every step in order, and what is missing', async ({ page }, info) => {
	await openAs(page, accountOf('gerente', info), '/gestao/voluntarios?prog=BAJA');
	await page.getByRole('link', { name: 'Seleção', exact: true }).click();
	await expect(roundPicker(page)).toHaveValue(/\d+/);
	await roundPicker(page).selectOption({ label: `Nacional da Seleção de ${info.project.name}: Relatórios` });

	await expect(page.getByRole('main').getByRole('listitem').getByRole('heading')).toHaveText(['Ajustes', 'Demanda', 'Pedidos de chefes', 'Regras', 'Seleção', 'Publicação', 'Alocação', 'Lista de espera', 'Pendências', 'Pessoas da rodada']);
	// Nobody reads reports at eight in the morning: this round asks for no hours.
	await expect(page.getByText('Informe o limite de pessoas.')).toBeVisible();
	await expect(page.getByRole('region', { name: 'Antes de rodar a seleção' }).getByRole('listitem')).not.toHaveCount(0);

	// Into a step, and back to all of them, in the same round.
	const round = new URL(page.url()).searchParams.get('rodada');
	await page.getByRole('link', { name: 'Ajustes', exact: true }).click();
	await expect(page.getByRole('heading', { name: 'Limite de pessoas' })).toBeVisible();
	await expect(page.getByRole('heading', { name: 'Horas de um dia normal' })).toHaveCount(0);
	await page.getByRole('link', { name: 'Todos os passos' }).click();
	await expect(page).toHaveURL(new RegExp(`/selecao\\?prog=BAJA&rodada=${round}$`));
});

test('a round without an event: HR chooses it right where the page says so', async ({ page }, info) => {
	// Relatórios was created before the event existed on the site.
	await openStep(page, 'gerente', info, 'Relatórios', 'Seleção');
	const missing = page.getByRole('region', { name: 'Antes de rodar a seleção' });
	await expect(missing).toContainText('Vincule a rodada ao evento.');
	await missing.getByRole('button', { name: 'Escolher o evento' }).click();
	const dialog = page.getByRole('dialog');
	const list = dialog.getByLabel('Evento', { exact: true });
	await expect(list).toBeEnabled();
	await dialog.getByRole('button', { name: 'Vincular' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escolha o evento.');
	await list.selectOption('23BR');
	await dialog.getByRole('button', { name: 'Vincular' }).click();
	await expect(dialog).toHaveCount(0);
	await expect(missing).not.toContainText('Vincule a rodada ao evento.');
	// The line stays where it was, and the rest is still to be done.
	await expect(missing).toContainText('Evento vinculado.');
	await expect(missing).toContainText('Escreva as regras da rodada.');

	// The wrong one can be put right, in the settings.
	await page.getByRole('link', { name: 'Todos os passos' }).click();
	await page.getByRole('link', { name: 'Ajustes', exact: true }).click();
	const event = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Evento no site' }) });
	const before = await event.locator('.value').textContent();
	await event.getByRole('button', { name: 'Trocar o evento' }).click();
	await expect(list.getByRole('option').nth(1)).toBeDisabled(); // the one of now
	await list.selectOption('22BR');
	await dialog.getByRole('button', { name: 'Vincular' }).click();
	await expect(page.getByText('Salvo.', { exact: true })).toBeVisible();
	await expect(event.locator('.value')).not.toHaveText(before ?? '');
});

test('the settings: what a change does is said before, and a colleague was faster', async ({ page, browser }, info) => {
	await openStep(page, 'rh', info, 'Competição', 'Ajustes');
	await expect(page.getByText('Ainda não informadas')).toBeVisible();
	await page.getByRole('button', { name: 'Mudar as horas' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Nenhuma linha da demanda usa estas horas ainda.');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Informe as duas horas.');
	await dialog.getByLabel('Começa às').fill('08:00');
	await dialog.getByLabel('Termina às').fill('18:00');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(page.getByText('Das 08:00 às 18:00')).toBeVisible();
	await expect(page.getByText(/^Horas de um dia normal: 08:00 às 18:00/)).toContainText(`por ${accountOf('rh', info)}`);

	// With the hours, each day may have an activity for whoever has nothing specific.
	const lastDay = page.getByRole('region', { name: 'Atividade padrão de cada dia' }).getByRole('listitem').last();
	await expect(lastDay).toContainText('Nenhuma');
	await lastDay.getByRole('button', { name: /^Mudar a atividade padrão/ }).click();
	await expect(dialog.getByLabel(/^Máximo de pessoas/)).toBeDisabled();
	await dialog.getByRole('combobox', { name: /Atividade/ }).selectOption({ index: 1 });
	await dialog.getByLabel(/^Máximo de pessoas/).fill('20');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(lastDay).toContainText('até 20 pessoas');
	await expect(lastDay.getByRole('button', { name: /^Mudar a atividade padrão/ })).toBeFocused();

	// The limit is open on this screen. Meanwhile, a colleague changes it.
	await page.getByRole('button', { name: 'Mudar o limite' }).click();
	await dialog.getByLabel('Quantas pessoas a rodada recebe').fill('160');
	const colleague = await (await browser.newContext()).newPage();
	await openStep(colleague, 'gerente', info, 'Competição', 'Ajustes');
	// How many must approve is for who approves.
	await expect(colleague.getByRole('button', { name: 'Mudar o limite' })).toBeVisible();
	await expect(colleague.getByRole('button', { name: 'Mudar as aprovações' })).toHaveCount(0);
	await colleague.getByRole('button', { name: 'Mudar o limite' }).click();
	await colleague.getByRole('dialog').getByLabel('Quantas pessoas a rodada recebe').fill('150');
	await colleague.getByRole('dialog').getByRole('button', { name: 'Salvar' }).click();
	await expect(colleague.getByText('150 pessoas', { exact: true })).toBeVisible();
	await colleague.context().close();

	// 160 would have erased the 150 that this person never saw.
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog.getByRole('alert')).toContainText('Nada foi salvo');
	await page.reload();
	await expect(page.getByText('150 pessoas', { exact: true })).toBeVisible();
});

test('a head judge asked for somebody', async ({ page }, info) => {
	const saulo = `Saulo Solicitado ${info.project.name}`;
	await openStep(page, 'gerente', info, 'Desmontagem', 'Pedidos de chefes');
	await expect(page.getByText('Nenhum pedido anotado.')).toBeVisible();
	await page.getByRole('button', { name: 'Anotar um pedido' }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByRole('button', { name: 'Anotar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Busque e escolha a pessoa.');

	// Fabi has a registration, but did not sign up for this event.
	await dialog.getByLabel('Nome da pessoa').fill('Fabi');
	await dialog.getByLabel('Nome da pessoa').press('Enter');
	await expect(dialog.getByText('Ninguém com esse nome se inscreveu nesta rodada.')).toBeVisible();
	await dialog.getByLabel('Nome da pessoa').fill('solicitad');
	await dialog.getByLabel('Nome da pessoa').press('Enter');
	await expect(dialog.getByRole('radio')).toHaveCount(2);
	await dialog.getByRole('radio', { name: saulo }).check();
	await dialog.getByLabel('Quem pediu').fill('Chefe de Projeto');
	await dialog.getByLabel(/^Por quê/).fill('Conhece o regulamento.');
	await dialog.getByRole('button', { name: 'Anotar' }).click();
	await expect(page.getByRole('link', { name: saulo })).toBeVisible();
	await expect(page.getByText('Chefe de Projeto: Conhece o regulamento.')).toBeVisible();
	expect(page.url()).not.toContain('Saulo');

	// Once is enough: the second time, the page says so.
	await page.getByRole('button', { name: 'Anotar um pedido' }).click();
	await dialog.getByLabel('Nome da pessoa').fill('saulo');
	await dialog.getByRole('button', { name: 'Buscar' }).click();
	await expect(dialog.getByRole('radio', { name: saulo })).toBeDisabled();
	await expect(dialog.getByText('Já há um pedido')).toBeVisible();
	await dialog.getByRole('button', { name: 'Cancelar' }).click();

	await page.getByRole('button', { name: `Retirar o pedido por ${saulo}` }).click();
	await dialog.getByRole('button', { name: 'Retirar' }).click();
	await expect(page.getByText('Nenhum pedido anotado.')).toBeVisible();
});

test('the rules: a draft, a mistake next to its block, and a version that never changes', async ({ page, browser }, info) => {
	await openStep(page, 'rh', info, 'Montagem', 'Regras');
	await page.getByRole('button', { name: 'Escrever as regras' }).click();
	const draft = page.getByRole('region', { name: 'Versão 1: ainda não vale' });
	await expect(draft.getByText('RASCUNHO', { exact: true })).toBeVisible();

	// HR sees the sentence exactly as the person will read it.
	await page.getByRole('button', { name: '+ Tempo de formado' }).click();
	await expect(page.getByLabel('Formado há pelo menos (anos)')).toBeFocused();
	await page.getByLabel('Formado há pelo menos (anos)').fill('3');
	await expect(page.getByText(/^Sem um texto, esta regra não deixa ninguém de fora/)).toBeVisible();
	await page.getByLabel('Texto para quem fica de fora').fill(PUBLIC_TEXT);
	await expect(page.getByTestId('as-read')).toHaveText(new RegExp(`Montagem\\s*Não elegível\\s*${PUBLIC_TEXT}`));

	// Two priorities. The second has a fact that does not exist.
	await page.getByRole('button', { name: '+ Prioridade' }).click();
	await page.getByLabel('Nome, só para o RH').fill('Quem já veio');
	await page.getByLabel('Fórmula: entra aqui quem').focus();
	const facts = page.getByText('O que uma fórmula pode usar');
	if (info.project.name === 'celular') await facts.click();
	await page.getByRole('button', { name: '$eventos', exact: true }).click();
	await expect(page.getByLabel('Fórmula: entra aqui quem')).toHaveValue('$eventos');
	await page.keyboard.type(' >= 1');
	await page.getByRole('button', { name: '+ Prioridade' }).click();
	const second = cardOf(page, 'Prioridade sem nome');
	await second.getByLabel('Nome, só para o RH').fill('Comitê');
	await cardOf(page, '2. Comitê').getByLabel('Fórmula: entra aqui quem').fill('$comite_nacinal');
	await page.getByRole('button', { name: 'Salvar o rascunho' }).click();
	const wrong = cardOf(page, '2. Comitê');
	await expect(wrong.getByRole('status')).toContainText('Não conheço o fato $comite_nacinal');
	await expect(wrong).toBeFocused();
	await expect(draft.getByText('Nada foi salvo: corrija o que está marcado.')).toBeVisible();

	// The message goes with its block when the block goes up.
	await wrong.getByRole('button', { name: 'Subir' }).click();
	await expect(cardOf(page, '1. Comitê').getByRole('status')).toContainText('Não conheço o fato');
	await cardOf(page, '1. Comitê').getByLabel('Fórmula: entra aqui quem').fill('$comite_nacional');
	await expect(page.getByRole('button', { name: 'Publicar a versão 1' })).toBeDisabled();
	await page.getByRole('button', { name: 'Salvar o rascunho' }).click();
	await expect(draft.getByText(/^Rascunho salvo às /)).toBeVisible();

	// Publishing asks first, and shows what anybody will be able to read.
	await page.getByRole('button', { name: 'Publicar a versão 1' }).click();
	const dialog = page.getByRole('dialog', { name: 'Publicar a versão 1 das regras?' });
	await expect(dialog).toContainText('Depois de publicada, ela não muda mais.');
	await expect(dialog.getByRole('listitem')).toHaveText([PUBLIC_TEXT]);
	await dialog.getByRole('button', { name: 'Publicar' }).click();
	const published = page.getByRole('region', { name: 'Versão 1: é a que vale' });
	await expect(published).toBeFocused();
	await expect(published).toContainText('Ela não muda mais.');
	await expect(published).toContainText('Formado há pelo menos 3 anos');
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expect(published.getByRole('textbox')).toHaveCount(0);

	// A manager writes version 2. Version 1 still applies, and HR publishes.
	const manager = await (await browser.newContext()).newPage();
	await openStep(manager, 'gerente', info, 'Montagem', 'Regras');
	await manager.getByRole('button', { name: 'Escrever a versão 2' }).click();
	await manager.getByLabel('Parte do limite de pessoas (%)').fill('10');
	await manager.getByRole('button', { name: 'Salvar o rascunho' }).click();
	await expect(manager.getByText(/^Rascunho salvo às /)).toBeVisible();
	await expect(manager.getByText('Quem publica é o RH de voluntários.')).toBeVisible();
	await expect(manager.getByRole('button', { name: /^Publicar/ })).toHaveCount(0);
	await manager.getByRole('button', { name: 'Versão 1, a que vale' }).click();
	await expect(manager.getByRole('region', { name: 'Versão 1: é a que vale' })).toContainText('Nenhum reservado.');
	await manager.getByRole('button', { name: 'Rascunho da versão 2' }).click();
	await expect(manager.getByLabel('Parte do limite de pessoas (%)')).toHaveValue('10');
	await manager.context().close();
});

test('the order of the rules, with the keyboard alone', async ({ page }, info) => {
	await openStep(page, 'rh', info, 'Desmontagem', 'Regras');
	await page.getByRole('button', { name: 'Escrever as regras' }).press('Enter');
	for (const name of ['+ Encaixe', '+ Ficou de fora', '+ Pedido do chefe']) await page.getByRole('button', { name }).press('Enter');
	await expect(titles(page)).toHaveText(['1. Encaixe', '2. Ficou de fora', '3. Pedido do chefe']);
	// Each of these can be there only once.
	await expect(page.getByRole('button', { name: '+ Encaixe' })).toBeDisabled();

	// The button stays under the finger: pressing again moves the same block again.
	const up = page.getByRole('button', { name: 'Subir Pedido do chefe' });
	await up.focus();
	await page.keyboard.press('Enter');
	await expect(titles(page)).toHaveText(['1. Encaixe', '2. Pedido do chefe', '3. Ficou de fora']);
	await expect(up).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(titles(page)).toHaveText(['1. Pedido do chefe', '2. Encaixe', '3. Ficou de fora']);
	// At the top there is nowhere to go, and the focus is not lost.
	await page.keyboard.press('Enter');
	await expect(titles(page)).toHaveText(['1. Pedido do chefe', '2. Encaixe', '3. Ficou de fora']);
	await expect(up).toBeFocused();

	await page.getByRole('button', { name: 'Tirar Encaixe' }).press('Enter');
	await expect(titles(page)).toHaveText(['1. Pedido do chefe', '2. Ficou de fora']);

	// Leaving now would lose all of this: the browser asks first.
	let question = '';
	page.once('dialog', async (dialog) => {
		question = dialog.message();
		await dialog.dismiss();
	});
	await page.getByRole('link', { name: 'Todos os passos' }).press('Enter');
	await expect.poll(() => question).toContain('Sair sem salvar?');
	await expect(titles(page)).toHaveCount(2);

	// The same with another round. Whoever stays is still told where they are.
	page.once('dialog', (dialog) => dialog.dismiss());
	const rounds = roundPicker(page);
	await rounds.selectOption({ label: `Nacional da Seleção de ${info.project.name}: Relatórios` });
	await expect(rounds.locator('option:checked')).toHaveText(/Desmontagem$/);
	await expect(titles(page)).toHaveCount(2);
});

test('HR of another program sees none of it', async ({ page }, info) => {
	await openAs(page, accountOf('aero', info), STEPS);
	for (const step of ['', '/ajustes', '/pedidos', '/regras', '/resultado', '/publicar', '/espera', '/pendencias', '/pessoas']) {
		await page.goto(`/gestao/voluntarios/selecao${step}?prog=BAJA`);
		await expect(page.getByText('Você não tem acesso a esta página')).toBeVisible();
	}
});
