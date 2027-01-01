/*
 * The demand of a round, in a real browser against the real API and database:
 * how many people each day needs, and for what. HR writes all of it, and who
 * leads an activity writes what is theirs.
 *
 * WHO IS WHO (seed-volunteers.php). "rh" is HR and "gerente" prepares without
 * deciding. "lidera" is Lara, an approved volunteer whom HR appoints here.
 * Nilo is approved too, and has no forum account connected.
 *
 * WHERE. "Nacional da Seleção de celular" (or computador) has a round for each
 * test, because all run at the same time in one database. "Abertura" already
 * has a limit of 10 people. "Oficinas" has its result out: Saulo and Selma got a
 * place in Projeto, only Saulo confirmed, and "lider" is Livia, who leads it.
 * "Graduados" and "Comissários" are the two rounds of one event.
 *
 * A LINE is for example "Projeto → Final, 6 people": the same six people do
 * Projeto and then Final. It may ask for one rank only ("Só Juiz"), for a rank
 * or the ones above it, or for whoever is in the event's committee ("Comitê").
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, openStep, roundPicker, slowAnswers } from './volunteers';

/** What the last button did. */
const outcome = (page: Page) => page.locator('p.outcome');
const form = (page: Page) => page.getByRole('form', { name: 'Nova linha' });
/** The activities of each line, in the order they are on the page. */
const lines = (page: Page) => page.locator('tbody td.activities');
const people = (page: Page, line: string) => page.getByRole('spinbutton', { name: `Pessoas em ${line}`, exact: true });
/** One of the buttons at the top, for a day. The first is number 0. */
const dayButton = (page: Page, n: number) => page.getByRole('group', { name: 'Dia', exact: true }).getByRole('button').nth(n);

/** The fast way: an activity, a number, Enter. */
async function add(page: Page, activity: string, number: number) {
	await form(page).getByLabel('Atividade').selectOption({ label: activity });
	await form(page).getByLabel('Pessoas').fill(String(number));
	await form(page).getByLabel('Pessoas').press('Enter');
}

/** Somebody else, in a browser of their own. */
async function another(page: Page): Promise<Page> {
	const other = await (await page.context().browser()!.newContext()).newPage();
	return other;
}

test.beforeEach(({ page }) => slowAnswers(page));

