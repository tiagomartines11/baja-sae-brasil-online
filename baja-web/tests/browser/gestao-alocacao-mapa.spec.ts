/*
 * "Mapa", "Dia" and "Pessoas": the same round drawn in three ways, and the
 * summary of a person, which opens over any of them (BAJAAPP-176). In a real
 * browser, against the real API and database.
 *
 * WHO IS WHO (seed-allocation.php). Each event asks for two people in Projeto
 * and one in Final on its first day, and for nobody on the other two:
 *
 *     Projeto  1 of 2, with the first person of the event
 *     Final    1 of 1, with the second one
 *
 * The others are free. Whoever has nothing may go to Segurança, the default
 * activity of the day, and nobody is there. Nobody was told anything.
 *
 * Every answer of the server takes 0.6 s here, and every test fails when
 * something moves by itself: see fixtures.ts.
 */
import type { Locator, Page } from '@playwright/test';
import { expect, resizeWindow, test } from './fixtures';
import { accountOf, allocationLink, openAs, openDay, placeOn, roundPicker, slowAnswers } from './volunteers';

const button = (where: Page | Locator, name: string | RegExp): Locator => where.getByRole('button', { name });
/** One cell of "Mapa". Its name begins with the activity and the day. */
const cell = (page: Page, activity: string): Locator => button(page.getByRole('table'), new RegExp(`^${activity}, `)).first();
/** The window that is on top of the others. */
const top = (page: Page): Locator => page.getByRole('dialog').last();
/** On a phone nothing may be wider than the screen. Not innerWidth: on a phone it grows with a page that is too wide, and would always agree. */
const fits = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${page.url()} slides sideways`).toBeLessThanOrEqual(0);
/** Saves what "Confira antes de salvar" shows, and tells nobody. */
async function save(page: Page, reason?: string) {
	const dialog = top(page);
	await expect(dialog.getByRole('heading', { name: 'Confira antes de salvar' })).toBeFocused();
	if (reason !== undefined) await dialog.getByRole('radio', { name: reason }).check();
	await button(dialog, 'Salvar sem avisar').click();
	await button(dialog, 'Pronto').click();
}

test.beforeEach(({ page }) => slowAnswers(page));

/*
 * HR opens the map, and Projeto says "−1": one of two people is missing. They
 * touch the cell, and the window beside the map has Nina, an empty place and who
 * is free.
 *
 *   1. Peri is put there. The window stays open, and the cell is complete: "✓ 2/2"
 *   2. Quel is put there too, though it is complete. She is one too many: "+1"
 *   3. HR closes the window, and the keyboard is on the cell they had touched
 */
test('from an empty place to a complete cell, and one person more', async ({ page }, info) => {
	await openDay(page, 'rh', info, 'Mapa');
	await allocationLink(page, 'Mapa').click();
	await expect(cell(page, 'Projeto')).toContainText('−1');
	await expect(cell(page, 'Projeto')).toContainText('1/2');
	await expect(cell(page, 'Final')).toContainText('✓');
	await fits(page);

	await cell(page, 'Projeto').click();
	const beside = page.getByRole('dialog', { name: 'Projeto' });
	await expect(beside).toContainText('Nina Mapeada');
	await expect(beside.getByText('1 vaga', { exact: true })).toBeVisible();
	await button(beside, 'Colocar Peri em Projeto').click();
	await save(page);
	await expect(beside.getByRole('status').first()).toContainText('Mudança salva: Peri. Ninguém foi avisado.');
	await expect(beside).toContainText('Peri Mapeado');
	await expect(beside.getByText('1 vaga', { exact: true })).toHaveCount(0);

	await expect(beside.getByText('Este lugar está completo. Quem entrar agora fica em um lugar extra.')).toBeVisible();
	await button(beside, 'Colocar Quel em Projeto').click();
	await save(page, 'Mais trabalho que o previsto');
	await expect(beside).toContainText('Quel Mapeada');
	await button(beside, 'Fechar').click();
	await expect(cell(page, 'Projeto')).toContainText('+1');
	await expect(cell(page, 'Projeto')).toContainText('3/2');
	await expect(cell(page, 'Projeto')).toBeFocused();
});

/*
 * On "Dia" HR moves people without dragging: they touch a name, and then a place.
 *
 *   - while Tina is picked up, every place has "Pôr Tina aqui" where "+ Colocar
 *     alguém" was, of the same size, so nothing moves under the finger
 *   - Esc, or "Soltar", drops her, and nothing was changed
 *   - the place where she already is cannot be chosen
 */
test('touch somebody, then a place', async ({ page }, info) => {
	await openDay(page, 'rh', info, 'Dia sem Arrastar');
	const [project, final] = [placeOn(page, 'Projeto'), placeOn(page, 'Final')];
	/** Measured on the page and not on the screen: the test itself scrolls to what it touches. */
	const placesOf = async () => Promise.all([project, final].map((place) => place.evaluate((element) => [element.getBoundingClientRect().top + window.scrollY, element.clientHeight])));
	const before = await placesOf();

	// Rui is in Projeto. He goes up, and comes down again.
	await button(page, /^Rui Tocado/).click();
	await expect(button(page, /^Rui Tocado/)).toHaveAttribute('aria-pressed', 'true');
	await expect(button(project, /^Rui já está aqui/)).toBeDisabled();
	await expect(button(final, /^Pôr Rui aqui/)).toBeVisible();
	expect(await placesOf(), 'picking somebody up moves nothing').toEqual(before);
	await page.keyboard.press('Escape');
	await expect(button(final, /^Pôr Rui aqui/)).toHaveCount(0);

	// Tina is free: on a phone the list of who is free is closed until HR opens it.
	if (info.project.name === 'celular') await page.getByText('Livres neste dia').click();
	await button(page, /^Tina Tocada/).click();
	await button(page, 'Soltar').click();
	if (info.project.name === 'celular') await page.getByText('Livres neste dia').click();
	await button(page, /^Tina Tocada/).click();
	await button(project, /^Pôr Tina aqui/).click();
	await save(page);
	await expect(project).toContainText('Tina Tocada');
	await expect(project).toContainText('2/2');
	await expect(button(page, 'Soltar')).toHaveCount(0);

	// Final is complete. Rui goes there anyway, to an extra place, and Projeto has one place empty again.
	await button(page, /^Rui Tocado/).click();
	await button(final, /^Pôr Rui aqui/).click();
	await save(page, 'Mais trabalho que o previsto');
	await expect(final).toContainText('2/1');
	await expect(final).toContainText('lugar extra');
	await expect(project).toContainText('1/2');
	await fits(page);
});

/*
 * "Dia" is used standing, on a phone. So on a small one (390 by 664, what is left
 * of the screen under the browser's own bars) the day and the first place with
 * its first person are there when the page opens, above the bar at the bottom.
 *
 * What used to be above them is in two places that open, and nothing was lost:
 *
 *   - "Rodada e menu": the other pages of the area, the rounds, and all the steps
 *   - "Mais": the other pages of the allocation. "Mapa" and the ones beside it stay where they were
 */
test('on a phone, the day and the first place are on the first screen', async ({ page }, info) => {
	await resizeWindow(page, 390, 664);
	await openDay(page, 'rh', info, 'Quadro');
	const bottom = (what: Locator) => what.evaluate((element) => element.getBoundingClientRect().bottom + window.scrollY);
	const bar = await page.getByText('Escolha uma pessoa e depois um lugar.').evaluate((text) => text.parentElement!.clientHeight);
	const seen = 664 - bar;
	expect(await bottom(button(page.getByRole('group', { name: 'Dia' }), /falta|completo/).first()), 'the day').toBeLessThan(seen);
	expect(await bottom(button(page.getByRole('main').locator('section').first(), /^Ada Quadro/)), 'the first person of the first place').toBeLessThan(seen);
	await fits(page);

	const map = allocationLink(page, 'Mapa');
	const before = await map.boundingBox();
	await expect(allocationLink(page, 'Presença')).toHaveCount(0);
	await button(page, 'Mais').click();
	for (const name of ['Avisos', 'Preencher lugares', 'Grupos de WhatsApp', 'Acesso à área dos juízes', 'Presença', 'Depois do evento']) await expect(allocationLink(page, name)).toBeVisible();
	expect(await map.boundingBox()).toEqual(before);

	await expect(roundPicker(page)).toBeHidden();
	await page.getByText('Rodada e menu').click();
	await expect(roundPicker(page).locator('option:checked')).toHaveText(`Quadro de ${info.project.name}: Etapa presencial`);
	await expect(page.getByRole('navigation', { name: 'Gestão de voluntários' }).getByRole('link', { name: 'Cadastros' })).toBeVisible();
	await fits(page);
	await page.getByRole('link', { name: 'Todos os passos' }).click();
	await expect(page.getByRole('heading', { level: 1, name: 'Seleção', exact: true })).toBeVisible();
});

/*
 * Who asked for what, and who is free. Ada asked for Final and works in Projeto.
 * Bento asked for Final and is there. Caio is free all days, and Duda can only
 * come on the last one.
 */
test('the filters of "Pessoas", and every column in order', async ({ page }, info) => {
	await openDay(page, 'rh', info, 'Quadro');
	await allocationLink(page, 'Pessoas').click();
	const names = () => page.locator('tbody th strong').allInnerTexts().then((all) => all.map((name) => name.split(' ')[0]));
	await expect.poll(names).toEqual(['Ada', 'Bento', 'Caio', 'Duda']);
	const filters = page.getByRole('group', { name: 'Mostrar' });

	await expect(button(filters, /^Sem lugar nenhum/)).toContainText('2');
	await button(filters, /^Sem lugar nenhum/).click();
	expect(await names()).toEqual(['Caio', 'Duda']);
	await button(filters, /^Fora da área que pediram/).click();
	expect(await names()).toEqual(['Ada']);
	await expect(page.getByRole('row', { name: /Ada Quadro/ })).toContainText('pediu Final');
	// They all can come on some day on which they have nothing.
	await button(filters, /^Livres em algum dia/).click();
	expect(await names()).toEqual(['Ada', 'Bento', 'Caio', 'Duda']);
	await button(filters, /^Todos/).click();
	await fits(page);

	// On a computer each header sorts: up, down, and the usual order again. On a phone there are no headers, and the same orders are in a list.
	if (info.project.name === 'celular') {
		await page.getByLabel('Ordem').selectOption({ label: 'Nome, ao contrário' });
		expect(await names()).toEqual(['Duda', 'Caio', 'Bento', 'Ada']);
		return;
	}
	const headers = page.getByRole('columnheader');
	await expect(headers).toHaveText([/^Nome/, /^Cargo/, /^Pediu/, /\d\d\/\d\d/, /\d\d\/\d\d/, /\d\d\/\d\d/, /^Dias com lugar/]);
	for (const header of await headers.all()) {
		for (const sorted of ['ascending', 'descending', 'none']) {
			await header.getByRole('button').click();
			await expect(header).toHaveAttribute('aria-sort', sorted);
		}
	}
	await headers.first().getByRole('button').click();
	await headers.first().getByRole('button').click();
	expect(await names()).toEqual(['Duda', 'Caio', 'Bento', 'Ada']);
	// Who cannot come that day is always at the end.
	await headers.nth(3).getByRole('button').click();
	expect((await names()).at(-1)).toBe('Duda');
});

/*
 * The card of a person. It opens over the page, which is exactly as it was when
 * the card closes: the same filter, the same scroll, the keyboard on the name.
 * It has what HR needs to choose somebody, and never the CPF or what they eat.
 */
test('the summary of a person leaves the page as it was', async ({ page }, info) => {
	await openDay(page, 'rh', info, 'Quadro');
	await allocationLink(page, 'Pessoas').click();
	await button(page, /^Livres em algum dia/).click();
	const name = button(page.getByRole('row', { name: /Duda Distante/ }), /^Duda Distante/).first();
	await name.scrollIntoViewIfNeeded();
	const scroll = await page.evaluate(() => window.scrollY);
	await name.click();
	const card = page.getByRole('dialog', { name: /^Duda Distante/ });
	await expect(card.getByRole('heading', { name: 'O que faz em cada dia' })).toBeVisible();
	await expect(card).toContainText('Assessor');
	await expect(card).toContainText('Universidade de Teste');
	await expect(card).toContainText('Não pode vir');
	await expect(card).toContainText('(11) 90000-0000');
	await expect(card.getByRole('link', { name: /WhatsApp/ })).toBeVisible();
	await expect(card.getByRole('link', { name: 'Abrir o perfil completo' })).toHaveAttribute('href', /cadastro\?prog=BAJA&id=\d+$/);
	await expect(card).not.toContainText(/CPF|aliment|Preparado para o teste/i);

	await page.keyboard.press('Escape');
	await expect(card).toHaveCount(0);
	await expect(name).toBeFocused();
	expect(await page.evaluate(() => window.scrollY)).toBe(scroll);
	await expect(button(page, /^Livres em algum dia/)).toHaveAttribute('aria-pressed', 'true');
	expect(page.url()).not.toMatch(/uda|istante/); // no name in an address
});

/*
 * The selection ran, and HR has not published it. Nobody has a place yet: these
 * pages show what it would be, say so at the top, and move nobody. Touching a
 * name opens the summary, and the link goes to where decisions are changed.
 */
test('before the result is published there is only a proposal, to read', async ({ page }, info) => {
	await openAs(page, accountOf('rh', info), '/gestao/voluntarios/selecao?prog=BAJA');
	await page.getByRole('combobox', { name: 'Rodada', exact: true }).selectOption({ label: `Proposta de ${info.project.name}: Etapa presencial` });
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	const warning = page.getByText('Proposta da seleção, ainda não publicada.');
	await expect(warning).toBeVisible();
	await cell(page, 'Projeto').click();
	await expect(top(page)).toContainText('Livres neste dia');
	await expect(button(top(page), /^Colocar/)).toHaveCount(0);
	await button(top(page), 'Fechar').click();

	await allocationLink(page, 'Dia').click();
	await expect(placeOn(page, 'Projeto')).toBeVisible();
	await expect(button(page, /Colocar alguém|Ver resumo/)).toHaveCount(0);
	await button(placeOn(page, 'Projeto'), /(Edu|Flor|Gil) Propost[oa]/).first().click();
	await expect(top(page).getByRole('heading', { name: 'O que faria, pela proposta da seleção' })).toBeVisible();
	await expect(button(top(page), 'Mudar, trocar ou tirar')).toHaveCount(0);
	await button(top(page), 'Fechar').click();

	// "Seleção" in numbers: the second time it ran, two more got in, one place stayed empty, and Heli cannot come on that day.
	await allocationLink(page, 'Seleção').click();
	await expect(page.getByRole('heading', { level: 1, name: 'Seleção em números' })).toBeVisible();
	await expect(warning).toBeVisible();
	const box = (title: string) => page.locator('section').filter({ has: page.getByRole('heading', { level: 2, name: title }) });
	await expect(box('Dá para encher cada dia?')).toContainText('Sobrou 1 vaga: menos gente que vagas');
	await expect(box('Por que não entraram')).toContainText('Não podem nos dias ou horários dos lugares');
	await expect(box('Desde a última vez que a seleção rodou')).toContainText('0 antes, 1 agora');
	await expect(box('Desde a última vez que a seleção rodou').getByRole('listitem')).toHaveCount(2);
	const areas = box('O que pediram e o que precisa');
	for (const header of await areas.getByRole('columnheader').all()) {
		await header.getByRole('button').click();
		await expect(header).toHaveAttribute('aria-sort', 'ascending');
	}
	await fits(page);
	await page.getByRole('link', { name: 'Conferir e decidir' }).click();
	await expect(page.getByRole('heading', { level: 1, name: 'Seleção', exact: true })).toBeVisible();
});

/*
 * On a phone the name of an area is above its numbers, and a long one is never
 * broken in the middle. No invented event has a name this long, so the server's
 * answer gets one on its way to the page.
 */
test('on a phone, the long name of an area stays in one piece', async ({ page }, info) => {
	await resizeWindow(page, 360);
	await page.route('**/round/selection/overview*', async (route) => {
		const response = await route.fetch();
		const answer = (await response.json()) as { run: { areas: { name: string }[] } };
		answer.run.areas[0].name = 'Credenciamento';
		await route.fulfill({ response, json: answer });
	});
	await openDay(page, 'rh', info, 'Quadro');
	await allocationLink(page, 'Seleção').click();
	const name = page.getByRole('table').getByText('Credenciamento');
	await expect(name).toBeVisible();
	expect(await name.evaluate((text) => text.getBoundingClientRect().height), 'one line of text').toBeLessThan(30);
	await fits(page);
});

/*
 * What HR sees when the server is slow, does not answer, or has an older page.
 * While it loads there are grey blocks. Without an answer the page says so, and
 * tries again. "Atualizar" without a signal keeps what is on the screen.
 */
test('while it loads, without an answer, and without a signal', async ({ page }, info) => {
	await openDay(page, 'rh', info, 'Quadro');
	const address = '**/round/allocation/map*';
	await page.route(address, (route) => route.fulfill({ status: 500, json: { error: { code: 'internal', message: 'Erro inventado para o teste.' } } }));
	await allocationLink(page, 'Mapa').click();
	await expect(button(page, 'Tentar de novo')).toBeVisible();
	await page.unroute(address);
	await button(page, 'Tentar de novo').click();
	await expect(cell(page, 'Projeto')).toBeVisible();

	await page.route(address, (route) => route.abort('connectionfailed'));
	await button(page, 'Atualizar').click();
	await expect(page.getByRole('main').getByRole('status').last()).not.toBeEmpty();
	await expect(cell(page, 'Projeto')).toContainText('1/2');
	await page.unroute(address);

	// The card of a person too, and it can be tried again in its own window.
	await allocationLink(page, 'Pessoas').click();
	await page.route('**/round/person*', (route) => route.abort('connectionfailed'));
	await button(page, /^Caio Quadro/).first().click();
	await expect(top(page).getByRole('alert')).toBeVisible();
	await page.unroute('**/round/person*');
	await button(top(page), 'Tentar de novo').click();
	await expect(top(page)).toContainText('Universidade de Teste');
});

/* The days and the day totals lead from "Mapa" to "Dia", and the day is in the address: a link somebody sends opens the same day. */
test('a day of the map opens on "Dia", and stays there when the page is loaded again', async ({ page }, info) => {
	await openDay(page, 'rh', info, 'Quadro');
	await allocationLink(page, 'Mapa').click();
	if (info.project.name === 'celular') await button(page.getByRole('group', { name: 'Dia' }), /sem demanda/).last().click();
	await page.getByRole('link', { name: /^Abrir .*livres?$/ }).last().click();
	await expect(page).toHaveURL(/alocacao\/dia\?.*dia=\d{4}-\d\d-\d\d/);
	const last = button(page.getByRole('group', { name: 'Dia' }), /sem demanda/).last();
	await expect(last).toHaveAttribute('aria-pressed', 'true');
	await page.reload();
	await expect(last).toHaveAttribute('aria-pressed', 'true');
	// Nobody is needed on that day, and everybody can come.
	await expect(page.getByText('A demanda não pede ninguém neste dia.')).toBeVisible();
	await expect(page.getByText('Livres neste dia')).toContainText('4');
});
