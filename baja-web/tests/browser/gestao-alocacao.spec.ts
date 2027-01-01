/*
 * "Quem faz o quê": HR moves people from place to place, and each of them reads
 * it only once HR says so. In a real browser, against the real API and database.
 *
 * WHO IS WHO (seed-allocation.php). Each test has an event of its own, where the
 * demand asks for two people in Projeto and one in Final, on the first day.
 * Whoever has nothing else goes to Segurança. The first person of each event is
 * in Projeto, the second in Final, and the others are free. NOBODY WAS TOLD
 * ANYTHING when a test begins.
 *
 * "rh" and "rh2" may tell people. "gerente" changes places, and may not.
 */
import type { Locator, Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

/** Opens the board the way HR does: the tab, the round, the step. */
async function openBoard(page: Page, who: string, info: TestInfo, event: string) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `${event} de ${info.project.name}: Etapa presencial` });
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await expect(page.getByRole('heading', { level: 1, name: 'Alocação' })).toBeVisible();
	await expect(place(page, 'Projeto')).toBeVisible();
}
/** One place of the day on the screen, with its people. */
const place = (page: Page, name: string): Locator => page.getByRole('main').locator('section').filter({ has: page.getByRole('heading', { level: 2, name: new RegExp(`^${name}`) }) });
const button = (where: Page | Locator, name: string | RegExp): Locator => where.getByRole('button', { name });
/** The box with what this person will read. */
const reads = (dialog: Locator, title: string): Locator => dialog.locator('section').filter({ has: dialog.page().getByRole('heading', { name: title }) });

/** What a volunteer has on their own pages about this event, in a window of their own. */
async function readsAnything(page: Page, info: TestInfo, who: string, event: string): Promise<string> {
	const theirs = await (await page.context().browser()!.newContext()).newPage();
	await openAs(theirs, accountOf(who, info));
	const answer = await theirs.evaluate(async (address) => (await fetch(address)).text(), `/api/app/volunteer/signup?event=teste-aloca-${event}-${info.project.name}`);
	expect(answer).toContain('Etapa presencial'); // or the search would look at nothing
	await theirs.context().close();
	return answer;
}

test.beforeEach(({ page }) => slowAnswers(page));

/*
 * Alda works in Projeto and Bruno in Final. HR swaps them because somebody was
 * missing, writes a message only to Alda, and presses "Salvar e avisar".
 *
 *   - before the last press, HR sees what each of them will read
 *   - the reason is in a box that says "Só o RH lê"
 *   - after it, the board has them the other way round, and only those two were told
 *
 * Then HR moves Alda again, WITHOUT telling her: the count of people to be told
 * goes up, and her page still says what she was told before.
 */
