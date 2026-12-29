/*
 * HR sets up an event on screen, without a file, in a real browser against the
 * real API and database.
 *
 * WHO IS WHO (seed-volunteers.php). "gerente" prepares; "rh" also opens,
 * closes and changes what is already open.
 *
 * WHERE. Each device has an event of its own (seed-setup.php): "Preparo de
 * celular 2026", with two sign-ups, for graduates and for students, where two
 * people signed up; and two in draft, "Abertura de celular 2026" and "Montagem
 * de celular 2099". The first test copies the one of 2026, so the others only
 * look at it, and save nothing there.
 */
import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, slowAnswers } from './volunteers';

const eventPicker = (page: Page) => page.getByRole('combobox', { name: 'Evento', exact: true });

/** The section of the page about one of the sign-ups. */
const signUp = (page: Page, name: string) => page.getByRole('region', { name, exact: true });

/** Opens "Preparar" on one event. */
async function openEvent(page: Page, who: string, event: string) {
	await openAs(page, who, '/gestao/voluntarios/preparar?prog=BAJA');
	await eventPicker(page).selectOption({ label: event });
	await expect(signUp(page, `${event}, graduados`)).toBeVisible();
}

test.beforeEach(({ page }) => slowAnswers(page));

test('a new event from the one before, without a file', async ({ page }, info) => {
	const device = info.project.name;
	await openAs(page, accountOf('gerente', info), '/gestao/voluntarios?prog=BAJA');
	await page.getByRole('link', { name: 'Preparar', exact: true }).click();
	await eventPicker(page).selectOption({ label: `Preparo de ${device} 2026` });
	// Both sign-ups of the event are together.
	await expect(page.getByRole('heading', { level: 2 })).toHaveText([`Preparo de ${device} 2026, graduados`, `Preparo de ${device} 2026, comissários`]);

	await page.getByRole('link', { name: 'Novo evento a partir deste' }).click();
	const first = page.getByLabel('Primeiro dia da competição');
	const before = await first.inputValue();
	// Everything is filled in already. HR moves the competition by a week, and the deadlines follow.
	const deadline = page.getByLabel('Prazo: Confirmar presença').first();
	const was = await deadline.inputValue();
	const week = (day: string) => new Date(Date.parse(`${day}T12:00:00Z`) + 7 * 86_400_000).toISOString().slice(0, 10);
	await first.fill(week(before));
	await expect(deadline).toHaveValue(week(was));

	await page.getByLabel('Nome do evento novo').fill(`Copiado de ${device} 2099`);
	await expect(page.getByText('3 linhas, 6 lugares')).toBeVisible();
	await expect(page.getByText('Nada sobre pessoas vem:')).toBeVisible();

	// A mistake is said before anything is sent, and nothing that was typed is lost.
	const last = page.getByLabel('Último dia').first();
	const right = await last.inputValue();
	await last.fill('2020-01-01');
	await page.getByRole('button', { name: 'Criar em rascunho' }).click();
	await expect(page.getByRole('alert')).toContainText('o último dia é antes do primeiro');
	await last.fill(right);
	await page.getByRole('button', { name: 'Criar em rascunho' }).click();

	await expect(page.getByRole('heading', { level: 1, name: 'Preparar' })).toBeVisible();
	await expect(eventPicker(page).locator('option:checked')).toHaveText(`Copiado de ${device} 2099`);
	await expect(page.getByText('Em preparação. Ninguém vê ainda')).toHaveCount(2);

	// The other pages still open on an event that is real.
	await page.getByRole('link', { name: 'Prazos e convites' }).click();
	await expect(eventPicker(page).locator('option:checked')).not.toContainText('Copiado');
});

test('opening before the date says when it opens, and closing says who is left out', async ({ page }, info) => {
	const event = `Abertura de ${info.project.name} 2026`;
	await openEvent(page, accountOf('rh', info), event);
	const graduates = signUp(page, `${event}, graduados`);
	await graduates.getByRole('button', { name: 'Abrir as inscrições' }).click();
	const dialog = page.getByRole('dialog');
	// Its date is weeks away. Without this, HR would think that people can sign up already.
	await expect(dialog).toContainText(/Abrem sozinhas em .* às .* Até lá ninguém consegue se inscrever/);
	await dialog.getByRole('button', { name: 'Abrir' }).click();
	await expect(dialog).toContainText('Pronto. As inscrições foram abertas.');
	await dialog.getByRole('button', { name: 'Pronto' }).click();

	// Only this one: the other sign-up is still being prepared.
	await expect(graduates).not.toContainText('Em preparação');
	await expect(signUp(page, `${event}, comissários`)).toContainText('Em preparação. Ninguém vê ainda');

	await graduates.getByRole('button', { name: 'Encerrar as inscrições agora' }).click();
	await expect(dialog).toContainText('Ninguém está no meio de uma inscrição.');
	await dialog.getByRole('button', { name: 'Encerrar' }).click();
	await dialog.getByRole('button', { name: 'Pronto' }).click();
	// Closed too early? It opens again.
	await expect(graduates.getByRole('button', { name: 'Abrir as inscrições de novo' })).toBeVisible();
});

