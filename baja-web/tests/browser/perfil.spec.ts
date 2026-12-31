/*
 * "Meu perfil", in a real browser against the real forum, API and database.
 *
 * Everybody with an account has one, volunteer or not. Every test has its own
 * made-up person (volunteers.ts). All of them also fail when something on the
 * page moves by itself (fixtures.ts), with answers as slow as on a bad
 * connection.
 */
import { expect, fillLogin, test } from './fixtures';
import { accountOf, cardOf, expectPhoto, linksOf, openAs, picture, sendPhoto, slowAnswers } from './volunteers';

test.beforeEach(({ page }) => slowAnswers(page));

test('somebody who is not a volunteer is asked nothing about volunteering', async ({ page }, info) => {
	await openAs(page, accountOf('visita', info));
	await page.goto('/perfil');
	await expect(page.getByRole('heading', { level: 1, name: 'Vito de Teste' })).toBeVisible();
	await expect(page.locator('main').getByRole('heading', { level: 2 })).toHaveText(['Contato', 'Identificação']);
	await cardOf(page, 'Identificação').getByRole('button', { name: 'Editar' }).click();
	await expect(page.getByLabel('Como prefere ser chamado')).toBeVisible();
	await expect(page.getByLabel('CPF', { exact: true })).toHaveCount(0);
	await expect(page.locator('main')).not.toContainText(/voluntári|equipe|CPF/i);
});

test('an account nobody knows says who it is, right there', async ({ page }, info) => {
	await openAs(page, accountOf('perfilnovo', info), '/perfil');
	await page.getByRole('button', { name: 'É minha primeira vez' }).click();
	await page.getByLabel('Seu nome completo').fill('Pia de Teste');
	await page.getByRole('button', { name: 'Continuar' }).click();
	await expect(page.getByRole('heading', { level: 1, name: 'Pia de Teste' })).toBeVisible();
	await expect(page).toHaveURL(/\/perfil$/);
});

test('before registration opens, the profile says so and asks nothing', async ({ page }, info) => {
	// As the server answers while HR prepares the program (ArrivalTest.php).
	// Changed on its way, because the other tests need the program ready.
	await page.route('**/api/app/profile', (route) =>
		route.fulfill({ status: 409, json: { success: false, error: 'O cadastro de voluntários ainda não abriu. Volte em breve.', code: 'registration_closed' } })
	);
	await openAs(page, accountOf('cedo', info), '/perfil');
	await expect(page.getByText('O cadastro de voluntários ainda não abriu')).toBeVisible();
	await expect(page.locator('main').getByRole('button')).toHaveCount(0);
	await expect(page.locator('main').getByRole('textbox')).toHaveCount(0);
});

test('the name in the bar and the old address lead there', async ({ page }, info) => {
	const username = accountOf('dados', info);
	// Not openAs(): it waits for the address asked for, and this one is left at once.
	await page.goto('/entrar?para=%2Fmeus-dados');
	await fillLogin(page, username);
	await expect(page).toHaveURL(/\/perfil$/);
	await page.goto('/');
	await page.locator('.account').getByRole('link', { name: new RegExp(username) }).click();
	await expect(page).toHaveURL(/\/perfil$/);
	await expect(page.getByRole('heading', { level: 1, name: 'Nina de Teste' })).toBeVisible();
});