test('two people swap places and are told, and later one is moved without being told', async ({ page }, info) => {
	await openBoard(page, 'rh', info, 'Alocação');
	await expect(place(page, 'Projeto')).toContainText('Alda Alocada');
	await expect(place(page, 'Projeto')).toContainText('1 de 2');
	await expect(page.getByText('Ninguém foi avisado ainda')).toBeVisible();

	await button(page, /^Alda Alocada/).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('heading', { name: /^Alda Alocada/ })).toBeFocused();
	await button(dialog, 'Trocar com alguém').click();
	await button(dialog, /^Bruno Bancada/).click();

	await expect(dialog.getByRole('heading', { name: 'Confira antes de salvar' })).toBeFocused();
	await expect(reads(dialog, 'O que Alda vai ler')).toContainText('Final');
	await expect(reads(dialog, 'O que Bruno vai ler')).toContainText('Projeto');
	await button(dialog, '+ Escrever uma mensagem para Alda').click();
	await dialog.getByLabel(/^Mensagem para Alda/).fill('Leve sapato fechado.');
	await expect(dialog.getByText('A mensagem só vai com “Salvar e avisar”.')).toBeVisible();
	// Nobody was told before these two: from now on, who leads an activity may move its people.
	await expect(dialog.getByText('Depois deste envio, os líderes podem mudar as pessoas dentro das suas atividades.')).toBeVisible();
	await button(dialog, 'Salvar e avisar').click();
	await expect(dialog.getByRole('heading', { name: 'Mudança salva' })).toBeVisible();
	await expect(dialog.getByRole('listitem').filter({ hasText: 'Alda' })).toContainText('Aviso enviado');
	await expect(dialog.getByRole('link', { name: /WhatsApp/ })).toHaveCount(2);
	await button(dialog, 'Pronto').click();

	await expect(dialog).toHaveCount(0);
	await expect(place(page, 'Final')).toContainText('Alda Alocada');
	await expect(place(page, 'Projeto')).toContainText('Bruno Bancada');

	// Moved to an extra place. HR may say why, and does not have to. She is not told.
	await button(page, /^Alda Alocada/).click();
	await button(dialog, 'Mudar de lugar').click();
	await dialog.getByRole('combobox', { name: 'Atividade' }).selectOption({ label: 'Tenda 1' });
	await button(dialog, 'Escolher esta atividade').click();
	const secret = dialog.getByRole('group', { name: 'Só o RH lê' });
	// The sign-up form does not offer Tenda 1. She reads its name all the same, with the activity it is part of.
	await expect(reads(dialog, 'O que Alda vai ler')).toContainText('Tenda 1 (Segurança), das');
	await expect(secret).toContainText('Você não precisa dizer.');
	await expect(secret.getByRole('radio', { name: 'Sem motivo' })).toBeChecked();
	await secret.getByRole('radio', { name: 'Outro' }).check();
	await secret.getByLabel(/^Qual\?/).fill('Segredo do RH');
	await button(dialog, 'Salvar sem avisar').click();
	await expect(dialog.getByRole('listitem').filter({ hasText: 'Alda' })).toContainText('Ainda sem aviso');
	// The window says how many people still do not know, and leads to where HR tells them.
	await expect(dialog.getByText(/ainda não (foi avisada|foram avisadas)\./)).toBeVisible();
	await dialog.getByRole('link', { name: 'Ver quem' }).click();
	await expect(page).toHaveURL(/\/alocacao\/avisos\?/);
	await expect(page.getByRole('main')).toContainText('Alda Alocada');
	await page.goBack();
	await expect(place(page, 'Tenda 1')).toContainText('Alda Alocada');
	await expect(place(page, 'Final')).toContainText('0 de 1');

	// HR finds the reason in her history. She finds it nowhere.
	await button(page, /^Alda Alocada/).click();
	await button(dialog, 'Ver histórico').click();
	await expect(dialog.getByText('Segredo do RH').first()).toBeVisible();
	await expect(dialog.getByText('Mensagem: Leve sapato fechado.')).toBeVisible();
	await button(dialog, 'Fechar').click();
	const hers = await readsAnything(page, info, 'troca1', 'troca');
	expect(hers).not.toContain('Segredo do RH');
	expect(page.url()).not.toMatch(/lda|runo/);
});

/*
 * Two of HR work at the same time, each on their own screen with the same old
 * board, and then the signal of one of them dies in the middle of a save.
 */
test('a colleague was faster, and a connection that drops while saving', async ({ page, browser }, info) => {
	const dialog = page.getByRole('dialog');
	await openBoard(page, 'rh', info, 'Alocação a Dois');
	const colleague = await (await browser.newContext()).newPage();
	await openBoard(colleague, 'rh2', info, 'Alocação a Dois');

	// Both take Elba off Projeto. The colleague presses "Salvar" first.
	for (const screen of [page, colleague]) {
		await button(screen, /^Elba Escalada/).click();
		await button(screen.getByRole('dialog'), 'Tirar deste lugar').click();
		await button(screen.getByRole('dialog'), /^Nenhuma atividade/).click();
		await expect(screen.getByRole('heading', { name: 'Confira antes de salvar' })).toBeVisible();
	}
	await button(colleague.getByRole('dialog'), 'Salvar sem avisar').click();
	await expect(colleague.getByRole('heading', { name: 'Mudança salva' })).toBeVisible();
	await colleague.context().close();

	// Nothing of the second one is saved. The page says why, and shows how it is now.
	await button(dialog, 'Salvar sem avisar').click();
	await expect(dialog.getByRole('heading', { name: 'Alguém mudou isto antes de você' })).toBeVisible();
	await button(dialog, 'Ver como está agora').click();
	await expect(page.getByText('A lista está como agora.')).toBeVisible();
	await expect(place(page, 'Projeto')).toContainText('0 de 2');

	// The server gets the change, and its answer never arrives here. Pressing "Salvar" again could do it twice, so the page offers to look first.
	await page.route('**/round/allocation/change*', async (route) => {
		if ((route.request().postDataJSON() as { rehearsal: boolean }).rehearsal) return route.continue();
		await route.fetch();
		await route.abort('connectionfailed');
	});
	await page.route('**/round/allocation/was-saved*', (route) => route.abort('connectionfailed'));
	await button(place(page, 'Projeto'), /^\+ Colocar alguém/).click();
	await button(dialog, /^Elba Escalada/).click();
	await button(dialog, 'Salvar sem avisar').click();
	// It asks by itself. The signal is still away the first time, so HR asks again.
	await expect(dialog.getByRole('heading', { name: 'A conexão caiu' })).toBeVisible();
	await expect(button(dialog, /^Salvar/)).toHaveCount(0);
	await expect(button(dialog, 'Ver se foi salvo')).toBeEnabled();
	await page.unroute('**/round/allocation/was-saved*');
	await button(dialog, 'Ver se foi salvo').click();
	await expect(dialog.getByRole('heading', { name: 'Mudança salva' })).toBeVisible();
	await button(dialog, 'Pronto').click();
	await expect(place(page, 'Projeto')).toContainText('Elba Escalada');
});