test('a day with demand on it is not taken away, and nothing typed is lost', async ({ page }, info) => {
	const event = `Preparo de ${info.project.name} 2026`;
	await openEvent(page, accountOf('rh', info), event);
	// These closed by their date. There is nothing left to close: the way back is another date.
	await expect(signUp(page, `${event}, graduados`)).toContainText('Para abrir de novo, mude a data em que fecham');
	await page.getByRole('navigation', { name: 'Preparar este evento' }).getByRole('link', { name: 'Datas e nomes' }).click();

	const last = page.getByRole('group', { name: `${event}, graduados` }).getByLabel('Último dia').first();
	const shorter = new Date(Date.parse(`${await last.inputValue()}T12:00:00Z`) - 86_400_000).toISOString().slice(0, 10);
	await last.click({ position: { x: 20, y: 20 } });
	await last.fill(shorter);
	await page.getByRole('button', { name: 'Ver o que isto muda' }).click();
	const dialog = page.getByRole('dialog', { name: 'Assim não dá' });
	await expect(dialog).toContainText('Competição');
	await expect(dialog.getByRole('button', { name: 'Salvar' })).toHaveCount(0);
	await dialog.getByRole('button', { name: 'Voltar e corrigir' }).click();
	await expect(last).toHaveValue(shorter);
});

