/*
 * The volunteers' pages, from the first visit to the sign-up sent, in a real
 * browser against the real forum, API and database.
 *
 * WHO IS WHO. Every test has its own made-up person (volunteers.ts), so that
 * no test depends on what another did. Besides what each test says, all of
 * them fail when something on the page moves by itself (fixtures.ts).
 */
import { expect, fillLogin, test } from './fixtures';
import {
	accountOf, addCourse, askToVolunteer, cardOf, CLOSED_EVENT, draftSaved, EVENT_NAME, fillSignup, neverTookPart, openAs, sendPhoto, sendSignup, SIGNUP, slowAnswers,
	agreeWithRules, RULES_TICK, COMISSARIOS_EVENT_NAME, COMISSARIOS_SIGNUP, answerTeams, teamAnswer, TEAM_TEXT
} from './volunteers';

test.beforeEach(({ page }) => slowAnswers(page));

test('a visitor learns what volunteers do and what is open', async ({ page }) => {
	await page.goto('/voluntarios');
	const event = page.getByRole('article').filter({ hasText: EVENT_NAME });
	await expect(event).toContainText('Inscrições até');
	await expect(event).toContainText('Competição');
	await expect(event).toContainText('Relatórios');
	await expect(page.getByRole('heading', { level: 2, name: 'Inscrições abertas' })).toBeVisible();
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

test('before registration opens, the page says so and has nothing to press', async ({ page }, info) => {
	// HR is still preparing the program. The answer is changed on its way,
	// because the other tests need it ready. That the server really answers
	// this, and refuses a name sent anyway, is in ArrivalTest.php.
	await page.route('**/api/app/volunteer', async (route) => {
		const answer = await (await route.fetch()).json();
		await route.fulfill({ json: { ...answer, registration_open: false, open_events: [], me: null } });
	});
	const saysSo = async () => {
		await expect(page.getByText('O cadastro de voluntários ainda não abriu')).toBeVisible();
		await expect(page.getByText('Volte em breve.')).toBeVisible();
		await expect(page.locator('main')).not.toContainText('Você já pode fazer o seu cadastro');
		await expect(page.locator('main').getByRole('button')).toHaveCount(0);
		await expect(page.locator('main').getByRole('textbox')).toHaveCount(0);
		await expect(page.getByRole('link', { name: 'Quero ser voluntário' })).toHaveCount(0);
	};
	await page.goto('/voluntarios');
	await saysSo();
	// The same once logged in, with an account nobody knows: it is not asked who it is.
	await openAs(page, accountOf('cedo', info));
	await saysSo();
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
	await expect(teamAnswer(page, 'Não')).toBeVisible();
	await expect(page.getByLabel('Nome completo')).toHaveCount(0);
	await page.getByLabel('Por que você quer participar?').fill('Quero aprender.');
	await askToVolunteer(page);

	// The second half, and what it depends on.
	await expect(page.getByText('ela só vale depois que o cadastro for aprovado')).toBeVisible();
	await page.getByRole('link', { name: `Fazer minha inscrição: ${EVENT_NAME}` }).click();
	await neverTookPart(page);
	await fillSignup(page);
	const preference = page.getByRole('group', { name: 'Onde prefere trabalhar?' });
	await preference.getByRole('button', { name: 'Projeto', exact: true }).click();
	await preference.getByRole('button', { name: 'Final' }).click();
	// What they answered about teams a moment ago is there, to confirm.
	await expect(page.getByRole('blockquote')).toHaveText('Não');
	await page.getByLabel('Continua igual').check();
	await sendSignup(page);

	await expect(page.getByText('1. Projeto')).toBeVisible();
	await expect(page.getByText(/: tarde$/)).toBeVisible();
	await expect(page.getByText('Falta a aprovação do seu cadastro')).toBeVisible();
	await expect(page.getByText('Inscrito', { exact: true })).toBeVisible();

	await page.getByRole('link', { name: 'Voltar para Voluntários' }).click();
	await expect(page.getByText('Olá, Noé.')).toBeVisible();
	await expect(page.getByText('Em análise')).toBeVisible();
	await expect(page.getByText('Você não precisa fazer nada agora')).toBeVisible();
});

test('somebody from an old spreadsheet signs up without asking to be a volunteer again', async ({ page }, info) => {
	// Antônia volunteered years ago. HR approved her then, and the forum
	// confirmed the same address we have. Nobody knows what she studied, and
	// the event has one sign-up for who has a degree and one for who has not.
	await openAs(page, accountOf('antiga', info));
	await expect(page.getByText('Olá, Antônia. Encontramos o seu cadastro.')).toBeVisible();
	await expect(page.getByText(EVENT_NAME)).toHaveCount(0); // nobody guesses which one is hers
	await addCourse(page);
	await page.getByRole('button', { name: 'Continuar' }).click();
	await page.getByRole('link', { name: `Fazer minha inscrição: ${EVENT_NAME}` }).click();

	// Only what is missing, once: the phone is on file.
	await expect(page.getByText('Antes, o que falta no seu perfil.')).toBeVisible();
	await expect(page.getByLabel('Celular, com DDD')).toHaveCount(0);
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await page.getByRole('button', { name: 'Continuar' }).click();

	await neverTookPart(page);
	await fillSignup(page);
	await answerTeams(page, 'Não'); // never answered: nothing to confirm
	await agreeWithRules(page); // the others agreed when they registered
	await expect(page.getByLabel('Continua igual')).toHaveCount(0);
	await sendSignup(page);
	await expect(page.getByText('Falta a aprovação')).toHaveCount(0);

	await page.goto('/voluntarios');
	await expect(page.getByText('Olá, Antônia.')).toBeVisible();
	await expect(page.getByText('Encontramos o seu cadastro')).toBeHidden();
	await expect(page.getByText('Aprovado', { exact: true })).toBeVisible();
});

test('a wrong phone and an old course are put right on the way to the sign-up', async ({ page }, info) => {
	// Olga's data came from an old spreadsheet. The phone was never a phone.
	await openAs(page, accountOf('foneantigo', info), SIGNUP);
	const phone = page.getByLabel('Celular, com DDD');
	await expect(phone).toHaveValue('9111-11'); // shown as it is, to correct
	await phone.fill('11 96666-0001');
	await page.getByRole('button', { name: 'Continuar' }).click();
	await expect(page.getByText('Diga se continua igual.')).toBeVisible();
	await page.getByLabel('Continua igual').check();
	await page.getByRole('button', { name: 'Continuar' }).click();
	await expect(page.getByRole('heading', { name: 'Quando e onde' })).toBeVisible();
	await page.goto('/perfil');
	await expect(cardOf(page, 'Contato')).toContainText('(11) 96666-0001');
});

test('who has no finished degree sees only the sign-up for them', async ({ page }, info) => {
	await openAs(page, accountOf('estudante', info));
	await expect(page.getByRole('link', { name: `Fazer minha inscrição: ${COMISSARIOS_EVENT_NAME}` })).toBeVisible();
	await expect(page.locator('main')).not.toContainText(EVENT_NAME);
	// A friend sent her the address of the other one.
	await page.goto(SIGNUP);
	await expect(page.getByText('Esta inscrição não é para você')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Enviar minha inscrição' })).toHaveCount(0);
});

test('who has a finished degree sees the other sign-up', async ({ page }, info) => {
	await openAs(page, accountOf('formada', info));
	await expect(page.getByRole('link', { name: `Fazer minha inscrição: ${EVENT_NAME}` })).toBeVisible();
	await expect(page.locator('main')).not.toContainText(COMISSARIOS_EVENT_NAME);
});

test('two open events: each has its own button, also with a draft in only one of them', async ({ page }, info) => {
	// Dalva may sign up for both. A person like her thought that there was
	// only one, because only the first had a button.
	await openAs(page, accountOf('doisabertos', info));
	const card = (name: string) => page.getByRole('article').filter({ has: page.getByRole('heading', { name, exact: true }) });
	const button = (name: string, label: string) => card(name).getByRole('link', { name: `${label}: ${name}`, exact: true });
	await expect(button(EVENT_NAME, 'Fazer minha inscrição')).toBeVisible();
	await expect(button(COMISSARIOS_EVENT_NAME, 'Fazer minha inscrição')).toBeVisible();
	// No big button that seems to choose for her, and nothing that says she is done.
	await expect(page.getByRole('link', { name: /minha inscrição/ })).toHaveCount(2);
	await expect(page.locator('main')).not.toContainText('Você não precisa fazer nada');

	// She begins the second one, and comes back.
	await button(COMISSARIOS_EVENT_NAME, 'Fazer minha inscrição').click();
	await neverTookPart(page);
	// Her last answer, and not only the ones before it.
	const saved = page.waitForResponse((answer) => answer.url().includes('/signup/draft') && (answer.request().postData() ?? '').includes('"compromisso":true'));
	await fillSignup(page);
	expect((await saved).ok()).toBe(true);
	await page.goto('/voluntarios');
	await expect(card(COMISSARIOS_EVENT_NAME)).toContainText('Você já começou. O que preencheu está salvo.');
	await expect(button(EVENT_NAME, 'Fazer minha inscrição')).toBeVisible();

	// Sent: it goes to hers, and the other one can still be begun.
	await button(COMISSARIOS_EVENT_NAME, 'Continuar minha inscrição').click();
	await page.getByLabel('Continua igual').check();
	await expect(page.getByLabel('Competição')).toBeChecked(); // as she left it
	await page.getByLabel('Li e concordo', { exact: true }).check(); // "I agree" has to be given every time (ValoresConhecidos.php)
	await sendSignup(page);
	await page.goto('/voluntarios');
	await expect(page.locator('section').filter({ has: page.getByRole('heading', { name: COMISSARIOS_EVENT_NAME }) })).toContainText('Inscrito');
	await expect(card(COMISSARIOS_EVENT_NAME)).toHaveCount(0);
	await expect(button(EVENT_NAME, 'Fazer minha inscrição')).toBeVisible();
});

test('the history in the sign-up: filled in once, then one line that can be opened', async ({ page }, info) => {
	// The situation: somebody who was at ten events has a list of them longer
	// than the form, between them and what they came to answer.
	await openAs(page, accountOf('resumo', info), SIGNUP);
	const add = async (name: string, year: string) => {
		await page.getByRole('button', { name: 'Adicionar ao histórico' }).click();
		await page.getByLabel('Evento', { exact: true }).selectOption('Outro evento');
		await page.getByLabel('Nome do evento').fill(name);
		await page.getByLabel('Ano', { exact: true }).fill(year);
		await page.getByRole('group', { name: 'Marque tudo o que você fez neste evento' }).getByRole('checkbox').first().check();
		await page.getByRole('button', { name: 'Salvar' }).click();
	};
	await add('Regional Inventado', '2014');
	const inShort = page.getByRole('region', { name: 'Histórico no Baja' });
	const change = page.getByRole('button', { name: 'Mudar o histórico' });
	await expect(change).toBeFocused();
	await expect(inShort).toContainText('Regional Inventado 2014');
	await expect(page.getByRole('button', { name: 'Adicionar ao histórico' })).toHaveCount(0);

	// Opened by them, it stays open until they say that they are done.
	await change.click();
	await add('Nacional Inventado', '2016');
	await expect(page.getByRole('heading', { name: 'Nacional Inventado 2016' })).toBeVisible();
	await page.getByRole('button', { name: 'Pronto' }).click();
	await expect(inShort).toContainText('2 eventos:');

	await page.reload();
	await expect(inShort).toContainText('Nacional Inventado 2016');
	await expect(page.getByText('Perguntamos uma vez só')).toHaveCount(0);
});

test('names to choose from while typing, and words about a team only for "Sim"', async ({ page }, info) => {
	// Nothing is saved here: other tests read the same profile.
	await openAs(page, accountOf('formada', info), '/perfil');
	const education = cardOf(page, 'Formação');
	await education.getByRole('button', { name: 'Editar' }).click();
	const course = education.getByLabel('Nome do curso');
	const year = education.getByLabel('Ano em que concluiu');
	const before = await year.boundingBox();
	await course.pressSequentially('automacao'); // without the accents
	const names = page.getByRole('listbox', { name: 'Sugestões' });
	await expect(names.getByRole('option')).toHaveText(['Engenharia de Controle e Automação']);
	expect(await year.boundingBox()).toEqual(before); // the list lies over the page
	await names.getByRole('option').click();
	await expect(course).toHaveValue('Engenharia de Controle e Automação');
	await expect(names).toHaveCount(0);
	await education.getByLabel('Escola ou universidade').fill('');
	await education.getByRole('button', { name: 'Salvar' }).click();
	await expect(education.getByLabel('Escola ou universidade')).toHaveAttribute('aria-invalid', 'true');
	await education.getByRole('button', { name: 'Cancelar' }).click();

	const teams = cardOf(page, 'Vínculo com equipes');
	await expect(teams).toContainText('Não');
	await teams.getByRole('button', { name: 'Editar' }).click();
	await expect(teamAnswer(page, 'Não')).toBeChecked();
	await expect(page.getByLabel(TEAM_TEXT)).toHaveCount(0);
	await answerTeams(page, 'Sim');
	await expect(page.getByLabel(TEAM_TEXT)).toHaveValue('');
	await teams.getByRole('button', { name: 'Salvar' }).click();
	await expect(page.getByLabel(TEAM_TEXT)).toHaveAttribute('aria-invalid', 'true');
});

test('the rules for volunteers: a tick for each version, and nothing where the program has none', async ({ page }, info) => {
	// Frida agreed when she registered: now there is only the link, which the program's JSON file has.
	await openAs(page, accountOf('formada', info), SIGNUP);
	const agreed = page.getByText('Você já concordou com as regras para voluntários.');
	const link = page.locator('a[href="https://exemplo.invalid/regras"]');
	await expect(agreed).toBeVisible();
	await expect(link).toHaveAttribute('target', '_blank');
	await expect(page.getByLabel(RULES_TICK)).toHaveCount(0);

	// The rules change from here on: the API's answer is changed on its way to the page.
	let change: Record<string, unknown> | null = null;
	await page.route('**/api/app/volunteer/signup?*', async (route) => {
		if (route.request().method() !== 'GET') return route.fallback();
		const screen = await (await route.fetch()).json();
		await route.fulfill({ json: { ...screen, rules: change === null ? null : { ...screen.rules, ...change } } });
	});
	await page.reload();
	await expect(page.getByRole('button', { name: 'Enviar minha inscrição' })).toBeVisible();
	await expect(link).toHaveCount(0);

	change = { id: 999999, version: '2', is_accepted: false, have_changed: true };
	await page.reload();
	await expect(page.getByText('As regras mudaram desde que você concordou com elas.')).toBeVisible();
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();
	await expect(page.getByText('Leia as regras e marque que você leu e concorda.')).toBeVisible();
	await agreeWithRules(page);
	await expect(page.getByText('Leia as regras e marque que você leu e concorda.')).toHaveCount(0);
});

test('two events on the same days: which one, and how to leave it', async ({ page }, info) => {
	// HR let Dino into both. Even so, nobody is in two places at once.
	await openAs(page, accountOf('doiseventos', info), COMISSARIOS_SIGNUP);
	await fillSignup(page);
	await page.getByLabel('Continua igual').check();
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();
	const dialog = page.getByRole('dialog', { name: 'A inscrição não foi enviada' });
	await expect(dialog).toContainText(`Você já tem inscrição em "${EVENT_NAME}"`);
	await dialog.getByRole('button', { name: 'Ver minhas inscrições' }).click();
	await expect(page.getByRole('heading', { name: 'Minhas inscrições' })).toBeVisible();
	await expect(page.getByRole('heading', { name: EVENT_NAME })).toBeVisible();
	// What he typed there is still there.
	await page.goto(COMISSARIOS_SIGNUP);
	await expect(page.getByLabel('Competição')).toBeChecked();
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

test('what is missing is said beside each question, and the page goes to the first', async ({ page }, info) => {
	await openAs(page, accountOf('inscreve', info), SIGNUP);
	await page.getByLabel('Competição').check();
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();

	// All of it at once.
	await expect(page.getByText('Adicione um evento, ou marque "Nunca participei".')).toBeVisible();
	const when = page.getByRole('group', { name: 'Quando você pode trabalhar?' });
	await expect(when.getByText('Responda esta pergunta.')).toBeVisible();
	await expect(page.getByText('Diga se continua igual.')).toBeVisible();
	await expect(page.getByText('É preciso aceitar para continuar.')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Adicionar ao histórico' })).toBeFocused();

	await neverTookPart(page);
	await when.getByRole('button', { name: 'Posso todos os dias, o dia todo' }).click();
	await expect(when.getByText('Responda esta pergunta.')).toHaveCount(0);
	const seats = page.getByLabel('Quantas pessoas cabem no seu carro?');
	await seats.fill('quatro');
	await page.getByLabel('Mudou').check();
	await expect(page.getByText('Escreva só o número.')).toBeVisible(); // said on leaving the field
	await seats.fill('4');
	await answerTeams(page, 'Sim');
	await page.getByLabel(TEAM_TEXT).fill('Agora oriento a Equipe Inventada.');
	await page.getByLabel('Li e concordo', { exact: true }).check();
	await sendSignup(page);

	// He changes an answer while it is open...
	await page.getByRole('link', { name: 'Mudar minhas respostas' }).click();
	await expect(page.getByText('Agora oriento a Equipe Inventada.')).toBeVisible();
	// The history was asked already: one line, and a way to change it.
	await expect(page.getByText('Perguntamos uma vez só')).toHaveCount(0);
	await expect(page.getByText('Você disse que nunca participou')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Mudar o histórico' })).toBeVisible();
	await page.getByLabel('Relatórios').check();
	await draftSaved(page);
	await page.goto(SIGNUP);
	await expect(page.getByText('Há mudanças que você não enviou')).toBeVisible();
	await page.getByRole('link', { name: 'Mudar minhas respostas' }).click();
	await expect(page.getByLabel('Relatórios')).toBeChecked();
	await page.getByLabel('Continua igual').check();
	await page.getByLabel('Li e concordo', { exact: true }).check(); // agreeing is asked every time
	await sendSignup(page);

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
	await answerTeams(page, 'Não');
	await expect(page.getByText('Falta o DDD')).toBeVisible();
	await expect(phone).toHaveAccessibleDescription(/Falta o DDD/);

	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(phone).toBeFocused();
	await expect(page.getByText('Conte pelo menos um curso.')).toBeVisible();
	await expect(page.getByText('Envie uma foto sua.')).toBeVisible();
	await expect(page.getByText('Leia as regras e marque que você leu e concorda.')).toBeVisible();
	await agreeWithRules(page);
	await phone.fill('11 91234-5678');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await sendPhoto(page);
	await addCourse(page);
	await expect(teamAnswer(page, 'Não')).toBeChecked();

	// Going away without sending: the page asks first, and staying loses nothing.
	page.once('dialog', (dialog) => dialog.dismiss());
	await page.locator('main').getByRole('link').first().or(page.getByRole('link', { name: 'Início' })).first().click();
	await expect(teamAnswer(page, 'Não')).toBeChecked();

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
	await sendPhoto(page);
	await addCourse(page);
	await answerTeams(page, 'Não');
	await agreeWithRules(page);

	// Meanwhile, on the profile, in another window.
	const other = await page.context().newPage();
	await slowAnswers(other);
	await other.goto('/perfil');
	await cardOf(other, 'Contato').getByRole('button', { name: 'Adicionar Contato' }).click();
	await other.getByLabel('Celular, com DDD').fill('11 95555-0002');
	await cardOf(other, 'Contato').getByRole('button', { name: 'Salvar' }).click();
	await expect(cardOf(other, 'Contato')).toContainText('Salvo');

	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	const dialog = page.getByRole('dialog', { name: 'Isto mudou em outro aparelho' });
	await expect(dialog).toContainText('(11) 95555-0002');
	await dialog.getByRole('button', { name: 'Ficar com o que está salvo' }).click();
	await expect(page.getByLabel('Celular, com DDD')).toHaveValue('(11) 95555-0002');
	await expect(teamAnswer(page, 'Não')).toBeChecked();
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
});

test('the session ends halfway: nothing typed is lost, and it can be sent after the login', async ({ page, context }, info) => {
	const username = accountOf('sessao', info);
	await openAs(page, username, '/voluntarios/cadastro');
	await page.getByLabel('Celular, com DDD').fill('11 97777-0001');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await sendPhoto(page);
	await addCourse(page);
	await answerTeams(page, 'Não');
	await agreeWithRules(page);
	await context.clearCookies();
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();

	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Sua sessão terminou');
	const [second] = await Promise.all([context.waitForEvent('page'), dialog.getByRole('link', { name: 'Entrar de novo' }).click()]);
	await fillLogin(second, username);
	await expect(second.getByRole('heading', { name: `Pronto, ${username}` })).toBeVisible();

	await expect(dialog).toBeHidden();
	// Nothing goes by itself: they look at it again and press the button.
	await expect(teamAnswer(page, 'Não')).toBeChecked();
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
	await expect(teamAnswer(page, 'Não')).toBeChecked();
	await expect(page.getByLabel('Ano em que concluiu')).toHaveValue('2020');
	await page.getByLabel('Ano em que concluiu').fill('2018');
	// She registered before photos were asked for.
	await sendPhoto(page);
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
	// Célia is selected inside for both parts. Only the reports are published,
	// so there she gives up a place. In the other she only leaves, like anybody.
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
	for (const [name, leave] of [['Competição', 'Desistir'], ['Relatórios', 'Não vou poder ir']]) {
		await part(name).getByRole('button', { name: leave }).click();
		await expect(dialog).toContainText('As inscrições estão encerradas');
		await dialog.getByRole('button', { name: leave }).click();
		// Left: it cannot be left again. (After both, the page has no list any more.)
		await expect(part(name).getByRole('button')).toHaveCount(0);
		await expect(dialog).toHaveCount(0);
	}
	await page.goto('/voluntarios');
	await expect(card).toContainText('esisti');
	await expect(card).not.toContainText('Selecionado');
});

test('somebody who got a place confirms it, and later cannot go', async ({ page }, info) => {
	// Vanda comes from the e-mail of the result, which opens /voluntarios.
	await openAs(page, accountOf('confirma', info));
	await page.getByRole('link', { name: 'Confirmar minha vaga: Regional de Teste' }).click();
	await expect(page).toHaveURL(new RegExp(CLOSED_EVENT));
	const reports = page.getByRole('listitem').filter({ hasText: 'Relatórios' });
	await expect(reports).toContainText(/Você tem uma vaga\. Confirme até \d\d\/\d\d às 23:59\./);
	// The result of the other part is not out: there is nothing to confirm there.
	const other = page.getByRole('listitem').filter({ hasText: 'Competição' });
	await expect(other).toContainText('Inscrito');
	await expect(other.getByRole('button', { name: /Confirmar/ })).toHaveCount(0);

	// With the keyboard: the focus must not be lost when the button goes away.
	await reports.getByRole('button', { name: 'Confirmar que vou' }).focus();
	await page.keyboard.press('Enter');
	await expect(reports).toContainText('Você confirmou a sua participação.');
	await expect(reports).toBeFocused();
	await expect(reports.getByRole('button', { name: /Confirmar/ })).toHaveCount(0);
	// Confirmed, the first page asks for something else.
	await page.goto('/voluntarios');
	const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Regional de Teste' }) });
	await expect(card).toContainText('Confirmado');
	await expect(page.getByRole('link', { name: /Confirmar minha vaga/ })).toHaveCount(0);

	await card.getByRole('link', { name: 'Ver minha inscrição ou desistir' }).click();
	await reports.getByRole('button', { name: 'Não vou poder ir' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('A sua vaga fica livre para outra pessoa.');
	await dialog.getByRole('button', { name: 'Não vou poder ir' }).click();
	await expect(reports).toContainText('Desistiu');
	await expect(reports.getByRole('button')).toHaveCount(0);
});

test('confirming fails: the page says so, and it can be tried again', async ({ page }, info) => {
	await openAs(page, accountOf('confirma2', info), `/voluntarios/inscricao?evento=${CLOSED_EVENT}`);
	await page.route('**/signup/confirm*', (route) => route.abort());
	const reports = page.getByRole('listitem').filter({ hasText: 'Relatórios' });
	const confirm = reports.getByRole('button', { name: 'Confirmar que vou' });
	await confirm.click();
	await expect(reports.getByRole('alert')).not.toBeEmpty();
	await page.unroute('**/signup/confirm*');
	await confirm.click();
	await expect(reports).toContainText('Você confirmou a sua participação.');
});

test('kept out by a rule: only the sentence HR wrote for it', async ({ page }, info) => {
	await openAs(page, accountOf('regra', info));
	const part = page.getByRole('listitem').filter({ hasText: 'Oficinas' });
	await expect(part).toContainText('Não elegível');
	await expect(part.getByRole('paragraph')).toHaveText('Quem se formou há menos de 3 anos não participa desta parte.');
});
