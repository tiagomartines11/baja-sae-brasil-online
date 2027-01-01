/*
 * "Minhas atividades": what somebody with a place does at the event, and how
 * they answer. In a real browser, against the real API and database.
 *
 * WHO IS WHO (seed-volunteers.php). All six have a place in "Nacional das
 * Atividades", not confirmed yet. They do Projeto on the first day and Final on
 * the last one, and HR wrote to them. HR then moved Wilson (2) to Projeto on
 * the last day too, and told him. Wanessa (6) is somewhere else: Tenda 1, which
 * is part of Segurança, and then Transmissão ao vivo.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, slowAnswers } from './volunteers';

const EVENT_NAME = 'Nacional das Atividades';
const ACTIVITIES = '/voluntarios/atividades?evento=teste-atividades&parte=presencial';
const GROUP = 'https://chat.whatsapp.com/GrupoInventadoDosTestes';
const status = (page: Page) => page.getByRole('main').locator('p[role=status]');
const open = (page: Page, who: string, info: TestInfo) => openAs(page, accountOf(who, info), ACTIVITIES);

test.beforeEach(({ page }) => slowAnswers(page));

test('from the first page to "Confirmar", which also confirms the place', async ({ page }, info) => {
	await openAs(page, accountOf('atividades1', info));
	await page.getByRole('link', { name: `Ver minhas atividades: ${EVENT_NAME}` }).click();
	await expect(page.getByRole('heading', { name: EVENT_NAME })).toBeVisible();
	const main = page.getByRole('main');
	await expect(main.getByText('Leve sapato fechado e garrafa de água.')).toBeVisible();
	await expect(main.getByText('Das 08:00 às 18:00')).toHaveCount(2);
	await expect(main.getByText('Recado: Encontro na porta 3, às 07:45.')).toBeVisible();
	// The group of Projeto only, and it opens apart, without saying where they came from.
	const group = main.getByRole('link', { name: /^Entrar no grupo de WhatsApp/ });
	await expect(group).toHaveCount(1);
	await expect(group).toHaveAttribute('href', GROUP);
	await expect(group).toHaveAttribute('rel', /noreferrer/);
	// Nothing changed, and nobody reads HR's own notes.
	await expect(main.getByRole('heading', { name: 'O que mudou' })).toHaveCount(0);
	await expect(main).not.toContainText('interno');

	await expect(status(page)).toContainText('Ao confirmar, você também confirma a sua vaga.');
	await main.getByRole('button', { name: 'Confirmar', exact: true }).click();
	await expect(status(page)).toHaveText('Você confirmou. Esperamos você!');
	await expect(status(page)).toBeFocused();

	await main.getByRole('link', { name: 'Ver minha inscrição' }).click();
	const part = page.getByRole('listitem').filter({ hasText: 'Competição' });
	await expect(part).toContainText('Confirmado');
	await expect(part).toContainText('Você confirmou as suas atividades.');
	await expect(part.getByRole('button', { name: /Confirmar/ })).toHaveCount(0);
	await page.goto('/voluntarios');
	await expect(page.getByRole('heading', { name: 'Minhas inscrições' })).toBeVisible();
	// No big button any more, and the way back is in the event's card.
	await expect(page.getByRole('link', { name: `Ver minhas atividades: ${EVENT_NAME}` })).toHaveCount(0);
	await expect(page.getByRole('link', { name: /^Ver minhas atividades/ })).toHaveAttribute('href', ACTIVITIES);
});

test('what changed, and "não posso" on one of the days', async ({ page }, info) => {
	await open(page, 'atividades2', info);
	const main = page.getByRole('main');
	await expect(main.getByText('Antes: Final, das 08:00 às 18:00')).toBeVisible();
	await expect(main.getByText('Agora: Projeto, das 08:00 às 18:00')).toBeVisible();
	// The new message on top, and the older one is still there.
	await expect(main.locator('blockquote')).toHaveText(['Precisamos de você no Projeto também no último dia.', 'Leve sapato fechado e garrafa de água.']);
	await expect(main).not.toContainText('interno');

	const dialog = page.getByRole('dialog');
	await main.getByRole('button', { name: 'Não posso em algum dia' }).click();
	await dialog.getByRole('button', { name: 'Avisar o RH' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Marque em quais dias não dá para ir.');
	await dialog.getByLabel('Quer explicar?').fill('Tenho prova.');
	// Closed by mistake: what was typed is still there.
	await dialog.getByRole('button', { name: 'Cancelar' }).click();
	await main.getByRole('button', { name: 'Não posso em algum dia' }).click();
	await expect(dialog.getByLabel('Quer explicar?')).toHaveValue('Tenho prova.');
	await dialog.getByRole('checkbox').last().check();
	await dialog.getByRole('button', { name: 'Avisar o RH' }).click();
	await expect(dialog).toHaveCount(0);
	await expect(status(page)).toContainText('A sua vaga continua sua.');
	const told = page.locator('section').filter({ has: page.getByRole('heading', { name: 'O que você avisou' }) });
	await expect(told).toContainText('Tenho prova.');

	// In the end they can go.
	await main.getByRole('button', { name: 'Agora eu posso: confirmar' }).click();
	await expect(status(page)).toHaveText('Você confirmou. Esperamos você!');
	await expect(told).toHaveCount(0);
});

test('HR sends something newer while they answer: they read it before answering', async ({ page }, info) => {
	await open(page, 'atividades3', info);
	// The rule itself is tested in ActivitiesTest.php. Here HR's change is
	// played by the test, so that it falls exactly between reading and pressing.
	await page.route('**/signup/activities/confirm*', (route) => route.fulfill({ status: 409, json: { error: 'Suas atividades mudaram.', code: 'out_of_date' } }));
	/** The newer version, as the page got it. */
	let shown: object = {};
	await page.route('**/signup/activities?*', async (route) => {
		const answer = await route.fetch();
		const now = await answer.json();
		const [first] = now.days;
		shown = { ...now, number: now.number + 1, days: [first], changes: [{ day: now.days[1].day, before: { day: now.days[1].day, from: '08:00', to: '18:00', activities: ['Final'], tops: [null], done: [] }, now: null }] };
		await route.fulfill({ response: answer, json: shown });
	});
	const main = page.getByRole('main');
	await main.getByRole('button', { name: 'Confirmar', exact: true }).click();
	await expect(main.getByText('As suas atividades mudaram enquanto você lia')).toBeVisible();
	await expect(page.getByRole('heading', { name: EVENT_NAME })).toBeFocused();
	await expect(main.getByText('Agora: Você não tem mais atividade.')).toBeVisible();
	await expect(main.getByText('Você confirmou')).toHaveCount(0);
	// Read, and answered again: now it is taken. The server still has the version
	// the test began with, so the number is changed on the way there and back.
	await page.unroute('**/signup/activities/confirm*');
	await page.route('**/signup/activities/confirm*', async (route) => {
		const sent = route.request().postDataJSON();
		expect(sent.number).toBe(2);
		await new Promise((done) => setTimeout(done, 600));
		const answer = await route.fetch({ postData: JSON.stringify({ ...sent, number: 1 }) });
		await route.fulfill({ response: answer, json: { ...shown, part: (await answer.json()).part, answer: (await answer.json()).answer } });
	});
	await main.getByRole('button', { name: 'Confirmar', exact: true }).click();
	await expect(status(page)).toHaveText('Você confirmou. Esperamos você!');
	// Still said: taking it away would pull the whole page up under their finger.
	await expect(main.getByText('As suas atividades mudaram enquanto você lia')).toBeVisible();
});

