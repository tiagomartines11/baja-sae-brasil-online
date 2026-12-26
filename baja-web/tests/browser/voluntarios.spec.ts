/*
 * The volunteers' pages, from the first visit to the sign-up sent, in a real
 * browser against the real forum, API and database.
 *
 * WHO IS WHO. Every test has its own made-up person (volunteers.ts), so that
 * no test depends on what another did. Besides what each test says, all of
 * them fail when something on the page moves by itself (fixtures.ts).
 */
import { expect, fillLogin, test } from './fixtures';
import { accountOf, addCourse, askToVolunteer, cardOf, CLOSED_EVENT, draftSaved, EVENT_NAME, goOn, openAs, SIGNUP, slowAnswers, TEAM_QUESTION } from './volunteers';

test.beforeEach(({ page }) => slowAnswers(page));

test('a visitor learns what volunteers do and what is open', async ({ page }) => {
	await page.goto('/voluntarios');
	const event = page.getByRole('article').filter({ hasText: EVENT_NAME });
	await expect(event).toContainText('Inscrições até');
	await expect(event).toContainText('Competição');
	await expect(event).toContainText('Relatórios');
	await expect(page.getByRole('link', { name: 'Quero ser voluntário' })).toHaveCount(1);
});

test('with nothing open, a visitor can still register', async ({ page }) => {
	// Between events. The answer is changed on its way, because the other
	// tests need the event open.
	await page.route('**/api/app/volunteer', async (route) => {
		const answer = await (await route.fetch()).json();
		await route.fulfill({ json: { ...answer, open_events: [] } });
	});
	await page.goto('/voluntarios');
	await expect(page.getByText('Nenhuma inscrição aberta agora')).toBeVisible();
	await expect(page.getByRole('link', { name: 'Quero ser voluntário' })).toBeVisible();
});

test('somebody new registers and signs up in one visit', async ({ page }, info) => {
	test.slow(); // the longest path there is
	await page.goto('/voluntarios');
	await page.getByRole('link', { name: 'Quero ser voluntário' }).click();
	await expect(page.getByRole('heading', { name: 'Ainda não tem conta?' })).toBeVisible();
	await fillLogin(page, accountOf('novo', info));

	await page.getByRole('button', { name: 'É minha primeira vez' }).click();
	await page.getByLabel('Seu nome completo').fill('Noé de Teste');
	await page.getByRole('button', { name: 'Continuar' }).click();
	// Only what we do not know yet. They have just told us their name.
	await expect(page.getByLabel(TEAM_QUESTION)).toBeVisible();
	await expect(page.getByLabel('Nome completo')).toHaveCount(0);
	await page.getByLabel('Por que você quer participar?').fill('Quero aprender.');
	await askToVolunteer(page);

	// The second half, and what it depends on.
	await expect(page.getByText('ela só vale depois que o cadastro for aprovado')).toBeVisible();
	await page.getByRole('link', { name: `Fazer minha inscrição: ${EVENT_NAME}` }).click();
	await page.getByLabel('Competição').check();
	const when = page.getByRole('group', { name: 'Quando você pode trabalhar?' });
	await when.getByRole('checkbox').first().check();
	await when.getByLabel('Tarde').check();
	const preference = page.getByRole('group', { name: 'Onde prefere trabalhar?' });
	await preference.getByRole('button', { name: 'Projeto', exact: true }).click();
	await preference.getByRole('button', { name: 'Final' }).click();
	await goOn(page, 'Para receber você bem');
	await goOn(page, 'Compromisso');
	await page.getByLabel('Li e concordo').check();
	await goOn(page, 'Suas respostas');
	await expect(page.getByText('1. Projeto')).toBeVisible();
	await expect(page.getByText(/: tarde$/)).toBeVisible();
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();

	await expect(page.getByRole('heading', { name: `Recebemos a sua inscrição: ${EVENT_NAME}` })).toBeVisible();
	await expect(page.getByText('Falta a aprovação do seu cadastro')).toBeVisible();
	await expect(page.getByText('Inscrito', { exact: true })).toBeVisible();

	await page.getByRole('link', { name: 'Voltar para Voluntários' }).click();
	await expect(page.getByText('Olá, Noé.')).toBeVisible();
	await expect(page.getByText('Em análise')).toBeVisible();
	await expect(page.getByText('Você não precisa fazer nada agora')).toBeVisible();
});