/*
 * The event is happening. The board opens on today. Gina's work has begun, so
 * before she leaves it HR says until when she worked: it counts for her
 * certificate. Hugo never came, and Iris takes his place.
 */
test('during the event: until when somebody worked, and somebody who never came', async ({ page }, info) => {
	const dialog = page.getByRole('dialog');
	await openBoard(page, 'rh', info, 'Evento de Hoje');
	await expect(button(page, /· hoje/)).toHaveAttribute('aria-pressed', 'true');

	await button(page, /^Gina Agora/).click();
	await button(dialog, 'Mudar de lugar').click();
	await button(dialog, /^Segurança/).click();
	await expect(dialog.getByRole('heading', { name: 'Este lugar já começou' })).toBeVisible();
	await expect(dialog.getByLabel('Até que horas?')).toHaveValue(/^\d\d:\d\d$/); // now, already filled in
	await button(dialog, 'Continuar').click();
	await expect(reads(dialog, 'O que Gina vai ler')).toContainText('Projeto');
	await button(dialog, 'Salvar e avisar').click();
	await expect(dialog.getByRole('listitem')).toContainText('Aviso enviado');
	await button(dialog, 'Pronto').click();
	await expect(place(page, 'Segurança')).toContainText('Gina Agora');

	await button(page, /^Hugo Agora/).click();
	await button(dialog, 'Substituir').click();
	await button(dialog, /^Iris Agora/).click();
	await button(dialog, /^Nenhuma atividade/).click();
	await dialog.getByRole('group', { name: /^Hugo/ }).getByLabel('Não trabalhou').check();
	await button(dialog, 'Continuar').click();
	await button(dialog, 'Salvar sem avisar').click();
	await expect(dialog.getByRole('heading', { name: 'Mudança salva' })).toBeVisible();
	await button(dialog, 'Pronto').click();
	await expect(place(page, 'Final')).toContainText('Iris Agora');
	await expect(place(page, 'Final')).not.toContainText('Hugo Agora');
});

/* Nobody touches the mouse. The keys are Tab, Enter and Esc, and what is chosen is always the element in focus. */
test('a change with the keyboard only', async ({ page }, info) => {
	const dialog = page.getByRole('dialog');
	const press = async (target: Locator) => {
		for (let presses = 0; presses < 60; presses++) {
			if (await target.evaluate((element) => element === document.activeElement)) return page.keyboard.press('Enter');
			await page.keyboard.press('Tab');
		}
		throw new Error('60 times Tab, and never there');
	};
	await openBoard(page, 'rh', info, 'Alocação sem Mouse');
	await press(button(page, /^Mara Teclado/));
	await press(button(dialog, 'Tirar deste lugar'));
	await expect(dialog.getByRole('heading', { name: 'E Mara, vai para onde?' })).toBeFocused();
	await page.keyboard.press('Escape');
	await expect(dialog).toHaveCount(0);
	await expect(button(page, /^Mara Teclado/)).toBeFocused();

	await page.keyboard.press('Enter');
	await press(button(dialog, 'Tirar deste lugar'));
	await press(button(dialog, /^Lugar padrão do dia/));
	await expect(dialog.getByRole('heading', { name: 'Confira antes de salvar' })).toBeFocused();
	await press(button(dialog, 'Salvar sem avisar'));
	await expect(dialog.getByRole('heading', { name: 'Mudança salva' })).toBeFocused();
	await press(button(dialog, 'Pronto'));
	await expect(page.getByText(/^Mudança salva: Mara/)).toBeFocused();
	await expect(place(page, 'Segurança')).toContainText('Mara Teclado');
});

