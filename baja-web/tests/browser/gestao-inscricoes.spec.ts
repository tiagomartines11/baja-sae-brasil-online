/*
 * HR's pages about an event and about repeated records, in a real browser
 * against the real API and database. Who is who: see gestao-voluntarios.spec.ts.
 *
 * Other tests sign people up for the same event at the same time, so nothing
 * here counts everybody: each test looks for its own people.
 */
import { readFile } from 'node:fs/promises';
import { expect, test } from './fixtures';
import { accountOf, EVENT_NAME, linksOf, openAs, slowAnswers, told } from './volunteers';

const SIGNUPS = '/gestao/voluntarios/inscricoes?prog=BAJA';
const PAIRS = '/gestao/voluntarios/repetidos?prog=BAJA';

test.beforeEach(({ page }) => slowAnswers(page));

test('who signed up: per day, with filters, and one press away from the record', async ({ page }, info) => {
	const [eva, fabi] = [`Eva Escalada de ${info.project.name}`, `Fabi Fichada de ${info.project.name}`];
	await openAs(page, accountOf('gerente', info), SIGNUPS);
	await expect(page.getByRole('region', { name: 'Competição, por dia' }).getByRole('row', { name: /^Todos/ })).toBeVisible();

	await page.getByLabel('Nome, apelido ou e-mail').fill(`de ${info.project.name}`);
	await page.getByRole('button', { name: 'Buscar' }).click();
	await expect(page.getByRole('link', { name: eva })).toBeVisible();
	await expect(page.getByRole('link', { name: fabi })).toBeVisible();
	// Eva can only work on the last day, and Fabi only on the first.
	await page.getByLabel('Pode neste dia').selectOption(told.lastDay);
	await expect(page.getByRole('link', { name: fabi })).toHaveCount(0);
	await expect(page.getByRole('row', { name: eva })).toContainText('08:00 às 12:00 (Chego de ônibus)');
	expect(page.url()).not.toContain('Eva');

	await page.getByRole('link', { name: eva }).click();
	await expect(page.getByRole('heading', { level: 1, name: eva })).toBeVisible();
});

/*
 * A header sorts the whole list, on the server. Eva can only work on the last
 * day and Fabi only on the first, but here only their names matter. The totals
 * above the list sort in the browser, and "Todos" is always their last row.
 */
test('the sign-ups and the totals sorted by a header', async ({ page }, info) => {
	await openAs(page, accountOf('gerente', info), SIGNUPS);
	const totals = page.getByRole('region', { name: 'Competição, por dia' });
	const roles = () => totals.locator('tbody th').allTextContents();
	await expect(totals.getByRole('row').last()).toContainText('Todos');
	const usual = await roles();
	const header = totals.getByRole('columnheader', { name: 'Papel' });
	const inOrder = [...usual].sort((one, other) => one.localeCompare(other, 'pt-BR'));
	for (const [sorted, expected] of [['ascending', inOrder], ['descending', [...inOrder].reverse()], ['none', usual]] as const) {
		await header.getByRole('button').click();
		await expect(header).toHaveAttribute('aria-sort', sorted);
		expect(await roles()).toEqual(expected);
		await expect(totals.getByRole('row').last()).toContainText('Todos');
	}

	await page.getByLabel('Nome, apelido ou e-mail').fill(`de ${info.project.name}`);
	await page.getByRole('button', { name: 'Buscar' }).click();
	const list = page.locator('table[aria-busy]');
	const names = async () => (await list.locator('tbody .name a, tbody .name strong').allTextContents()).map((name) => name.trim());
	await expect.poll(async () => (await names()).every((name) => name.endsWith(`de ${info.project.name}`))).toBe(true);
	const before = await names();
	expect(before.length).toBeGreaterThan(2);
	if (info.project.name === 'celular') {
		// Each person is a card, so the order is chosen in a list.
		await page.getByLabel('Ordem').selectOption('Nome, ao contrário');
	} else {
		// By name is the usual order already, so the first press changes nothing.
		const byName = list.getByRole('columnheader', { name: 'Nome' });
		await byName.getByRole('button').click();
		await expect(byName).toHaveAttribute('aria-sort', 'ascending');
		await byName.getByRole('button').click();
		await expect(byName).toHaveAttribute('aria-sort', 'descending');
	}
	await expect.poll(names).toEqual([...before].reverse());
});