test.describe('the event being put together', () => {
	// They change the same event: one after the other.
	test.describe.configure({ mode: 'default' });
	const eventOf = (device: string) => `Montagem de ${device} 2099`;

	test('new dates, and the demand goes with them', async ({ page }, info) => {
		const event = eventOf(info.project.name);
		await openEvent(page, accountOf('gerente', info), event);
		// "gerente" prepares, and does not decide: the page says who does.
		await expect(signUp(page, `${event}, graduados`)).toContainText('Só o RH de voluntários abre e encerra as inscrições.');
		await expect(page.getByRole('button', { name: 'Abrir as inscrições' })).toHaveCount(0);

		await page.getByRole('link', { name: 'Datas e nomes' }).click();
		const graduates = page.getByRole('group', { name: `${event}, graduados` });
		const [first, last] = [graduates.getByLabel('Primeiro dia').first(), graduates.getByLabel('Último dia').first()];
		const later = (day: string) => new Date(Date.parse(`${day}T12:00:00Z`) + 7 * 86_400_000).toISOString().slice(0, 10);
		const [from, to] = [later(await first.inputValue()), later(await last.inputValue())];

		// A press first, as a person does. fill() alone is no press, and the digits inside
		// the field change their width with the date: to the browser, a move by itself.
		const type = async (field: typeof first, day: string) => {
			await field.click({ position: { x: 20, y: 20 } });
			await field.fill(day);
		};

		// The first day after the last. It is said here, and nothing is sent.
		await type(first, to);
		await type(last, from);
		await page.getByRole('button', { name: 'Ver o que isto muda' }).click();
		await expect(page.getByRole('alert')).toContainText('o último dia é antes do primeiro');

		await type(first, from);
		await type(last, to);
		await page.getByRole('button', { name: 'Ver o que isto muda' }).click();
		const dialog = page.getByRole('dialog', { name: 'O que isto muda' });
		await expect(dialog).toContainText('demanda');
		await dialog.getByRole('button', { name: 'Salvar' }).click();
		await expect(dialog).toContainText('Salvo.');
		await dialog.getByRole('button', { name: 'Pronto' }).click();
		await page.reload();
		await expect(first).toHaveValue(from);
	});

	test('the item without which the selection does not run, and the activities', async ({ page }, info) => {
		const event = eventOf(info.project.name);
		await openEvent(page, accountOf('gerente', info), event);
		const students = signUp(page, `${event}, comissários`);
		const missing = students.getByRole('listitem').filter({ hasText: 'Competição: falta o item “Confirmar presença”' });
		// The line leads to where it is solved.
		await missing.getByRole('link', { name: 'Adicionar' }).click();
		await expect(page.getByRole('combobox', { name: 'Parte' }).locator('option:checked')).toHaveText('comissários: Competição');
		await page.getByRole('button', { name: 'Adicionar “Confirmar presença”' }).click();
		const dialog = page.getByRole('dialog');
		await expect(dialog.getByLabel('Nome, como a pessoa lê')).toHaveValue('Confirmar presença');
		await dialog.getByLabel('Prazo', { exact: true }).fill('2097-01-15T23:59');
		// A reminder that is not a number of days is said in the window.
		await dialog.getByLabel('Lembretes').fill('uma semana');
		await dialog.getByRole('button', { name: 'Adicionar' }).click();
		await expect(dialog.getByRole('alert')).toContainText('escreva os dias antes do prazo');
		await dialog.getByLabel('Lembretes').fill('7, 1');
		await dialog.getByRole('button', { name: 'Adicionar' }).click();
		await expect(dialog).toContainText('Adicionado.');
		await dialog.getByRole('button', { name: 'Pronto' }).click();
		await expect(page.getByRole('listitem').filter({ hasText: 'Confirmar presença' })).toContainText('15/01');
		await expect(page.getByText('Falta o item “Confirmar presença”')).toHaveCount(0);

		// Another tent for the safety inspection. Nothing is saved until the button.
		const save = page.getByRole('button', { name: 'Salvar as atividades' });
		await expect(save).toBeDisabled();
		await page.getByRole('checkbox', { name: 'Tenda 2', exact: true }).check();
		await page.getByRole('checkbox', { name: /^Avalia equipes ?: Tenda 2$/ }).check();
		await expect(page.getByText('1 mudança para salvar.')).toBeVisible();
		await save.click();
		await expect(page.getByText('Salvo.')).toBeVisible();
		await page.reload();
		await expect(page.getByRole('checkbox', { name: /^Avalia equipes ?: Tenda 2$/ })).toBeChecked();

		await page.getByRole('link', { name: 'Voltar ao evento' }).click();
		await expect(students).toBeVisible();
		await expect(missing).toHaveCount(0);

		// The event of the site, for all four parts at once. Each part had a line saying it was missing.
		const unlinked = page.getByRole('listitem').filter({ hasText: 'ainda sem o evento no site' });
		await expect(unlinked).toHaveCount(4);
		await page.getByRole('button', { name: 'Escolher o evento' }).first().click();
		await dialog.getByRole('combobox', { name: 'Evento' }).selectOption({ index: 1 });
		await dialog.getByRole('button', { name: 'Vincular' }).click();
		await expect(dialog).toContainText('Vinculado.');
		await dialog.getByRole('button', { name: 'Pronto' }).click();
		await expect(unlinked).toHaveCount(0);
		await expect(page.getByRole('button', { name: 'Trocar o evento' })).toBeVisible();
	});

	test('an e-mail of this event, seen before it is saved', async ({ page }, info) => {
		const event = eventOf(info.project.name);
		await openEvent(page, accountOf('gerente', info), event);
		await page.getByRole('link', { name: 'Textos e e-mails' }).click();
		await page.getByRole('link', { name: 'Inscrição recebida' }).click();
		const letter = page.getByRole('region', { name: 'Como chega' });
		await expect(letter).toContainText('Maria Exemplo');

		await page.getByLabel('Assunto').fill('Recebemos: {campanha}');
		await expect(letter).toContainText(`Recebemos: ${event}`);
		// A field with a typing mistake would go out as it is, to everybody. It is caught here.
		const save = page.getByRole('button', { name: 'Salvar', exact: true });
		await page.getByLabel('Assunto').fill('Recebemos: {campnha}');
		await expect(letter.getByRole('status')).toContainText('{campnha}');
		await expect(save).toBeDisabled();
		await page.getByLabel('Assunto').fill('Recebemos: {campanha}');
		await expect(letter.getByRole('status')).toHaveText('');
		await save.click();
		const dialog = page.getByRole('dialog');
		await expect(dialog).toContainText('Os outros eventos não mudam.');
		await dialog.getByRole('button', { name: 'Salvar' }).click();

		// Back in the list, which says that this one is of the event now.
		await expect(page.getByRole('heading', { name: 'E-mails', exact: true })).toBeVisible();
		await expect(page.getByRole('listitem').filter({ hasText: 'Inscrição recebida' })).not.toContainText('igual em todos os eventos');
		await expect(page.getByRole('listitem').filter({ hasText: 'Lembrete' })).toContainText('igual em todos os eventos');
	});

	test('a text people accept gets a new version, only in this event', async ({ page }, info) => {
		const event = eventOf(info.project.name);
		await openEvent(page, accountOf('rh', info), event);
		await page.getByRole('link', { name: 'Textos e e-mails' }).click();
		await page.getByRole('link', { name: 'Aviso de privacidade' }).click();
		await expect(page.getByText('Quem já aceitou continua com as palavras que aceitou.')).toBeVisible();
		const save = page.getByRole('button', { name: 'Salvar a versão nova' });
		await expect(save).toBeDisabled();
		await page.getByLabel('Título').fill('Aviso de privacidade de 2099');
		await page.getByLabel('Nome da versão nova').fill(`teste-${info.project.name}`);
		// What counts for every event is not ticked: HR has to want it.
		await expect(page.getByRole('checkbox', { name: 'Aviso de privacidade do perfil' })).not.toBeChecked();
		await save.click();
		const dialog = page.getByRole('dialog');
		await expect(dialog).toContainText(`${event}, comissários`);
		await expect(dialog).not.toContainText('do perfil');
		await dialog.getByRole('button', { name: 'Salvar' }).click();
		await expect(page.getByRole('listitem').filter({ hasText: 'Aviso de privacidade de 2099' })).toContainText(`Versão teste-${info.project.name}. `);
	});
});