test('one card at a time: what is open in another is not touched', async ({ page }, info) => {
	await openAs(page, accountOf('perfil', info), '/perfil');
	const [contact, identity, work] = [cardOf(page, 'Contato'), cardOf(page, 'Identificação'), cardOf(page, 'Trabalho')];
	await identity.getByRole('button', { name: 'Editar' }).click();
	await identity.getByLabel('Como prefere ser chamado').fill('Pê');

	await contact.getByRole('button', { name: 'Editar' }).click();
	await contact.getByLabel('Celular, com DDD').fill('21 3333-4444');
	await contact.getByRole('button', { name: 'Salvar' }).click();
	await expect(contact.getByText('Este parece ser um telefone fixo.')).toBeVisible();
	await contact.getByLabel('Celular, com DDD').fill('021 98888-7777');
	await contact.getByRole('button', { name: 'Salvar' }).click();
	await expect(contact).toContainText('Salvo');
	await expect(contact).toContainText('(21) 98888-7777');

	// Still open, still typed. "Cancelar" forgets it.
	await expect(identity.getByLabel('Como prefere ser chamado')).toHaveValue('Pê');
	await identity.getByRole('button', { name: 'Cancelar' }).click();
	await expect(identity).toContainText('Não informado');

	// An empty card says what it is good for.
	await expect(work).toContainText('as áreas em que tem experiência');
	await work.getByRole('button', { name: 'Adicionar' }).click();
	await work.getByLabel('Cidade').fill('Cidade Exemplo');
	// An area that is not in the list. What looks like HTML is only text.
	await expect(work.getByLabel('Outras áreas')).toHaveAccessibleDescription(/Separe por vírgulas/);
	await work.getByLabel('Outras áreas').fill('<b>Solda</b>, robótica');
	await work.getByRole('button', { name: 'Salvar' }).click();
	await expect(work).toContainText('Cidade Exemplo');
	await expect(work).toContainText('<b>Solda</b>, robótica');
	await page.reload();
	await expect(work).toContainText('Cidade Exemplo');
	await expect(contact).toContainText('(21) 98888-7777');
});

test('the same card on two devices: both versions are shown, and the person chooses', async ({ page }, info) => {
	await openAs(page, accountOf('perfildois', info), '/perfil');
	const other = await page.context().newPage();
	await other.goto('/perfil');
	for (const [window, name] of [[page, 'No celular'], [other, 'No computador']] as const) {
		await cardOf(window, 'Identificação').getByRole('button', { name: 'Editar' }).click();
		await window.getByLabel('Como prefere ser chamado').fill(name);
	}
	await cardOf(other, 'Identificação').getByRole('button', { name: 'Salvar' }).click();
	await expect(cardOf(other, 'Identificação')).toContainText('Salvo');

	const card = cardOf(page, 'Identificação');
	await card.getByRole('button', { name: 'Salvar' }).click();
	const dialog = page.getByRole('dialog', { name: 'Isto mudou em outro aparelho' });
	await expect(dialog).toContainText('No computador');
	// Closing it decides nothing, and loses nothing.
	await dialog.getByRole('button', { name: 'Cancelar' }).click();
	await expect(page.getByLabel('Como prefere ser chamado')).toHaveValue('No celular');
	await card.getByRole('button', { name: 'Salvar' }).click();
	await dialog.getByRole('button', { name: 'Salvar o que escrevi aqui' }).click();
	await expect(card).toContainText('Salvo');
	await expect(card).toContainText('No celular');
});

test('a phone that was never right: shown, explained, and in nobody\'s way', async ({ page }, info) => {
	await openAs(page, accountOf('fonerrado', info), '/perfil');
	const contact = cardOf(page, 'Contato');
	await expect(contact).toContainText('9111-11');
	await expect(contact).toContainText('Faltam números no telefone.');
	// Another card can be saved all the same.
	await cardOf(page, 'Identificação').getByRole('button', { name: 'Editar' }).click();
	await page.getByLabel('Como prefere ser chamado').fill('Fô');
	await cardOf(page, 'Identificação').getByRole('button', { name: 'Salvar' }).click();
	await expect(cardOf(page, 'Identificação')).toContainText('Salvo');

	await contact.getByRole('button', { name: 'Editar' }).click();
	await expect(page.getByLabel('Celular, com DDD')).toHaveValue('9111-11');
	await expect(contact).toContainText('Faltam números no telefone.');
	await page.getByLabel('Celular, com DDD').fill('11 91111-1111');
	await contact.getByRole('button', { name: 'Salvar' }).click();
	await expect(contact).toContainText('(11) 91111-1111');
	await expect(contact).not.toContainText('Faltam números');
});