test('at the event, a seat in its committee is shown in the place of a rank', async ({ page }, info) => {
	const heitor = `Heitor Historiado de ${info.project.name}`;
	await openAs(page, accountOf('gerente', info), SIGNUPS);
	await expect(page.getByRole('region', { name: 'Competição, por dia' }).getByRole('row', { name: /^Comitê/ })).toBeVisible();
	await page.getByLabel('Papel no evento').selectOption('Comitê');
	await expect(page.getByRole('row', { name: heitor })).toContainText('Comitê');
	await expect(page.getByRole('link', { name: `Fabi Fichada de ${info.project.name}` })).toHaveCount(0);
});

test('the spreadsheet has what the filters show, and nothing restricted', async ({ page }, info) => {
	const fabi = `Fabi Fichada de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), SIGNUPS);
	await page.getByLabel('Nome, apelido ou e-mail').fill(fabi);
	await page.getByRole('button', { name: 'Buscar' }).click();
	await expect(page.getByText('1 pessoa', { exact: true })).toBeVisible();
	const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Baixar a planilha' }).click()]);
	expect(download.suggestedFilename()).toMatch(/^inscricoes-teste-aberto-\d{4}-\d\d-\d\d\.csv$/);
	const text = await readFile(await download.path(), 'utf8');
	// She is in two parts of the event: the header and two lines.
	expect(text.trim().split('\r\n')).toHaveLength(3);
	expect(text).toContain(fabi);
	for (const secret of [linksOf(info).cpf.ficha, 'Vegana', '@exemplo.invalid', '90000-0000']) expect(text).not.toContain(secret);
	await expect(page.getByText('Planilha pronta.')).toBeVisible();
});

test('the spreadsheet with e-mail and telephone, only when asked for', async ({ page }, info) => {
	await openAs(page, accountOf('rh', info), SIGNUPS);
	await page.getByLabel('Nome, apelido ou e-mail').fill(`Fabi Fichada de ${info.project.name}`);
	await page.getByRole('button', { name: 'Buscar' }).click();
	await expect(page.getByText('1 pessoa', { exact: true })).toBeVisible();
	const box = page.getByLabel('Incluir e-mail e telefone');
	await expect(box).not.toBeChecked();
	await expect(page.getByText('Fica registrado quem baixou.')).toBeVisible();
	await box.check();
	const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Baixar a planilha' }).click()]);
	const text = await readFile(await download.path(), 'utf8');
	expect(text).toContain('E-mail;Telefone');
	expect(text).toContain(`${accountOf('ficha', info)}@exemplo.invalid;"(11) 90000-0000"`);
	for (const secret of [linksOf(info).cpf.ficha, 'Vegana']) expect(text).not.toContain(secret);
	await expect(page.getByText('O download foi registrado.')).toBeVisible();
});

test('how the event is going', async ({ page }, info) => {
	await openAs(page, accountOf('gerente', info), SIGNUPS);
	await page.getByRole('link', { name: 'Prazos e convites' }).click();
	await expect(page.getByLabel('Evento')).toHaveValue(/\d+/);
	await expect(page.getByLabel('Evento').locator('option:checked')).toHaveText(EVENT_NAME);
	await expect(page.getByText(/^Inscrições abertas até /)).toBeVisible();
	await expect(page.getByText('Convidadas')).toBeVisible();
	// The service that sends them is off in this stack, and HR reads it.
	await expect(page.getByText(/^Os e-mails estão parados/)).toBeVisible();
	await expect(page.getByRole('link', { name: 'Prazos e convites' })).toHaveAttribute('aria-current', 'page');
	// Another event of the list, by its number in the address.
	const other = page.getByLabel('Evento').locator('option:not(:checked)').first();
	const name = (await other.textContent()) ?? '';
	await page.getByLabel('Evento').selectOption(name);
	await expect(page).toHaveURL(/evento=\d+/);
	await expect(page.getByLabel('Evento').locator('option:checked')).toHaveText(name);
});

/*
 * Rita is in an old spreadsheet, and came back with a forum account that never
 * had that record. HR says that both are her, and she confirms it by the link
 * sent to the old address. Until she does, there are two records.
 */
test('two records of one person: side by side, and one when she confirms', async ({ page, browser }, info) => {
	const rita = `Rita Repetida de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), PAIRS);
	await page.getByRole('link', { name: `${rita} e ${rita}` }).click();
	await expect(page.getByText('Os dois têm: mesmo nome.')).toBeVisible();
	const old = `rita-antiga-${info.project.name}@exemplo.invalid`;
	await expect(page.getByRole('row', { name: /^E-mail/ })).toContainText(`${accountOf('repetida1', info)}@exemplo.invalid`);
	await expect(page.getByRole('row', { name: /^E-mail/ })).toContainText(old);
	// Each of the two has a phone, and a button that opens the conversation.
	await expect(page.getByRole('row').filter({ hasText: 'Telefone' }).getByRole('link', { name: /^WhatsApp/ })).toHaveCount(2);
	await page.getByRole('button', { name: 'É a mesma pessoa' }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByRole('button', { name: 'Juntar os dois' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escolha o cadastro que fica.');
	await dialog.getByLabel(/O primeiro:/).check();
	await expect(dialog).toContainText(`mandamos para ${old}`);
	await dialog.getByRole('button', { name: 'Pedir para a pessoa confirmar' }).click();
	const waiting = page.getByRole('region', { name: 'Esperando a pessoa' });
	await expect(waiting).toContainText(old);

	// HR gives up, and asks again.
	await waiting.getByRole('button', { name: 'Desistir de esperar' }).click();
	await dialog.getByRole('button', { name: 'Desistir de esperar' }).click();
	await expect(waiting).toHaveCount(0);
	await page.getByRole('link', { name: 'Voltar para a lista' }).click();
	const line = page.getByRole('listitem').filter({ hasText: rita });
	await expect(line).toBeVisible();
	await expect(line).not.toContainText('Esperando');
	await line.getByRole('link').click();
	await page.getByRole('button', { name: 'É a mesma pessoa' }).click();
	await dialog.getByLabel(/O primeiro:/).check();
	await dialog.getByRole('button', { name: 'Pedir para a pessoa confirmar' }).click();
	await expect(waiting).toBeVisible();
	await page.getByRole('link', { name: 'Voltar para a lista' }).click();
	await expect(line).toContainText('Esperando a pessoa confirmar, desde');

	// Rita opens what we sent to the old address, with the account she uses now.
	const hers = await (await browser.newContext()).newPage();
	await openAs(hers, accountOf('repetida1', info));
	await hers.goto(`/voluntarios/entrar#${linksOf(info).joins}`);
	await expect(hers.locator('main')).toContainText('Ela já tem um cadastro.');
	await hers.getByRole('button', { name: 'Sou eu, continuar' }).click();
	await expect(hers).toHaveURL(/\/voluntarios$/);
	await hers.context().close();

	await page.reload();
	await expect(page.getByRole('heading', { level: 1 })).toHaveText('Cadastros que podem ser da mesma pessoa');
	await expect(page.getByRole('link', { name: `Xênia Xará de ${info.project.name}` }).or(page.getByRole('link', { name: 'Igor de Teste' })).first()).toBeVisible();
	await expect(line).toHaveCount(0);
});

test('two people with one name: a colleague decided first', async ({ page, browser }, info) => {
	const xenia = `Xênia Xará de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), PAIRS);
	await page.getByRole('link', { name: `${xenia} e ${xenia}` }).click();
	await page.getByRole('button', { name: 'É a mesma pessoa' }).click();
	await page.getByRole('dialog').getByLabel(/O primeiro:/).check();

	const colleague = await (await browser.newContext()).newPage();
	await openAs(colleague, accountOf('rh2', info), PAIRS);
	await colleague.getByRole('link', { name: `${xenia} e ${xenia}` }).click();
	await colleague.getByRole('button', { name: 'São duas pessoas' }).click();
	await colleague.getByRole('dialog').getByRole('button', { name: 'São duas pessoas' }).click();
	await expect(colleague.getByRole('heading', { level: 1, name: 'Ficou anotado: são duas pessoas' })).toBeVisible();
	await colleague.context().close();

	// The two would have become one person against what the colleague saw.
	await page.getByRole('dialog').getByRole('button', { name: 'Pedir para a pessoa confirmar' }).click();
	await expect(page.getByRole('dialog').getByRole('alert')).toContainText('Alguém já decidiu sobre estes dois cadastros.');
});

test('a manager compares, and has no button to decide', async ({ page }, info) => {
	await openAs(page, accountOf('gerente', info), PAIRS);
	// Igor of the phone and Igor of the computer: nobody decides about them.
	await page.getByRole('link', { name: 'Igor de Teste e Igor de Teste' }).click();
	await expect(page.getByText('Quem decide é o RH de voluntários.')).toBeVisible();
	await expect(page.getByRole('button', { name: 'É a mesma pessoa' })).toHaveCount(0);
});

test('HR of another program sees none of it', async ({ page }, info) => {
	for (const address of [SIGNUPS, PAIRS, '/gestao/voluntarios/evento?prog=BAJA']) {
		if (address === SIGNUPS) await openAs(page, accountOf('aero', info), address);
		else await page.goto(address);
		await expect(page.getByText('Você não tem acesso a esta página')).toBeVisible();
	}
});