test('somebody already on file is recognised by the confirmed address', async ({ page }, info) => {
	// Antônia volunteered years ago. HR approved her then, and the forum
	// confirmed the same address we have. She only fills in what is missing.
	await openAs(page, accountOf('antiga', info));
	await expect(page.getByText('Olá, Antônia. Encontramos o seu cadastro.')).toBeVisible();
	await page.getByRole('link', { name: 'Conferir meu cadastro' }).click();
	await askToVolunteer(page, { hasPhone: true });
	await expect(page.getByText('Ele continua aprovado.')).toBeVisible();

	// Asked once: the second visit just says hello.
	await page.goto('/voluntarios');
	await expect(page.getByText('Olá, Antônia.')).toBeVisible();
	await expect(page.getByText('Encontramos o seu cadastro')).toBeHidden();
});

test('asking for a link says the same whether we know the address or not', async ({ page }, info) => {
	await openAs(page, accountOf('pedelink', info));
	const answers: string[] = [];
	for (const email of [`clara-${info.project.name}@exemplo.invalid`, `ninguem-${info.project.name}@exemplo.invalid`]) {
		await page.getByRole('button', { name: 'Já fui voluntário' }).click();
		await page.getByLabel('E-mail das inscrições anteriores').fill(email);
		await page.getByRole('button', { name: 'Enviar um link' }).click();
		await expect(page.getByRole('heading', { name: 'Confira o seu e-mail' })).toBeVisible();
		answers.push(await page.locator('main').innerText());
	}
	expect(answers[0]).toBe(answers[1]);
});