// "Aparece na inscrição" is off in both of her activities. That is only about the sign-up form.
test('an activity that the sign-up form does not offer has its own name here', async ({ page }, info) => {
	await open(page, 'atividades6', info);
	const day = (name: string) => page.getByRole('main').locator('section.day').filter({ hasText: name });
	await expect(day('Tenda 1').getByRole('listitem')).toHaveText('SegurançaTenda 1');
	await expect(day('Tenda 1').locator('small')).toHaveText('Segurança');
	await expect(day('Transmissão ao vivo').getByRole('listitem')).toHaveText('Transmissão ao vivo');
	await expect(page.getByRole('main')).not.toContainText('a combinar');
});

test('leaving the event is apart, and says what it means', async ({ page }, info) => {
	await open(page, 'atividades4', info);
	await page.getByRole('button', { name: 'Não vou poder ir ao evento' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('A sua vaga fica livre para outra pessoa.');
	await dialog.getByRole('button', { name: 'Não vou poder ir' }).click();
	await expect(page).toHaveURL(/\/voluntarios\/inscricao\?evento=teste-atividades/);
	await expect(page.getByRole('main')).toContainText(/esisti/);
	// There is nothing to read any more, and the page says it plainly.
	await page.goto(ACTIVITIES);
	await expect(page.getByRole('main')).toContainText('Ainda não há atividades para mostrar aqui.');
});

test('with the keyboard only, and a connection that fails once', async ({ page }, info) => {
	test.skip(info.project.name === 'celular', 'a phone has no Tab key');
	await open(page, 'atividades5', info);
	await expect(page.getByRole('heading', { name: EVENT_NAME })).toBeVisible();
	const press = async (name: string) => {
		const button = page.getByRole('button', { name, exact: true });
		for (let i = 0; i < 60 && !(await button.evaluate((element) => element === document.activeElement)); i++) await page.keyboard.press('Tab');
		await expect(button).toBeFocused();
		await page.keyboard.press('Enter');
	};
	await page.route('**/signup/activities/confirm*', (route) => route.abort());
	await press('Confirmar');
	await expect(page.getByRole('main').getByRole('alert')).not.toBeEmpty();
	await page.unroute('**/signup/activities/confirm*');

	await press('Não posso em algum dia');
	await page.keyboard.press('Tab');
	await page.keyboard.press('Escape');
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await press('Confirmar');
	await expect(status(page)).toHaveText('Você confirmou. Esperamos você!');
});