test('HR writes a day, and a colleague changes a line at the same time', async ({ page }, info) => {
	await openStep(page, 'rh', info, 'Abertura', 'Demanda');
	const total = page.getByRole('heading', { level: 2 });
	await expect(total).toContainText('0 lugares, de até 10');

	// Two lines. The next can be typed while the first is still being saved.
	await add(page, 'Projeto', 6);
	await expect(form(page).getByLabel('Atividade')).toBeFocused();
	await add(page, 'Final', 5);
	await expect(outcome(page)).toHaveText('Adicionada: Final, 5.');
	await expect(lines(page)).toHaveText(['Projeto', 'Final']);

	// 11 places, and the round takes 10. The page says it, and lets HR do it.
	await expect(total).toContainText('11 lugares, 1 acima do limite de 10');
	await expect(dayButton(page, 0)).toContainText('acima do limite');
	await people(page, 'Final').fill('3');
	await people(page, 'Final').press('Tab');
	await expect(outcome(page)).toHaveText('Salvo: Final, 3.');
	await expect(total).toContainText('9 lugares, de até 10');
	await expect(lines(page)).toHaveText(['Projeto', 'Final']);

	// Meanwhile a colleague makes Projeto 7. The 8 typed here would erase that.
	const colleague = await another(page);
	await openStep(colleague, 'gerente', info, 'Abertura', 'Demanda');
	await people(colleague, 'Projeto').fill('7');
	await people(colleague, 'Projeto').press('Tab');
	await expect(outcome(colleague)).toHaveText('Salvo: Projeto, 7.');
	await colleague.context().close();
	await people(page, 'Projeto').fill('8');
	await people(page, 'Projeto').press('Tab');
	await expect(outcome(page)).toContainText('Nada foi salvo');
	await expect(people(page, 'Projeto')).toHaveValue('6');
	await page.reload();
	await expect(people(page, 'Projeto')).toHaveValue('7');

	// What happened to the line, and who did it.
	await page.getByRole('button', { name: 'Editar Projeto', exact: true }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByText('O que já mudou').click();
	await expect(dialog.getByText('Pessoas: de 6 para 7')).toBeVisible();
	await expect(dialog.getByText('Criada, com 6 pessoas')).toBeVisible();
	await expect(dialog.getByText(`por ${accountOf('gerente', info)}`)).toBeVisible();
	await dialog.getByRole('button', { name: 'Cancelar' }).click();

	// For a rank, the choice itself says whether the higher ones may come too. Then it goes back to anybody.
	await addFor(page, 'Final', 'Assessor Técnico ou acima', 2);
	await expect(form(page).getByRole('combobox', { name: 'Cargo' }).locator('option:checked')).toHaveText('Qualquer');
});

/*
 * Three lines, written in this order: Projeto 6, Final 3, Projeto for Juiz 4.
 * Sorted by how many people, Final is the first. Then its 3 becomes 9, and it
 * must stay under the finger of whoever is typing, until they sort again.
 */
test('the lines of a day sorted by a column, and a changed one stays where it is', async ({ page }, info) => {
	await openStep(page, 'rh', info, 'Ordenação', 'Demanda');
	await add(page, 'Projeto', 6);
	await expect(outcome(page)).toHaveText('Adicionada: Projeto, 6.');
	await add(page, 'Final', 3);
	await expect(outcome(page)).toHaveText('Adicionada: Final, 3.');
	await addFor(page, 'Projeto', 'Só Juiz', 4);
	const numbers = () => page.locator('tbody td.people input').evaluateAll((fields) => fields.map((field) => Number((field as HTMLInputElement).value)));
	expect(await numbers()).toEqual([6, 3, 4]);

	/** On a phone each line is a card, and the order is chosen in a list. */
	const sort = async (direction: 'up' | 'down' | 'usual') => {
		if (info.project.name === 'celular') {
			// The cards change places because a finger asked. selectOption() touches nothing, so a key says that somebody is there.
			await page.getByLabel('Ordem').press('Shift');
			await page.getByLabel('Ordem').selectOption({ up: 'people', down: '-people', usual: '' }[direction]);
		} else await page.getByRole('columnheader', { name: 'Pessoas' }).getByRole('button').click();
	};
	await sort('up');
	expect(await numbers()).toEqual([3, 4, 6]);
	await people(page, 'Final').fill('9');
	await people(page, 'Final').press('Tab');
	await expect(outcome(page)).toHaveText('Salvo: Final, 9.');
	expect(await numbers()).toEqual([9, 4, 6]);

	await sort('down');
	expect(await numbers()).toEqual([9, 6, 4]);
	await sort('usual');
	expect(await numbers()).toEqual([6, 9, 4]);

	// All days side by side: here the lines are added up, and the total is always last.
	await dayButton(page, -1).click();
	const table = page.getByRole('region', { name: 'Todos os dias' });
	const day = table.getByRole('columnheader').nth(1);
	await expect(table.getByRole('rowheader')).toContainText(['Projeto', 'Final', 'Total do dia', 'Limite']);
	await day.getByRole('button').click();
	await expect(table.getByRole('rowheader')).toContainText(['Final', 'Projeto', 'Total do dia', 'Limite']);
});

test('a line with everything, closing it, and every day side by side', async ({ page }, info) => {
	await openStep(page, 'rh', info, 'Montagem', 'Demanda');
	// Nobody said yet when a normal day starts: the page tells what to do about it.
	await expect(page.getByText('Faltam as horas de um dia normal')).toBeVisible();

	await page.getByRole('button', { name: 'Com mais detalhes' }).click();
	const dialog = page.getByRole('dialog', { name: 'Nova linha' });
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escolha pelo menos uma atividade.');
	const next = dialog.getByRole('combobox', { name: 'Acrescentar uma atividade' });
	await next.selectOption({ label: 'Projeto' });
	await next.selectOption({ label: 'Final' });
	await dialog.getByLabel('Pessoas').fill('4');
	await dialog.getByRole('checkbox', { name: /Horas próprias/ }).check();
	await dialog.getByLabel('Começa às').fill('06:00');
	await dialog.getByLabel('Termina às').fill('19:00');
	// A rank means that rank only. Here the ones above are welcome too.
	const only = dialog.getByRole('checkbox', { name: /^Só este cargo/ });
	await expect(only).toBeDisabled();
	await expect(only).not.toBeChecked();
	await dialog.getByRole('combobox', { name: 'Cargo', exact: true }).selectOption({ label: 'Juiz' });
	await expect(only).toBeChecked();
	await only.uncheck();
	await dialog.getByLabel('Observação').fill('Trazer calçado fechado');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(outcome(page)).toHaveText('Salvo: Projeto → Final (Juiz ou acima), 4.');
	const line = page.getByRole('row').filter({ hasText: 'Projeto → Final' });
	for (const text of ['06:00 às 19:00', 'Juiz ou acima', 'Trazer calçado fechado']) await expect(line).toContainText(text);

	// The same four people do both: they count in each activity, and once in the day.
	await page.getByRole('button', { name: 'Todos os dias' }).click();
	const table = page.getByRole('region', { name: 'Todos os dias' });
	for (const name of ['Projeto', 'Final', 'Total do dia']) await expect(table.getByRole('row').filter({ has: page.getByRole('rowheader', { name, exact: true }) }).getByRole('cell').first()).toHaveText('4');
	await dayButton(page, 0).click();

	// A closed line stays where it was until the page is opened again, and can come back.
	await page.getByRole('button', { name: 'Fechar Projeto → Final (Juiz ou acima)' }).click();
	await expect(outcome(page)).toHaveText('Fechada: Projeto → Final (Juiz ou acima).');
	await expect(lines(page)).toHaveText(['Projeto → Final']);
	await expect(page.getByRole('heading', { level: 2 })).toContainText('0 lugares');
	await page.reload();
	await expect(page.getByText('Nenhuma linha ainda.')).toBeVisible();
	await page.getByLabel('Mostrar as fechadas (1)').check();
	await page.getByRole('button', { name: 'Reabrir Projeto → Final (Juiz ou acima)' }).click();
	await expect(outcome(page)).toHaveText('Aberta de novo: Projeto → Final (Juiz ou acima).');
	await expect(people(page, 'Projeto → Final (Juiz ou acima)')).toHaveValue('4');

	// The fast way needs the hours. Refused, the line goes away, and what was typed comes back.
	await add(page, 'Segurança', 2);
	await expect(outcome(page)).toContainText('ainda não tem as horas de um dia normal');
	await expect(lines(page)).toHaveText(['Projeto → Final']);
	await expect(form(page).getByLabel('Pessoas')).toHaveValue('2');
});

test('a whole event with the keyboard alone', async ({ page }, info) => {
	await openStep(page, 'gerente', info, 'Encerramento', 'Demanda');
	await form(page).getByLabel('Atividade').focus();
	// Three for Segurança, whoever they are, and six for Projeto, who must be Juiz.
	for (const [activity, role, number] of [['Seg', '', '3'], ['Proj', 'Só Jui', '6']]) {
		await page.keyboard.type(activity);
		await page.keyboard.press('Tab');
		if (role !== '') await page.keyboard.type(role);
		await page.keyboard.press('Tab');
		await page.keyboard.type(number);
		await page.keyboard.press('Enter');
		await expect(form(page).getByLabel('Atividade')).toBeFocused();
	}
	await expect(lines(page)).toHaveText(['Segurança', 'Projeto']);
	await expect(outcome(page)).toHaveText('Adicionada: Projeto (Só Juiz), 6.');

	// The other two days need the same.
	const copy = page.getByRole('button', { name: 'Copiar para outros dias' });
	const dialog = page.getByRole('dialog', { name: 'Copiar para outros dias' });
	const copyToEveryDay = async () => {
		await copy.press('Enter');
		await expect(dialog).toContainText('O dia inteiro (2 linhas)');
		for (const day of await dialog.getByRole('checkbox').all()) await day.press('Space');
		await dialog.getByRole('button', { name: 'Copiar' }).press('Enter');
	};
	await copyToEveryDay();
	await expect(outcome(page)).toHaveText('4 linhas copiadas.');
	await expect(copy).toBeFocused();
	for (const n of [0, 1, 2]) await expect(dayButton(page, n)).toContainText('9');

	// Pressing twice by mistake doubles nothing.
	await copyToEveryDay();
	await expect(outcome(page)).toHaveText('Nada a copiar: 4 já estavam lá.');
	await dayButton(page, 2).press('Enter');
	await expect(lines(page)).toHaveText(['Segurança', 'Projeto']);
	await expect(page.locator('tbody td.who')).toHaveText(['Qualquer pessoa', 'Só Juiz']);
});

test('a line for the committee stays for the committee', async ({ page }, info) => {
	await openStep(page, 'rh', info, 'Desmontagem', 'Demanda');
	await page.getByRole('button', { name: 'Com mais detalhes' }).click();
	const added = page.getByRole('dialog', { name: 'Nova linha' });
	await added.getByRole('combobox', { name: 'Acrescentar uma atividade' }).selectOption({ label: 'Projeto' });
	await added.getByLabel('Pessoas').fill('2');
	await added.getByRole('checkbox', { name: /Horas próprias/ }).check();
	await added.getByLabel('Começa às').fill('08:00');
	await added.getByLabel('Termina às').fill('18:00');
	await added.getByRole('combobox', { name: 'Cargo', exact: true }).selectOption({ label: 'Comitê' });
	// The committee is no rank, so there is none "above" it to leave out.
	await expect(added.getByRole('checkbox', { name: /^Só este cargo/ })).toBeDisabled();
	await added.getByRole('button', { name: 'Salvar' }).click();
	await expect(outcome(page)).toHaveText('Salvo: Projeto (Comitê), 2.');

	// Changing only the number, and copying, write the whole line again. It must not become "anybody" on the way.
	await people(page, 'Projeto (Comitê)').fill('3');
	await people(page, 'Projeto (Comitê)').press('Tab');
	await expect(outcome(page)).toHaveText('Salvo: Projeto (Comitê), 3.');
	await page.getByRole('button', { name: 'Copiar para outros dias' }).click();
	const copying = page.getByRole('dialog', { name: 'Copiar para outros dias' });
	await copying.getByRole('checkbox').first().check();
	await copying.getByRole('button', { name: 'Copiar' }).click();
	await expect(outcome(page)).toHaveText('1 linha copiada.');
	await page.reload();
	for (const day of [0, 1]) {
		await dayButton(page, day).click();
		await expect(people(page, 'Projeto (Comitê)')).toHaveValue('3');
		await expect(page.locator('tbody td.who')).toHaveText(['Comitê']);
	}
});

/** The fast way, for one rank. */
async function addFor(page: Page, activity: string, role: string, number: number) {
	await form(page).getByLabel('Cargo').selectOption({ label: role });
	await add(page, activity, number);
	await expect(outcome(page)).toHaveText(`Adicionada: ${activity} (${role}), ${number}.`);
}

/*
 * The event has two rounds. HR writes in both:
 *
 *   Graduados     1st day    Projeto                 2 of the committee
 *                            Projeto and then Final  4 Juiz
 *   Comissários   2nd day    Final                   5 Comissário
 */
test('the whole event: every round together, by rank', async ({ page }, info) => {
	test.slow();
	await openStep(page, 'rh', info, 'Graduados', 'Demanda');
	await addFor(page, 'Projeto', 'Comitê', 2);
	await page.getByRole('button', { name: 'Com mais detalhes' }).click();
	const dialog = page.getByRole('dialog', { name: 'Nova linha' });
	for (const label of ['Projeto', 'Final']) await dialog.getByRole('combobox', { name: 'Acrescentar uma atividade' }).selectOption({ label });
	await dialog.getByLabel('Pessoas').fill('4');
	await dialog.getByRole('combobox', { name: 'Cargo', exact: true }).selectOption({ label: 'Juiz' });
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(outcome(page)).toHaveText('Salvo: Projeto → Final (Só Juiz), 4.');
	await roundPicker(page).selectOption({ label: `Nacional da Seleção de ${info.project.name}: Comissários` });
	await expect(page.getByText('Nenhuma linha ainda.')).toBeVisible();
	await dayButton(page, 1).click();
	await addFor(page, 'Final', 'Só Comissário', 5);

	await page.getByRole('link', { name: 'O evento inteiro, por cargo' }).click();
	await expect(page.getByRole('heading', { level: 1 })).toHaveText('Demanda do evento inteiro');
	await expect(page.getByText('Soma: Graduados; Comissários.')).toBeVisible();
	const table = page.getByRole('region', { name: 'Lugares por atividade e cargo' });
	const row = (name: string) => table.getByRole('row').filter({ has: page.getByRole('rowheader', { name, exact: true }) }).getByRole('cell');
	// A column for each rank, from the highest. Nobody asked for an Assessor Técnico, and the column says so.
	await expect(table.getByRole('columnheader')).toHaveText(['Atividade', 'Comitê', 'Juiz', 'Assessor Técnico', 'Comissário', 'Total']);
	await expect(row('Projeto')).toHaveText(['2', '4', '0', '0', '6']);
	await expect(row('Final')).toHaveText(['0', '4', '0', '5', '9']);
	// 11 and not 15: the four who do both activities are the same people.
	await expect(row('Total')).toHaveText(['2', '4', '0', '5', '11']);
	// By the total, the largest first: the row of the totals does not move.
	const byTotal = table.getByRole('columnheader', { name: 'Total' }).getByRole('button');
	await byTotal.click();
	await expect(table.getByRole('rowheader')).toHaveText(['Projeto', 'Final', 'Total']);
	await byTotal.click();
	await expect(table.getByRole('rowheader')).toHaveText(['Final', 'Projeto', 'Total']);

	// One day: the same rows and columns, so nothing moves. The first button is the whole event.
	await dayButton(page, 2).click();
	await expect(row('Projeto')).toHaveText(['0', '0', '0', '0', '0']);
	await expect(row('Total')).toHaveText(['0', '0', '0', '5', '5']);

	await page.getByRole('link', { name: 'Voltar para a demanda de Comissários' }).click();
	await expect(form(page)).toBeVisible();
});

test('a leader reads what the event needs in their activity, and who is missing once the result is out', async ({ page }, info) => {
	await openAs(page, accountOf('lider', info), '/voluntarios/lideranca');
	const main = page.getByRole('main');
	await main.getByRole('button', { name: 'O evento inteiro' }).first().click();
	await expect(main.getByText('Só as linhas com as atividades que você lidera.')).toBeVisible();
	const total = main.getByRole('row').filter({ has: page.getByRole('rowheader', { name: 'Total das suas linhas' }) });
	await expect(total.getByRole('cell').last()).toHaveText(/^\s*2\s*completo\s*$/);
	await expect(main).not.toContainText(/rodada/i);
	await page.reload();

	// The same page for somebody whose result is not out: the server does not say how many are there, and the page says when it will.
	await page.route('**/round/demand/event?**', async (route) => {
		const response = await route.fetch();
		await route.fulfill({ response, body: (await response.text()).replace(/"filled":\d+/g, '"filled":null') });
	});
	await main.getByRole('button', { name: 'O evento inteiro' }).first().click();
	await expect(main.getByText('Quantos lugares já têm gente aparece aqui quando todos estes resultados saírem.')).toBeVisible();
	await expect(main).not.toContainText(/falta|completo/i);
});

/** Opens the page of the leaders, and appoints somebody for Projeto. */
async function appoint(page: Page, name: string, info: TestInfo) {
	await page.getByRole('button', { name: 'Nomear alguém para Projeto' }).click();
	const dialog = page.getByRole('dialog', { name: 'Nomear para Projeto' });
	await dialog.getByLabel('Nome da pessoa').fill('liderança');
	await dialog.getByLabel('Nome da pessoa').press('Enter');
	await dialog.getByRole('radio', { name: `${name} Liderança de ${info.project.name}` }).check();
	await dialog.getByRole('button', { name: 'Nomear' }).click();
	await expect(dialog).toHaveCount(0);
}

test('who leads an activity writes only what is theirs', async ({ page }, info) => {
	// Two people, one after the other: a long way for the usual 30 seconds.
	test.slow();
	const lara = `Lara Liderança de ${info.project.name}`;
	// HR needs people for Projeto, for Segurança, and four who do both.
	await openStep(page, 'rh', info, 'Provas', 'Demanda');
	await add(page, 'Segurança', 9);
	await expect(outcome(page)).toHaveText('Adicionada: Segurança, 9.');
	await page.getByRole('button', { name: 'Com mais detalhes' }).click();
	const line = page.getByRole('dialog', { name: 'Nova linha' });
	for (const label of ['Projeto', 'Segurança']) await line.getByRole('combobox', { name: 'Acrescentar uma atividade' }).selectOption({ label });
	await line.getByLabel('Pessoas').fill('4');
	await line.getByRole('button', { name: 'Salvar' }).click();
	await expect(outcome(page)).toHaveText('Salvo: Projeto → Segurança, 4.');

	// Nilo never opened the site. He is appointed, and HR reads what is missing.
	await page.getByRole('link', { name: 'Quem lidera cada atividade' }).click();
	await appoint(page, 'Nilo', info);
	await expect(page.getByText(/^Ainda sem acesso: o cadastro não tem conta do fórum/)).toBeVisible();
	await appoint(page, 'Lara', info);
	await expect(outcome(page)).toHaveText(`${lara} já pode escrever a demanda de Projeto.`);
	expect(page.url()).not.toContain('Lara');

	// Lara finds her page in the menu. HR's pages are not hers.
	const leader = await another(page);
	await slowAnswers(leader);
	await openAs(leader, accountOf('lidera', info));
	await leader.getByRole('button', { name: 'Menu' }).click();
	await leader.getByRole('link', { name: 'Atividades que lidero' }).click();
	await expect(leader.getByText('Você lidera: Projeto.')).toBeVisible();
	await expect(leader.getByRole('link', { name: 'Gestão de voluntários' })).toHaveCount(0);

	// Of the two lines, only the shared one is hers to see, and it is HR who changes it.
	await expect(lines(leader)).toHaveText(['Projeto → Segurança']);
	await expect(leader.getByText('Também é de outra liderança. Quem muda é o RH.')).toBeVisible();
	await expect(leader.getByRole('main')).not.toContainText(/rodada|limite/i);
	await add(leader, 'Projeto', 5);
	await expect(outcome(leader)).toHaveText('Adicionada: Projeto, 5.');
	await expect(form(leader).getByRole('option', { name: 'Segurança' })).toBeDisabled();

	// HR takes it away, and what Lara wrote stays.
	await page.getByRole('button', { name: `Tirar ${lara} de Projeto` }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Tirar' }).click();
	await expect(outcome(page)).toHaveText('Pronto: não lidera mais.');
	await leader.reload();
	await expect(leader.getByText(/Você não (lidera nenhuma atividade|tem acesso)/)).toBeVisible();
	await expect(lines(leader)).toHaveCount(0);
	await leader.context().close();
	await page.goBack();
	await expect(lines(page)).toHaveText(['Segurança', 'Projeto → Segurança', 'Projeto']);
});

test('after the result, a leader sees who comes, and the phone of who confirmed', async ({ page }, info) => {
	await openAs(page, accountOf('lider', info), '/voluntarios/lideranca');
	const who = (name: string) => page.getByRole('main').getByRole('listitem').filter({ hasText: `${name} ${info.project.name}` });
	const [saulo, selma] = [who('Saulo Solicitado'), who('Selma Solicitada')];
	await expect(saulo).toContainText('Confirmado');
	await expect(saulo).toContainText('13:00 às 18:00');
	// Under the name of the activity, which is a title.
	const project = page.getByRole('main').locator('section').filter({ has: page.getByRole('heading', { level: 2, name: /^Projeto/ }) });
	await expect(project.getByRole('listitem').filter({ hasText: `Saulo Solicitado ${info.project.name}` })).toHaveCount(1);
	await expect(saulo).toContainText('(11) 90000-0000');

	// The number goes to WhatsApp, in another tab, and that page does not learn where it came from.
	const button = saulo.getByRole('link', { name: /^WhatsApp/ });
	await expect(button).toHaveAttribute('href', 'https://api.whatsapp.com/send?phone=5511900000000');
	await expect(button).toHaveAttribute('target', '_blank');
	await expect(button).toHaveAttribute('rel', 'noopener noreferrer');

	// Selma did not say yet that she is coming.
	await expect(selma).toContainText('Ainda não confirmou');
	await expect(selma).not.toContainText('90000');
	await expect(selma.getByRole('link')).toHaveCount(0);

	await page.getByRole('button', { name: 'Demanda', exact: true }).click();
	await expect(lines(page)).toHaveText(['Projeto']);
});