test('missing answers are named after "Enviar", and the page goes to the first', async ({ page }, info) => {
	await openAs(page, accountOf('inscreve', info), SIGNUP);
	await page.getByLabel('Competição').check();
	await page.getByRole('button', { name: 'Continuar' }).click();
	// Going on is never blocked, and nothing is red yet.
	await expect(page.getByRole('heading', { name: 'Para receber você bem' })).toBeVisible();
	await goOn(page, 'Compromisso');
	await goOn(page, 'Suas respostas');
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();

	await expect(page.getByRole('heading', { name: 'Quando e onde' })).toBeVisible();
	const when = page.getByRole('group', { name: 'Quando você pode trabalhar?' });
	await expect(when.getByText('Responda esta pergunta.')).toBeVisible();
	await when.getByRole('button', { name: 'Posso todos os dias, o dia todo' }).click();
	await expect(when.getByText('Responda esta pergunta.')).toBeHidden();
	await goOn(page, 'Para receber você bem');
	await goOn(page, 'Compromisso');
	await expect(page.getByText('É preciso aceitar para continuar.')).toBeVisible();
	await page.getByLabel('Li e concordo').check();
	await goOn(page, 'Suas respostas');
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();
	await expect(page.getByRole('heading', { name: /^Recebemos a sua inscrição/ })).toBeVisible();

	// She changes an answer while it is open...
	await page.getByRole('link', { name: 'Mudar minhas respostas' }).click();
	await page.getByLabel('Relatórios').check();
	await draftSaved(page);
	await page.goto(SIGNUP);
	await expect(page.getByText('Há mudanças que você não enviou')).toBeVisible();
	await page.getByRole('link', { name: 'Mudar minhas respostas' }).click();
	await expect(page.getByLabel('Relatórios')).toBeChecked();
	await goOn(page, 'Para receber você bem');
	await goOn(page, 'Compromisso');
	await page.getByLabel('Li e concordo').check(); // agreeing is asked every time
	await goOn(page, 'Suas respostas');
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();

	// ...leaves one part of the event...
	await page.getByRole('button', { name: 'Desistir de Relatórios' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Desistir' }).click();
	await expect(page.getByRole('listitem').filter({ hasText: 'Relatórios' })).toContainText('Desistiu');
	await expect(page.getByRole('listitem').filter({ hasText: 'Competição' })).toContainText('Inscrito');

	// ...and then all of it. "Cancelar" changes nothing.
	await page.getByRole('button', { name: 'Desistir de toda a inscrição' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
	await expect(page.getByRole('listitem').filter({ hasText: 'Competição' })).toContainText('Inscrito');
	await page.getByRole('button', { name: 'Desistir de toda a inscrição' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Desistir' }).click();
	await expect(page.getByText('Você desistiu desta inscrição.')).toBeVisible();
	await expect(page.getByRole('link', { name: 'Fazer a inscrição de novo' })).toBeVisible();
});

test('what is missing or wrong is said beside its field, and nothing typed is lost', async ({ page }, info) => {
	await openAs(page, accountOf('erra', info), '/voluntarios/cadastro');
	const phone = page.getByLabel('Celular, com DDD');
	await phone.fill('91234-5678');
	await expect(page.getByText('Falta o DDD')).toHaveCount(0); // not while they type
	await page.getByLabel(TEAM_QUESTION).fill('Nenhuma');
	await expect(page.getByText('Falta o DDD')).toBeVisible();
	await expect(phone).toHaveAccessibleDescription(/Falta o DDD/);

	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(phone).toBeFocused();
	await expect(page.getByText('Conte pelo menos um curso.')).toBeVisible();
	await phone.fill('11 91234-5678');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await addCourse(page);
	await expect(page.getByLabel(TEAM_QUESTION)).toHaveValue('Nenhuma');

	// Going away without sending: the page asks first, and staying loses nothing.
	page.once('dialog', (dialog) => dialog.dismiss());
	await page.locator('main').getByRole('link').first().or(page.getByRole('link', { name: 'Início' })).first().click();
	await expect(page.getByLabel(TEAM_QUESTION)).toHaveValue('Nenhuma');

	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
	// Asked once in a lifetime: opened again, the page has nothing to ask.
	await page.goto('/voluntarios/cadastro');
	await expect(page.getByRole('heading', { name: 'Não falta nada' })).toBeVisible();
});

test('the same data on two devices: the person chooses, and the rest stays typed', async ({ page }, info) => {
	await openAs(page, accountOf('aparelhos', info), '/voluntarios/cadastro');
	await page.getByLabel('Celular, com DDD').fill('11 95555-0001');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await addCourse(page);
	await page.getByLabel(TEAM_QUESTION).fill('Nenhuma');

	// Meanwhile, on the profile, in another window.
	const other = await page.context().newPage();
	await other.goto('/perfil');
	await cardOf(other, 'Contato').getByRole('button', { name: 'Adicionar' }).click();
	await other.getByLabel('Celular, com DDD').fill('11 95555-0002');
	await cardOf(other, 'Contato').getByRole('button', { name: 'Salvar' }).click();
	await expect(cardOf(other, 'Contato')).toContainText('Salvo');

	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	const dialog = page.getByRole('dialog', { name: 'Isto mudou em outro aparelho' });
	await expect(dialog).toContainText('(11) 95555-0002');
	await dialog.getByRole('button', { name: 'Ficar com o que está salvo' }).click();
	await expect(page.getByLabel('Celular, com DDD')).toHaveValue('(11) 95555-0002');
	await expect(page.getByLabel(TEAM_QUESTION)).toHaveValue('Nenhuma');
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
});

test('the session ends halfway: nothing typed is lost, and it can be sent after the login', async ({ page, context }, info) => {
	const username = accountOf('sessao', info);
	await openAs(page, username, '/voluntarios/cadastro');
	await page.getByLabel('Celular, com DDD').fill('11 97777-0001');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await addCourse(page);
	await page.getByLabel(TEAM_QUESTION).fill('Nenhuma');
	await context.clearCookies();
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();

	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Sua sessão terminou');
	const [second] = await Promise.all([context.waitForEvent('page'), dialog.getByRole('link', { name: 'Entrar de novo' }).click()]);
	await fillLogin(second, username);
	await expect(second.getByRole('heading', { name: `Pronto, ${username}` })).toBeVisible();

	await expect(dialog).toBeHidden();
	// Nothing goes by itself: they look at it again and press the button.
	await expect(page.getByLabel(TEAM_QUESTION)).toHaveValue('Nenhuma');
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
	await page.goto('/perfil');
	await expect(cardOf(page, 'Contato')).toContainText('(11) 97777-0001');
});

test('HR asked for something: the message, and the way to answer it', async ({ page }, info) => {
	await openAs(page, accountOf('falta', info));
	await expect(page.getByText('Em que ano você se formou? O ano parece errado.')).toBeVisible();
	await page.getByRole('link', { name: 'Completar meu cadastro' }).click();
	await expect(page.getByText('Em que ano você se formou? O ano parece errado.')).toBeVisible();
	// What she had sent is there, to correct just that.
	await expect(page.getByLabel(TEAM_QUESTION)).toHaveValue('Não');
	await expect(page.getByLabel('Ano em que concluiu')).toHaveValue('2020');
	await page.getByLabel('Ano em que concluiu').fill('2018');
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
	await page.getByRole('link', { name: 'Voltar para Voluntários' }).click();
	await expect(page.getByText('Em análise')).toBeVisible();
});

test('refused: who to write to, and no form', async ({ page }, info) => {
	await openAs(page, accountOf('recusada', info));
	await expect(page.getByText('O seu cadastro não foi aprovado.')).toBeVisible();
	await expect(page.locator('main')).toContainText('voluntarios@exemplo.invalid');
	await expect(page.locator('main')).not.toContainText('Motivo interno');
	await expect(page.locator('main').getByRole('link', { name: /cadastro|inscrição/ })).toHaveCount(0);
});

test('a result HR has not published is nowhere, not even unused in the answer', async ({ page }, info) => {
	// Sara was selected inside. If the page received that and only hid it,
	// anybody could read it with the browser's own tools.
	const bodies: string[] = [];
	page.on('response', async (response) => {
		if (response.url().includes('/api/app/volunteer')) bodies.push(await response.text().catch(() => ''));
	});
	await openAs(page, accountOf('selecionada', info));
	await expect(page.getByRole('listitem').filter({ hasText: 'Competição' })).toContainText('Inscrito');
	await expect(page.getByRole('listitem').filter({ hasText: 'Competição' })).toContainText('O resultado ainda não saiu.');
	await page.goto(SIGNUP);
	await expect(page.getByRole('heading', { name: 'O que você respondeu' })).toBeVisible();
	expect(bodies.length).toBeGreaterThan(1);
	expect(bodies.join()).not.toMatch(/selecionad|elegivel|elegível|interno/i);
});

test('sign-up closed: before and after the result, she sees it and can leave', async ({ page }, info) => {
	// Célia is selected inside for both parts. Only the reports are published.
	await openAs(page, accountOf('encerrada', info));
	const part = (name: string) => page.getByRole('listitem').filter({ hasText: name });
	const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Regional de Teste' }) });
	await expect(card.getByRole('listitem').filter({ hasText: 'Relatórios' })).toContainText('Selecionado');
	await expect(card.getByRole('listitem').filter({ hasText: 'Competição' })).toContainText('Inscrito');
	await expect(page.locator('main')).not.toContainText('interno');

	await page.getByRole('link', { name: 'Ver minha inscrição ou desistir' }).click();
	await expect(page).toHaveURL(new RegExp(CLOSED_EVENT));
	await expect(page.getByRole('link', { name: 'Mudar minhas respostas' })).toHaveCount(0);
	const dialog = page.getByRole('dialog');
	for (const name of ['Competição', 'Relatórios']) {
		await part(name).getByRole('button', { name: /Desistir/ }).click();
		await expect(dialog).toContainText('As inscrições estão encerradas');
		await dialog.getByRole('button', { name: 'Desistir' }).click();
		// Left: it cannot be left again. (After both, the page has no list any more.)
		await expect(part(name).getByRole('button')).toHaveCount(0);
		await expect(dialog).toHaveCount(0);
	}
	await page.goto('/voluntarios');
	await expect(card).toContainText('esisti');
	await expect(card).not.toContainText('Selecionado');
});