test('a phone gets its marks while it is typed, and may be of another country', async ({ page }, info) => {
	// The countries and their ways of writing are a big file, for the pages
	// with a phone to fill in and for no other. Its own words tell which it is.
	const withPhones: string[] = [];
	page.on('response', async (response) => {
		if (response.request().resourceType() === 'script' && (await response.text().catch(() => '')).includes('country_calling_codes')) withPhones.push(response.url());
	});
	await openAs(page, accountOf('telefone', info), '/perfil');
	const contact = cardOf(page, 'Contato');
	await expect(contact.getByRole('button', { name: 'Adicionar Contato' })).toBeVisible();
	await page.waitForLoadState('networkidle');
	expect(withPhones).toEqual([]);

	await contact.getByRole('button', { name: 'Adicionar Contato' }).click();
	const country = contact.getByLabel('País do celular');
	const phone = contact.getByRole('textbox');
	await expect(country.getByRole('option')).not.toHaveCount(1); // the list has come
	await expect.poll(() => withPhones.length).toBe(1);
	await expect(country.getByRole('option').first()).toHaveText('Brasil (+55)');
	await expect(country).toHaveValue('BR');

	await phone.pressSequentially('1198888');
	await expect(phone).toHaveValue('(11) 98888');
	for (let key = 0; key < 7; key++) await phone.press('Backspace');
	await expect(phone).toHaveValue('');
	// A digit forgotten in the middle: the place where they type does not go to the end.
	await phone.pressSequentially('1198887777');
	await phone.press('Home');
	for (let key = 0; key < 6; key++) await phone.press('ArrowRight');
	await phone.pressSequentially('88');
	await expect(phone).toHaveValue(/^\(11\) 988/);
	await phone.press('Backspace');
	await phone.blur();
	await expect(phone).toHaveValue('(11) 98888-7777');

	await phone.fill('');
	await country.selectOption('Portugal (+351)');
	await phone.pressSequentially('912345678');
	await expect(phone).toHaveValue('912 345 678');
	await contact.getByRole('button', { name: 'Salvar' }).click();
	await expect(contact).toContainText('Salvo');
	await expect(contact).toContainText('+351912345678');

	await contact.getByRole('button', { name: 'Editar' }).click();
	await expect(country).toHaveValue('PT');
	await expect(phone).toHaveValue('912 345 678');
	// Pasted whole, the number says which country it is.
	await phone.fill('+55 (11) 97777-6666');
	await expect(country).toHaveValue('BR');
	await expect(phone).toHaveValue('(11) 97777-6666');
});

test('courses from an old spreadsheet: one touch says that they are still right', async ({ page }, info) => {
	await openAs(page, accountOf('fonerrado', info), '/perfil');
	const education = cardOf(page, 'Formação');
	await expect(education).toContainText('continua igual');
	await education.getByRole('button', { name: 'Continua igual' }).click();
	await expect(education).toContainText('Salvo');
	await expect(education.getByRole('button', { name: 'Continua igual' })).toHaveCount(0);
});

