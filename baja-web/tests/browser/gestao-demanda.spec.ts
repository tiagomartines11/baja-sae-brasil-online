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
 *
 * A LINE is for example "Projeto → Final, 6 people": the same six people do
 * Projeto and then Final. It may ask for one rank only ("Só Juiz"), for a rank
 * or the ones above it, or for whoever is in the event's committee ("Comitê").
 *
 * MADE-UP ANSWERS. Asking for the committee, and the total of a whole event,
 * are not built in the server's services yet. Those two tests answer in the
 * server's place, so they show what the page does and not that the server does it.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, openStep, roundPicker, slowAnswers, STEPS } from './volunteers';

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
	await dialog.getByLabel('Nota').fill('Trazer calçado fechado');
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
	for (const [activity, role, number] of [['Seg', '', '3'], ['Proj', 'Jui', '6']]) {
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
	// The server's page, plus the choice that it does not give yet.
	await page.route('**/round/demand?**', async (route) => {
		const response = await route.fetch();
		await route.fulfill({ response, json: { ...(await response.json()), committee_name: 'Comitê' } });
	});
	const sent: { line: number | null; data: { committee: boolean; rank: number | null; people: number } }[] = [];
	await page.route('**/round/demand/save?**', async (route) => {
		const { line, data } = route.request().postDataJSON();
		sent.push({ line, data });
		await route.fulfill({ json: { skipped: 0, lines: [{ id: 990, mark: `m${sent.length}`, day: data.day, hours: null, activities: [{ id: data.activities[0], name: 'Projeto' }], people: data.people, placed: 0, is_closed: false, committee: data.committee, rank: null, credential: null, note: null, may_change: true }] } });
	});
	await openStep(page, 'rh', info, 'Encerramento', 'Demanda');
	await form(page).getByLabel('Atividade').selectOption({ label: 'Projeto' });
	await form(page).getByLabel('Cargo').selectOption({ label: 'Comitê' });
	await form(page).getByLabel('Pessoas').fill('2');
	await form(page).getByLabel('Pessoas').press('Enter');
	await expect(outcome(page)).toHaveText('Adicionada: Projeto (Comitê), 2.');
	const line = page.getByRole('row').filter({ has: page.getByRole('button', { name: 'Editar Projeto (Comitê)' }) });
	await expect(line.locator('td.who')).toHaveText('Comitê');

	// Changing only the number writes the whole line again. It must not become "anybody" on the way.
	await people(page, 'Projeto (Comitê)').fill('3');
	await people(page, 'Projeto (Comitê)').press('Tab');
	await expect(outcome(page)).toHaveText('Salvo: Projeto (Comitê), 3.');
	expect(sent.map(({ line: id, data }) => [id, data.committee, data.rank, data.people])).toEqual([[null, true, null, 2], [990, true, null, 3]]);

	// In the dialog there is no "only this rank" to choose: the committee is no rank.
	await page.getByRole('button', { name: 'Editar Projeto (Comitê)' }).click();
	const dialog = page.getByRole('dialog', { name: 'Editar a linha' });
	await expect(dialog.getByRole('combobox', { name: 'Cargo', exact: true })).toHaveValue('committee');
	await expect(dialog.getByRole('checkbox', { name: /^Só este cargo/ })).toBeDisabled();
});

/**
 * An event of two rounds. On its first day Projeto needs 2 of the committee and
 * 4 Juiz, and the same 4 do Final after it. On the second day Final needs 5 who
 * are Juiz or above.
 *
 * @param filled whether the page may know how many are already there
 */
function eventAnswer(filled: boolean) {
	const places = (needed: number, there: number, or_above = 0) => ({ needed, filled: filled ? there : null, or_above });
	const [first, second] = ['2099-03-20', '2099-03-21'];
	const total = { juiz: places(9, 3, 5) };
	return {
		name: 'Nacional 2099', sees_all: filled, rounds: [{ id: 1, name: 'Graduados', is_published: false }, { id: 2, name: 'Comissários', is_published: false }],
		roles: [{ key: 'comite', name: 'Comitê' }, { key: 'juiz', name: 'Juiz' }, { key: 'assessor', name: 'Assessor' }, { key: 'nada', name: null }],
		activities: [
			{ id: 1, name: 'Projeto', by_day: { [first]: { comite: places(2, 2), juiz: places(4, 3) } }, total: { comite: places(2, 2), juiz: places(4, 3) } },
			{ id: 2, name: 'Final', by_day: { [first]: { juiz: places(4, 3) }, [second]: { juiz: places(5, 0, 5) } }, total }
		],
		by_day: { [first]: { comite: places(2, 2), juiz: places(4, 3) }, [second]: { juiz: places(5, 0, 5) } },
		total: { comite: places(2, 2), ...total }
	};
}

test('the whole event: every round together, by rank', async ({ page }, info) => {
	await page.route('**/round/demand/event?**', (route) => route.fulfill({ json: eventAnswer(true) }));
	await openAs(page, accountOf('rh', info), STEPS);
	await roundPicker(page).selectOption({ label: `Nacional da Escolha de ${info.project.name}: Etapa presencial` });
	await page.getByRole('listitem').getByRole('link', { name: 'Demanda', exact: true }).click();
	await page.getByRole('link', { name: 'O evento inteiro, por cargo' }).click();
	await expect(page.getByRole('heading', { level: 1 })).toHaveText('Demanda do evento inteiro');
	await expect(page.getByText('Soma: Graduados; Comissários.')).toBeVisible();

	const table = page.getByRole('region', { name: 'Lugares por atividade e cargo' });
	const row = (name: string) => table.getByRole('row').filter({ has: page.getByRole('rowheader', { name, exact: true }) }).getByRole('cell');
	// A column for each rank, also Assessor, which nobody asked for.
	await expect(table.getByRole('columnheader')).toHaveText(['Atividade', 'Comitê', 'Juiz', 'Assessor', 'Total']);
	await expect(row('Projeto')).toHaveText([/^\s*2\s*completo\s*$/, /^\s*4\s*falta 1\s*$/, '0', /^\s*6\s*falta 1\s*$/]);
	// 11 and not 15: the four who do both activities are the same people.
	await expect(row('Total')).toHaveText([/^\s*2\s*completo/, /^\s*9\s*faltam 6\s*5 ou acima/, '0', /^\s*11\s*faltam 6/]);

	// One day: the same rows and columns, so nothing moves.
	await dayButton(page, 2).click();
	await expect(table.getByRole('columnheader')).toHaveCount(5);
	await expect(row('Projeto')).toHaveText(['0', '0', '0', '0']);
	await expect(row('Total').last()).toContainText('5');

	await page.getByRole('link', { name: /^Voltar para a demanda/ }).click();
	await expect(form(page)).toBeVisible();
});

test('a leader reads the whole event too, and not how many are there before every result is out', async ({ page }, info) => {
	await page.route('**/round/demand/event?**', (route) => route.fulfill({ json: eventAnswer(false) }));
	await openAs(page, accountOf('lider', info), '/voluntarios/lideranca');
	await page.getByRole('button', { name: 'O evento inteiro' }).first().click();
	const main = page.getByRole('main');
	await expect(main.getByText('Só as linhas com as atividades que você lidera.')).toBeVisible();
	await expect(main.getByRole('rowheader', { name: 'Total das suas linhas' })).toBeVisible();
	await expect(main.getByText('Quantos lugares já têm gente aparece aqui quando todos os resultados do evento saírem.')).toBeVisible();
	await expect(main).not.toContainText(/rodada|falta|completo/i);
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
	await expect(saulo).toContainText('13:00 às 18:00: Projeto');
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