/* HR closes the window and presses a name right after, faster than the browser says that the window closed. The new window stays open. */
test('a name pressed right after the window closes', async ({ page }, info) => {
	const dialog = page.getByRole('dialog');
	await openBoard(page, 'gerente', info, 'Alocação sem Mouse');
	await button(page, /^Mara Teclado/).click();
	await expect(button(dialog, 'Fechar')).toBeVisible();
	await page.evaluate(() => {
		const press = (text: string) => [...document.querySelectorAll('button')].find((one) => one.textContent?.trim().startsWith(text))?.click();
		press('Fechar');
		press('Noel Teclado');
	});
	await expect(dialog.getByRole('heading', { name: /^Noel Teclado/ })).toBeFocused();
	await button(dialog, 'Fechar').click();
	await expect(dialog).toHaveCount(0);
});

/*
 * Vilma may not work in Segurança any more, and still has a place there on the
 * second day: until HR solves that, nobody can tell her anything. HR swaps her
 * with Xavier on the first day. The page says why she is not told, and the
 * button says who is.
 */
test('one of the two cannot be told', async ({ page }, info) => {
	const dialog = page.getByRole('dialog');
	await openBoard(page, 'rh', info, 'Alocação com Impedimento');
	await button(page, /^Vilma Impedida/).click();
	await button(dialog, 'Trocar com alguém').click();
	await button(dialog, /^Xavier Avisado/).click();
	await expect(reads(dialog, 'Vilma não recebe aviso')).toContainText('o RH decidiu que ela fica fora');
	await expect(button(dialog, /^Salvar e avisar/)).toHaveText('Salvar e avisar só Xavier');
	await button(dialog, 'Salvar e avisar só Xavier').click();
	await expect(dialog.getByRole('listitem').filter({ hasText: 'Xavier' })).toContainText('Aviso enviado');
	await expect(dialog.getByRole('listitem').filter({ hasText: 'Vilma' })).toContainText('Ainda sem aviso');
	await button(dialog, 'Pronto').click();
	await expect(place(page, 'Final')).toContainText('Vilma Impedida');
});

/*
 * Livia leads Projeto, and has no role of HR. On her own page she writes the
 * WhatsApp group and the "recado" of Projeto and of Suspensão, which is part of it,
 * and of nothing else. What she writes for Projeto is worth for Suspensão too.
 * A link that is not of a WhatsApp group is refused.
 */
test('who leads an activity writes its group and its recado', async ({ page }, info) => {
	await openAs(page, accountOf('lider', info), '/voluntarios/lideranca');
	await button(page, 'Grupo e recado').click();
	const change = button(page, /^Mudar o grupo e o recado de/);
	await expect(change).toHaveText([/Projeto$/, /Suspensão$/]);
	await change.first().click();
	const dialog = page.getByRole('dialog', { name: 'Projeto' });
	await dialog.getByLabel('Link do grupo de WhatsApp').fill('https://exemplo.invalid/grupo');
	await dialog.getByLabel('Recado para quem trabalha lá').fill('Encontro às 7h40 na tenda.');
	await button(dialog, 'Salvar').click();
	await expect(dialog.getByRole('alert')).toContainText('WhatsApp');
	await dialog.getByLabel('Link do grupo de WhatsApp').fill('https://chat.whatsapp.com/InventadoParaOTeste01');
	await button(dialog, 'Salvar').click();
	await button(dialog, 'Pronto').click();
	const row = (name: string) => page.getByRole('listitem').filter({ has: page.getByText(name, { exact: true }) });
	await expect(row('Projeto')).toContainText('Grupo de WhatsApp próprio');
	await expect(row('Projeto')).toContainText('“Encontro às 7h40 na tenda.”');
	await expect(row('Suspensão')).toContainText('Grupo de WhatsApp: usa o de Projeto');
	await expect(page.getByRole('main')).not.toContainText('InventadoParaOTeste01');
});

/* The manager prepares the allocation, and reads who can tell people. There is no button to press in vain. */
test('somebody who may change places and may not tell anybody', async ({ page }, info) => {
	const dialog = page.getByRole('dialog');
	await openBoard(page, 'gerente', info, 'Avisos');
	await button(page, /^Jonas Avisado/).click();
	await button(dialog, 'Mudar de lugar').click();
	await button(dialog, /^Segurança/).click();
	await expect(dialog.getByText(/^Quem avisa as pessoas/)).toBeVisible();
	await expect(button(dialog, 'Salvar e avisar')).toHaveCount(0);
	await expect(button(dialog, /^\+ Escrever uma mensagem/)).toHaveCount(0);
	await button(dialog, 'Fechar').click(); // and nothing is saved
	await expect(place(page, 'Projeto')).toContainText('Jonas Avisado');
});