test('the history: adding, correcting and removing their own, and pointing out a mistake in ours', async ({ page }, info) => {
	await openAs(page, accountOf('perfil', info), '/perfil');
	const history = cardOf(page, 'Histórico no Baja');
	const ours = history.locator('.event').filter({ hasText: 'Nacional de Antes' });
	await expect(ours).toContainText('Nos nossos registros');
	await expect(ours.getByRole('button', { name: 'Remover' })).toHaveCount(0);

	await history.getByRole('button', { name: 'Adicionar' }).click();
	// The form opens complete: a list that arrives later would push "Salvar" away.
	await expect(history.getByLabel('Evento', { exact: true })).toBeVisible();
	expect(await history.getByText('Carregando…').count()).toBe(0);
	await history.getByLabel('Evento', { exact: true }).selectOption('Outro evento');
	await history.getByLabel('Nome do evento').fill('Regional Inventado');
	await history.getByLabel('Ano').fill('2999');
	await history.getByRole('button', { name: 'Salvar' }).click();
	await expect(history.getByLabel('Ano')).toHaveAttribute('aria-invalid', 'true');
	await expect(history.getByText('Marque pelo menos uma atividade.')).toBeVisible();
	await history.getByLabel('Ano').fill('2014');
	// The event once, and two things done there ticked at once.
	const did = history.getByRole('group', { name: 'Marque tudo o que você fez neste evento' });
	await did.getByLabel('Projeto', { exact: true }).check();
	await did.getByLabel('Final', { exact: true }).check();
	// "Outra atividade" says nothing by itself: it asks which, right under it.
	await did.getByLabel('Outra atividade', { exact: true }).check();
	await history.getByRole('button', { name: 'Salvar' }).click();
	await expect(history.getByText('Escreva qual foi a atividade.')).toBeVisible();
	await did.getByLabel('Qual?').fill('Montagem das tendas');
	await history.getByRole('button', { name: 'Salvar' }).scrollIntoViewIfNeeded();
	const tall = (await history.boundingBox())!;
	await history.getByRole('button', { name: 'Salvar' }).click();
	const event = history.locator('.event').filter({ hasText: 'Regional Inventado 2014' });
	await expect(event).toHaveCount(1);
	await expect(event.getByRole('listitem')).toHaveCount(3);
	await expect(event).toContainText('Outra atividade: Montagem das tendas');
	// The long form leaves no empty room, and what is below it stays where it was on the screen.
	const short = (await history.boundingBox())!;
	expect(short.height).toBeLessThan(tall.height);
	expect(Math.abs(short.y + short.height - (tall.y + tall.height))).toBeLessThan(2);
	const own = event.getByRole('listitem').filter({ hasText: 'Projeto' });
	await expect(own).toContainText('Você informou');

	await own.getByRole('button', { name: 'Corrigir' }).click();
	await expect(history.getByLabel('Nome do evento')).toHaveValue('Regional Inventado');
	await history.getByLabel('Ano').fill('2013');
	await history.getByRole('button', { name: 'Salvar' }).click();
	// Only what was corrected goes to the other year.
	const corrected = history.locator('.event').filter({ hasText: 'Regional Inventado 2013' });
	await expect(corrected.getByRole('listitem')).toHaveCount(1);
	await expect(event.getByRole('listitem')).toHaveText([/^Final/, /^Outra atividade: Montagem das tendas/]);
	await corrected.getByRole('button', { name: 'Remover' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Remover' }).click();
	await expect(corrected).toHaveCount(0);

	await ours.getByRole('button', { name: 'Está errado' }).click();
	await page.getByRole('dialog').getByRole('textbox').fill('Fui em outra atividade.');
	await page.getByRole('dialog').getByRole('button', { name: 'Enviar' }).click();
	await expect(ours).toContainText('Você avisou que há um erro.');
});

test('stopping the invitations and deleting the diet', async ({ page }, info) => {
	await openAs(page, accountOf('dados', info), '/perfil');
	const preferences = cardOf(page, 'Preferências');
	await expect(preferences).toContainText('Vegana');
	await preferences.getByRole('button', { name: 'Apagar' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Apagar' }).click();
	await expect(preferences).not.toContainText('Vegana');

	await preferences.getByRole('button', { name: 'Editar' }).click();
	await preferences.getByLabel('Não quero').check();
	await preferences.getByRole('button', { name: 'Salvar' }).click();
	await expect(preferences).toContainText('Não quero receber');
	await page.reload();
	await expect(preferences).toContainText('Não quero receber');
	await expect(preferences).not.toContainText('Vegana');
});

test('another e-mail address: added, waiting for its link, and taken back', async ({ page }, info) => {
	await openAs(page, accountOf('emailnovo', info), '/perfil');
	const contact = cardOf(page, 'Contato');
	await contact.getByRole('button', { name: 'Adicionar outro e-mail' }).click();
	const field = contact.getByLabel('Outro e-mail');
	await field.fill('ester.exemplo.invalid');
	await contact.getByRole('button', { name: 'Enviar o link' }).click();
	await expect(contact.getByText('Falta o @ no e-mail.')).toBeVisible();
	// A usual slip of the fingers. It is offered, and never applied by itself.
	await field.fill('ester@gmial.com');
	await field.press('Tab');
	await expect(contact.getByRole('button', { name: 'ester@gmail.com' })).toBeVisible();

	const address = `ester-${info.project.name}@exemplo.invalid`;
	await field.fill(address);
	await field.press('Enter');
	const line = contact.getByRole('listitem').filter({ hasText: address });
	await expect(line).toContainText('Falta abrir o link');
	await expect(contact).toContainText(`Enviamos um link para ${address}`);
	await expect(contact.getByRole('button', { name: 'Adicionar outro e-mail' })).toBeFocused();

	await line.getByRole('button', { name: 'Remover' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Remover' }).click();
	await expect(line).toHaveCount(0);
	await page.reload();
	await expect(contact).toBeVisible();
	await expect(contact).not.toContainText(address);
});

test('the link in the e-mail confirms the address, after logging in', async ({ page }, info) => {
	const secret = linksOf(info).emaillink;
	const asked: string[] = [];
	page.on('request', (request) => asked.push(request.url().split('#')[0]));
	await page.goto(`/perfil/email#${secret}`);
	await expect(page.getByRole('heading', { name: 'Falta entrar na sua conta' })).toBeVisible();
	await expect(page).toHaveURL(/\/perfil\/email$/);
	await page.locator('main').getByRole('link', { name: 'Entrar' }).click();
	await fillLogin(page, accountOf('emaillink', info));
	await expect(page.getByRole('heading', { name: 'E-mail confirmado' })).toBeVisible();
	await page.getByRole('link', { name: 'Ir para o meu perfil' }).click();
	const line = cardOf(page, 'Contato').getByRole('listitem').filter({ hasText: 'emaillink-' });
	await expect(line).toBeVisible();
	await expect(line).not.toContainText('Falta abrir o link');
	expect(asked.filter((url) => url.includes(secret))).toEqual([]);
});

test('that link, opened with another account, changes nothing and says why', async ({ page }, info) => {
	await openAs(page, accountOf('visita', info), '/perfil');
	await expect(cardOf(page, 'Contato')).toBeVisible();
	await page.goto(`/perfil/email#${linksOf(info).emailoutra}`);
	await expect(page.getByRole('alert')).toContainText('outra conta do fórum');
	await expect(page.locator('main')).toContainText(accountOf('visita', info));
	await expect(page.getByRole('link', { name: 'Usar outra conta' })).toBeVisible();
	await page.getByRole('link', { name: 'Ir para o meu perfil' }).click();
	await expect(cardOf(page, 'Contato')).toBeVisible();
	await expect(cardOf(page, 'Contato')).not.toContainText('emailoutra-');
});

test('the photo: one that is no good is refused, and a good one can be changed and deleted', async ({ page }, info) => {
	await openAs(page, accountOf('fotoperfil', info), '/perfil');
	const card = cardOf(page, 'Foto');
	await expect(card).toContainText('Use uma foto nítida do seu rosto');
	const field = card.getByLabel('Escolher foto');
	await field.setInputFiles({ name: 'foto.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('not a picture') });
	await expect(card).toContainText('Não conseguimos abrir este arquivo.');
	await field.setInputFiles(picture(200, 900));
	await expect(card).toContainText('Esta foto é pequena demais.');

	// "Cancelar" sends nothing.
	await field.setInputFiles(picture());
	const cut = page.getByRole('dialog', { name: 'Ajuste a sua foto' });
	await cut.getByRole('button', { name: 'Cancelar' }).click();
	await expect(cut).toHaveCount(0);
	await expect(card).toContainText('Sem foto');

	await sendPhoto(page);
	const first = await page.getByRole('img', { name: 'A sua foto' }).getAttribute('src');
	await sendPhoto(page);
	await expect(page.getByRole('img', { name: 'A sua foto' })).not.toHaveAttribute('src', first!);
	expect((await page.request.get(first!)).status(), 'the old one is nowhere').toBe(404);
	await page.reload();
	await expectPhoto(page, 'A sua foto');

	await card.getByRole('button', { name: 'Apagar a foto' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Apagar', exact: true }).click();
	await expect(card).toContainText('Sem foto');
	await expect(card.getByLabel('Escolher foto')).toBeFocused();
});
