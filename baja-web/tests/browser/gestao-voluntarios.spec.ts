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
import { accountOf, cardOf, expectPhoto, linksOf, openAs, picture, sendPhoto, slowAnswers } from './volunteers';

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
	await page.getByRole('main').getByRole('link', { name: 'Gestão de voluntários' }).click();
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

test('the list sorted by a column, whose width stays the same', async ({ page }, info) => {
	await openAs(page, accountOf('rh', info), LIST);
	await search(page, `de ${info.project.name}`);
	const names = async () => (await page.locator('tbody .name a').allTextContents()).map((name) => name.trim());
	const inOrder = async (direction: 1 | -1) => {
		await expect(page.locator('table')).toHaveAttribute('aria-busy', 'false');
		const shown = await names();
		expect(shown.length).toBeGreaterThan(5);
		expect(shown).toEqual([...shown].sort((one, other) => direction * one.localeCompare(other, 'pt-BR')));
	};
	if (info.project.name === 'celular') {
		// On a phone each person is a card: there is no header to press.
		await page.getByLabel('Ordem').selectOption('Nome');
		await expect(page.locator('table')).toHaveAttribute('aria-busy', 'true');
		await inOrder(1);
		return;
	}
	const header = (name: string) => page.getByRole('columnheader', { name });
	const widths = () => page.locator('thead th').evaluateAll((cells) => cells.map((cell) => cell.getBoundingClientRect().width));
	await expect(header('Nome')).toBeVisible();
	const before = await widths();
	const button = header('Nome').getByRole('button');
	for (const [sorted, direction] of [['ascending', 1], ['descending', -1]] as const) {
		await button.click();
		await expect(header('Nome')).toHaveAttribute('aria-sort', sorted);
		await inOrder(direction);
		expect(await widths()).toEqual(before);
	}
	// Another column, and a third press on it: the list's own order again.
	for (const sorted of ['ascending', 'descending', 'none']) {
		await header('Cargo').getByRole('button').click();
		await expect(header('Cargo')).toHaveAttribute('aria-sort', sorted);
		await expect(header('Nome')).toHaveAttribute('aria-sort', 'none');
		await expect(page.locator('table')).toHaveAttribute('aria-busy', 'false');
		expect(await widths()).toEqual(before);
	}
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

test('what people answered about teams: read on the list, several cleared at once', async ({ page, browser }, info) => {
	const [vera, vilma, vania] = ['Vera', 'Vilma', 'Vânia'].map((name) => `${name} Vinculada de ${info.project.name}`);
	await openAs(page, accountOf('rh', info), LIST);
	// Whoever still waits cannot be approved with the others, and the list says why.
	await search(page, `Vinculada de ${info.project.name}`);
	await expect(page.getByRole('row', { name: vania })).toContainText('Vínculo por avaliar');
	await expect(page.getByLabel(`Marcar ${vania}`)).toHaveCount(0);

	await page.getByLabel('Vínculo com equipe').selectOption('Por avaliar');
	const line = (name: string) => page.getByRole('listitem').filter({ hasText: name });
	await expect(line(vera)).toContainText('Meu irmão é da Equipe Inventada.');
	await expect(line(vera)).toContainText('Ele entrou em 2024.');
	await expect(line(vania)).toContainText('Não');
	await expect(page.getByRole('checkbox', { checked: true })).toHaveCount(0);

	// Meanwhile a colleague restricts Vilma.
	const colleague = await (await browser.newContext()).newPage();
	await openAs(colleague, accountOf('rh2', info), LIST);
	await search(colleague, vilma);
	await colleague.getByLabel('Vínculo com equipe').selectOption('Por avaliar');
	await colleague.getByRole('button', { name: `Avaliar ${vilma}` }).click();
	const restriction = colleague.getByRole('dialog');
	await expect(restriction).toContainText('Oriento a Equipe Inventada.');
	await expect(restriction.getByRole('radio', { checked: true })).toHaveCount(0);
	await restriction.getByLabel('Com restrição').check();
	await restriction.getByLabel('Equipes, uma por linha').fill('Equipe Inventada\nEquipe Imaginária');
	await restriction.getByLabel('Projeto', { exact: true }).check();
	await restriction.getByLabel(/^Motivo/).fill('É orientadora');
	await restriction.getByRole('button', { name: 'Guardar a avaliação' }).click();
	await expect(colleague.getByText(`${vilma}: Com restrição.`)).toBeVisible();
	await colleague.context().close();

	await page.getByLabel(`Marcar ${vilma}`).check();
	await page.getByLabel(`Marcar ${vania}`).check();
	await page.getByRole('button', { name: 'Sem impedimento: 2' }).click();
	await expect(page.getByText(`1 resposta sem impedimento. Ficou de fora: ${vilma} (já foi avaliada: Com restrição).`)).toBeVisible();
	await expect(line(vania)).toHaveCount(0);
	await expect(line(vera)).toBeVisible();
	await page.getByLabel('Vínculo com equipe').selectOption('Com restrição');
	await page.getByRole('link', { name: vilma }).click();
	const relation = page.getByRole('region', { name: 'Vínculo com equipes' });
	for (const text of ['Oriento a Equipe Inventada.', 'Com restrição', 'Equipe Inventada; Equipe Imaginária', 'Não pode atuar em: Projeto', 'Motivo: É orientadora', `por ${accountOf('rh2', info)}`]) await expect(relation).toContainText(text);
});

test('evaluating one answer on the record, and changing one\'s mind', async ({ page }, info) => {
	await openAs(page, accountOf('rh', info), record(info));
	const relation = page.getByRole('region', { name: 'Vínculo com equipes' });
	await expect(relation).toContainText('Fui da Equipe Inventada até 2019.');
	await expect(relation).toContainText('Por avaliar');
	const dialog = page.getByRole('dialog');
	await relation.getByRole('button', { name: 'Avaliar' }).click();
	const save = dialog.getByRole('button', { name: 'Guardar a avaliação' });
	await save.click();
	await expect(dialog.getByRole('alert')).toHaveText('Escolha um dos três resultados.');
	await dialog.getByLabel('Não elegível enquanto durar').check();
	await save.click();
	await expect(dialog.getByRole('alert')).toHaveText('Escreva o motivo.');
	await dialog.getByLabel(/^Motivo/).fill('Achei que ainda era da equipe');
	await save.click();
	await expect(relation).toContainText('Motivo: Achei que ainda era da equipe');
	await relation.getByRole('button', { name: 'Mudar a avaliação' }).click();
	await dialog.getByLabel('Sem impedimento').check();
	await dialog.getByLabel(/^Motivo/).fill('Saiu em 2019');
	await save.click();
	await expect(relation).toContainText('Motivo: Saiu em 2019');
	await expect(relation).toContainText('Sem impedimento');
});

test('a record: what is there, and what has to be asked for', async ({ page }, info) => {
	const cpf = linksOf(info).cpf.ficha;
	await openAs(page, accountOf('rh', info), record(info));
	await expect(page.getByText('Equipe Inventada').first()).toBeVisible();
	const history = page.getByRole('region', { name: 'Já trabalhou em' });
	await expect(history.getByRole('heading', { level: 3 })).toHaveText('Nacional de Antes 2020');
	await expect(history.getByRole('listitem')).toContainText('Projeto (confirmado)');
	await expect(page.getByText(/^Em observação, desde/)).toBeVisible();
	// An area that is not in the list, and whose words those are.
	await expect(page.getByText('Outras áreas, escritas pela pessoa')).toBeVisible();
	await expect(page.getByText('<b>Solda</b>, robótica', { exact: true })).toBeVisible();
	// The phone opens a conversation, in another tab that does not learn where it came from.
	const whatsapp = page.getByRole('link', { name: /^WhatsApp/ });
	await expect(whatsapp).toHaveAttribute('href', 'https://api.whatsapp.com/send?phone=5511900000000');
	await expect(whatsapp).toHaveAttribute('target', '_blank');
	await expect(whatsapp).toHaveAttribute('rel', 'noopener noreferrer');
	// None of the three restricted things came with the page.
	for (const secret of [cpf, 'Motivo que poucos podem ler', 'Vegana']) await expect(page.locator('main')).not.toContainText(secret);

	// She signed up for two events, and has a place in one: only there can somebody read what she eats.
	await expect(page.getByRole('button', { name: 'Ver respostas reservadas' })).toHaveCount(1);
	const dialog = page.getByRole('dialog');
	for (const [button, secret] of [['Ver o CPF completo', cpf], ['Ver o motivo da situação', 'Motivo que poucos podem ler'], ['Ver respostas reservadas', 'Vegana (ainda não confirmada)']]) {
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

test('two people typed one CPF: HR checks it with one, and the page asks the other for theirs', async ({ page, browser }, info) => {
	const { cpf } = linksOf(info);
	await openAs(page, accountOf('rh', info), LIST);
	await openRecord(page, `Cora Conferida de ${info.project.name}`);
	await page.getByRole('button', { name: 'Conferir a identidade' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Outra pessoa escreveu este mesmo CPF.');
	await dialog.getByLabel('Pessoalmente, com um documento com foto').check();
	await dialog.getByLabel('CPF que está no documento').fill(cpf.cpf1);
	await dialog.getByRole('button', { name: 'Confere' }).click();
	await expect(page.getByText(/^Conferida em .*, por vol-rh/)).toBeVisible();

	// The e-mail sends him to /voluntarios: from there, the card with the field is one press away.
	const his = await (await browser.newContext()).newPage();
	await openAs(his, accountOf('cpf2', info), '/voluntarios');
	await expect(his.getByText('Falta o seu CPF')).toBeVisible();
	await expect(his.locator('main')).not.toContainText(/Cora|outra pessoa|Tudo certo/);
	await his.getByRole('link', { name: 'Abrir o meu perfil' }).click();
	const card = cardOf(his, 'Identificação');
	await expect(card).toContainText('Confira o número no documento e escreva o seu CPF de novo.');
	await card.getByRole('button', { name: 'Editar' }).click();
	await his.getByLabel('CPF', { exact: true }).fill(cpf.novo);
	await card.getByRole('button', { name: 'Salvar' }).click();
	await expect(card).toContainText('Salvo');
	await expect(card).not.toContainText('Confira o número');
	await his.goto('/voluntarios');
	await expect(his.getByText('Olá, Caio.')).toBeVisible();
	await expect(his.getByText('Falta o seu CPF')).toHaveCount(0);
	await his.context().close();
});

test('a colleague settles what was to check meanwhile: nothing in the box jumps', async ({ page }, info) => {
	// Seen by chance when two tests changed one record. Here the second answer
	// about the record is changed on its way, so that it happens every time.
	let answers = 0;
	await page.route('**/manage/volunteers/registration?**', async (route) => {
		const answer = await route.fetch();
		const data = (await answer.json()) as { to_check: string[] };
		await new Promise((done) => setTimeout(done, 600));
		await route.fulfill({ response: answer, json: { ...data, to_check: answers++ === 0 ? ['relation'] : [] } });
	});
	await openAs(page, accountOf('gerente', info), record(info));
	await expect(decision(page).getByRole('heading', { name: 'Para conferir' })).toBeVisible();
	await page.getByRole('button', { name: 'Conferir a identidade' }).click();
	await page.getByLabel('Pelo gov.br').check();
	await page.getByLabel('CPF que está no documento').fill(linksOf(info).cpf.ficha);
	await page.getByRole('button', { name: 'Confere', exact: true }).click();
	await expect(decision(page).getByRole('heading', { name: 'Para conferir' })).toHaveCount(0);
	await expect(decision(page).getByText('Quem decide é o RH de voluntários.')).toBeVisible();
});

/*
 * Otto's address is from an old spreadsheet, and he has no forum account here.
 * HR writes the one he uses now. Of Fabi, who has an account, the address is
 * the forum's: there is nothing to press.
 */
test('correcting the address of somebody with no forum account', async ({ page }, info) => {
	const device = info.project.name;
	await openAs(page, accountOf('rh', info), LIST);
	// The list opens on those waiting for an answer. His registration came approved, from the spreadsheet.
	await page.getByLabel('Situação').selectOption('Aprovado');
	await openRecord(page, `Otto Antigo de ${device}`);
	await expect(page.getByText(`antigo-${device}@exemplo.invalid`)).toBeVisible();
	await page.getByRole('button', { name: 'Corrigir o e-mail' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('sem dizer qual é o novo');
	await dialog.getByLabel('E-mail novo').fill('otto@');
	await dialog.getByRole('button', { name: 'Corrigir' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escreva o motivo.');
	await dialog.getByLabel(/^Motivo/).fill('Pediu por telefone');
	await dialog.getByRole('button', { name: 'Corrigir' }).click();
	await expect(dialog.getByRole('alert')).toContainText('e-mail');
	await dialog.getByLabel('E-mail novo').fill(`otto-${device}@exemplo.invalid`);
	await dialog.getByRole('button', { name: 'Corrigir' }).click();
	await expect(dialog).toHaveCount(0);
	await expect(page.getByText(`otto-${device}@exemplo.invalid`)).toBeVisible();
	await expect(page.getByText(`antigo-${device}@exemplo.invalid`)).toHaveCount(0);

	await page.goto(record(info));
	await expect(page.getByRole('button', { name: 'Ver o CPF completo' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Corrigir o e-mail' })).toHaveCount(0);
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

test('what a person changed or told us: a new name after the check, a mistake, a phone that is wrong', async ({ page }, info) => {
	const name = `Nara Renomeada de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), LIST);
	await page.getByLabel('Precisa de atenção').selectOption('Nome mudou depois da conferência');
	await expect(page.getByLabel('Situação')).toHaveValue('');
	await expect(page.getByRole('row', { name })).toContainText('Apontou um erro');
	await openRecord(page, name);
	const concerns = page.getByRole('region', { name: 'A pessoa mudou ou avisou' });
	await expect(concerns).toContainText(`Antes: Nara Nomeada de ${info.project.name}`);
	await expect(page.getByText('Faltam números no telefone.')).toBeVisible();
	await expect(page.getByRole('link', { name: /^WhatsApp/ })).toHaveCount(0); // it would call nobody

	const dialog = page.getByRole('dialog');
	await concerns.getByRole('button', { name: 'Conferir o nome' }).click();
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escolha uma das duas.');
	await dialog.getByLabel('Não, é preciso ver o documento de novo').check();
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(concerns).not.toContainText('Nara Nomeada');
	await expect(page.getByText('Ainda não conferida')).toBeVisible();

	await expect(concerns.getByRole('blockquote')).toHaveText('Fui em outra atividade.');
	await concerns.getByRole('button', { name: 'Está certo como está' }).click();
	await dialog.getByRole('button', { name: 'Está certo como está' }).click();
	await expect(concerns).toContainText('Tudo respondido.');
});

test('HR corrects a line of the history, and takes another away', async ({ page }, info) => {
	const name = `Heitor Historiado de ${info.project.name}`;
	await openAs(page, accountOf('gerente', info), LIST);
	await openRecord(page, name);
	await expect(page.getByText(/^Comitê nacional \(Coordenador\), desde /)).toBeVisible();
	const history = page.getByRole('region', { name: 'Já trabalhou em' });
	await expect(history.getByRole('heading', { level: 3 })).toHaveText(['Nacional de Antes 2020', 'Regional de Antes 2019']);
	// What he wrote himself is his.
	await expect(history.getByRole('button', { name: 'Corrigir Projeto, em Regional de Antes 2019' })).toHaveCount(0);

	await history.getByRole('button', { name: 'Corrigir Projeto, em Nacional de Antes 2020' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByLabel('Nome do evento')).toHaveValue('Nacional de Antes');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Mude algum campo, ou marque que não aconteceu.');
	await dialog.getByLabel('Como sabemos').selectOption('Registrado no evento');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escreva o motivo, só para o RH.');
	await dialog.getByLabel(/^Motivo/).fill('Conferido na lista de presença.');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(history.getByText('Projeto (confirmado)')).toBeVisible();

	await history.getByRole('button', { name: 'Corrigir Final, em Nacional de Antes 2020' }).click();
	await dialog.getByLabel('Isto não aconteceu: tirar do histórico').check();
	await expect(dialog.getByLabel('Atividade')).toBeDisabled();
	await dialog.getByLabel(/^Motivo/).fill('A final não teve voluntários.');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(history.getByText(/^Final/)).toHaveCount(0);
	await expect(history.getByRole('listitem')).toHaveCount(2);
});

test('one person let into an event for others, and taken out again', async ({ page }, info) => {
	const [name, event] = [`Edu Excetuado de ${info.project.name}`, `Evento em Preparação de ${info.project.name}`];
	await openAs(page, accountOf('gerente', info), LIST);
	await openRecord(page, name);
	await page.getByRole('button', { name: 'Abrir uma exceção de público' }).click();
	const dialog = page.getByRole('dialog');
	await dialog.getByLabel('Evento').selectOption(`${event}: quem ainda não é formado`);
	await dialog.getByRole('button', { name: 'Abrir a exceção' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escreva o motivo.');
	await dialog.getByLabel(/^Motivo/).fill('Combinado com o comitê');
	await dialog.getByRole('button', { name: 'Abrir a exceção' }).click();
	await expect(page.getByText(`Agora esta pessoa pode se inscrever em: ${event}.`)).toBeVisible();

	await page.goto('/gestao/voluntarios/evento?prog=BAJA');
	await page.getByLabel('Evento').selectOption(event);
	const exceptions = page.getByRole('region', { name: 'Exceções de público' });
	await expect(exceptions.getByRole('listitem')).toContainText([`${name}`]);
	await expect(exceptions).toContainText('Combinado com o comitê');
	await exceptions.getByRole('button', { name: 'Tirar' }).click();
	await dialog.getByRole('button', { name: 'Tirar' }).click();
	await expect(exceptions).toContainText('Ninguém.');

	// And who the event is for.
	await expect(page.getByText('Quem ainda não é formado', { exact: true })).toBeVisible();
	await page.getByRole('button', { name: 'Mudar para quem é' }).click();
	await dialog.getByLabel('Quem já é formado').check();
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(dialog).toHaveCount(0);
	await expect(page.getByText('Quem já é formado')).toBeVisible();
});

test('HR removes a photo that is not suitable: the person reads why, sends another, and loses nothing', async ({ page, browser }, info) => {
	const name = `Flávia Fotografada de ${info.project.name}`;
	const hers = await (await browser.newContext()).newPage();
	await openAs(hers, accountOf('foto', info), '/perfil');
	await sendPhoto(hers);

	await openAs(page, accountOf('rh', info), LIST);
	// In the list, small, beside the name. A screen reader gets the name only, so it is found by its place.
	await search(page, name);
	const small = page.getByRole('row').filter({ hasText: name }).locator('img');
	await expect.poll(() => small.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(256);
	await openRecord(page, name);
	await expectPhoto(page, `Foto de ${name}`);
	const section = page.getByRole('region', { name: 'Foto', exact: true });
	await section.getByRole('button', { name: 'Retirar a foto' }).click();
	const dialog = page.getByRole('dialog', { name: `Retirar a foto de ${name}?` });
	await dialog.getByRole('button', { name: 'Retirar a foto' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escreva o motivo. A pessoa vai ler.');
	await dialog.getByLabel(/^Motivo/).fill('Não dá para ver o seu rosto.');
	await dialog.getByRole('button', { name: 'Retirar a foto' }).click();
	await expect(section).toContainText('A pessoa ainda não enviou outra.');
	await expect(section.getByRole('img')).toHaveCount(0);
	await expect(decision(page).getByText('Em análise')).toBeVisible(); // nothing else changed

	await hers.goto('/voluntarios');
	await expect(hers.getByText('Motivo: Não dá para ver o seu rosto.')).toBeVisible();
	await hers.getByRole('link', { name: 'Enviar outra foto' }).click();
	await expect(cardOf(hers, 'Foto')).toContainText('Não dá para ver o seu rosto.');
	await sendPhoto(hers);
	await expect(cardOf(hers, 'Foto')).not.toContainText('O RH retirou');
	await hers.goto('/voluntarios');
	await expect(hers.getByText('Olá, Flávia.')).toBeVisible();
	await expect(hers.getByText('O RH retirou a sua foto')).toHaveCount(0);
	await page.reload();
	await expectPhoto(page, `Foto de ${name}`);
	await hers.context().close();
});

test('HR changes a photo: with a file, and then cutting the same one again. The person reads why, and the note goes with their own photo', async ({ page, browser }, info) => {
	const name = `Trícia Trocada de ${info.project.name}`;
	await openAs(page, accountOf('rh', info), LIST);
	await openRecord(page, name);
	const section = page.getByRole('region', { name: 'Foto', exact: true });
	const shown = () => section.getByRole('img').getAttribute('src');
	const cutting = page.getByRole('dialog', { name: `Ajuste a foto de ${name}` });
	const use = cutting.getByRole('button', { name: 'Usar esta foto' });
	const reason = cutting.getByLabel(/^Motivo/);

	// They sent none yet, so HR puts the first. Something that is not a picture is refused where it is chosen.
	await expect(section).toContainText('A pessoa ainda não enviou.');
	await section.getByRole('button', { name: 'Colocar uma foto' }).click();
	const choosing = page.getByRole('dialog', { name: `Colocar uma foto de ${name}` });
	await choosing.getByLabel('Escolher um arquivo').setInputFiles({ name: 'foto.png', mimeType: 'image/png', buffer: Buffer.from('isto não é uma foto') });
	await expect(choosing).toContainText('Não conseguimos abrir este arquivo.');
	await choosing.getByLabel('Escolher um arquivo').setInputFiles(picture());
	// Before confirming, HR reads that the person will read it. Without a reason it does not go.
	await expect(cutting).toContainText('A pessoa lê o motivo no perfil, ao lado da foto nova');
	await use.click();
	await expect(cutting.getByRole('alert')).toHaveText('Escreva o motivo. A pessoa vai ler.');
	await reason.fill('Você mandou esta por telefone.');
	await use.click();
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expectPhoto(page, `Foto de ${name}`);
	await expect(section).toContainText('Escolhida pelo RH em');
	await expect(decision(page).getByText('Em análise')).toBeVisible(); // nothing else changed

	// The photo that is there, cut again.
	const first = await shown();
	await section.getByRole('button', { name: 'Trocar a foto' }).click();
	await page.getByRole('button', { name: 'Recortar a foto atual' }).click();
	await cutting.getByRole('slider').press('ArrowRight');
	await reason.fill('Ficou mais perto do rosto.');
	await use.click();
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expect.poll(shown).not.toBe(first);
	await expectPhoto(page, `Foto de ${name}`);

	// The person reads the last reason on both of their pages.
	const theirs = await (await browser.newContext()).newPage();
	await openAs(theirs, accountOf('fototroca', info), '/voluntarios');
	await expect(theirs.getByText('O RH escolheu outra foto para o seu cadastro')).toBeVisible();
	await expect(theirs.getByText('Ficou mais perto do rosto.')).toBeVisible();
	await theirs.goto('/perfil');
	await expect(cardOf(theirs, 'Foto')).toContainText('O RH escolheu esta foto para o seu cadastro. Motivo: Ficou mais perto do rosto.');
	await expectPhoto(theirs, 'A sua foto');

	// HR still has the page open, and the person sends another: HR's change is refused, and the page shows the new one.
	await section.getByRole('button', { name: 'Trocar a foto' }).click();
	await page.getByLabel('Escolher um arquivo').setInputFiles(picture(600, 800, [160, 60, 40]));
	await reason.fill('Esta é melhor.');
	const second = await shown();
	await sendPhoto(theirs);
	await expect(cardOf(theirs, 'Foto')).not.toContainText('O RH escolheu');
	await use.click();
	await expect(cutting.getByRole('alert')).toContainText('A foto mudou enquanto a página estava aberta. Nada foi feito.');
	await cutting.getByRole('button', { name: 'Cancelar' }).click();
	await expect.poll(shown).not.toBe(second);
	await expect(section).toContainText('Enviada em');
	await theirs.context().close();
});
