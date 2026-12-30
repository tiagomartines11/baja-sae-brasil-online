/*
 * The queues (Filas), on a phone and on a computer.
 *
 * At a test with little room, such as the endurance check, teams do not stand
 * in line: they take a number and work on the car until they are called. The
 * team has a phone. Two managers stand at the door, each with a phone. A big
 * screen shows the queue to everybody.
 *
 * Which action is allowed when is tested in PHP (tests/Fila). Here the
 * question is what each person sees and can press, while the others change
 * the same queue. Each test makes a queue of its own, in an invented event
 * (baja-infra/tests/app-stack/queues.sql).
 */
import type { Browser, Locator, Page } from '@playwright/test';
import { expect, logIn, slowServer, test } from './fixtures';

const EVENT = '98FL';
/** One of a team. */
const TEAM = 'orientador2';
/**
 * Two people who manage the event's queues. They change places between the
 * phone and the computer: a person may save 120 times a minute, and one
 * person preparing the queues of all these tests at once would pass that.
 */
let MANAGER = 'capitao1';
let OTHER_MANAGER = 'capitao2';
test.beforeEach(({ isMobile }) => {
	[MANAGER, OTHER_MANAGER] = isMobile ? ['capitao1', 'capitao2'] : ['capitao2', 'capitao1'];
});

// ---- Preparing a queue ----------------------------------------------------------

/** Calls the app's API as whoever is logged in on this page. */
async function send(page: Page, method: 'POST' | 'PUT', path: string, body: Record<string, unknown>) {
	const { csrf_token } = await (await page.request.get('/api/app/session')).json();
	const response = await page.request.fetch(`/api/app${path}`, { method, data: body, headers: { 'X-CSRF-Token': csrf_token } });
	const answer = await response.json();
	expect(response.status(), JSON.stringify(answer)).toBe(200);
	return answer;
}

/** A new queue, open unless the test says otherwise. Returns its id. */
async function makeQueue(manager: Page, values: Record<string, unknown> = {}): Promise<number> {
	const name = `Fila ${test.info().project.name} ${test.info().testId}`.slice(0, 45);
	const answer = await send(manager, 'POST', `/queue/settings?evt=${EVENT}`, {
		name, mode: 'open', opens_at: null, closes_at: null, allows_swap: true, allows_multiple: false, calls_while_waiting: true, wait_seconds: 120, ...values
	});
	expect(answer.outcome).toBe('done');
	return Math.max(...answer.queues.map((queue: { id: number }) => queue.id));
}

/** Numbers 1, 2, 3... for these cars, taken by the manager. */
async function takeFor(manager: Page, id: number, ...cars: number[]) {
	for (const car of cars) {
		expect((await send(manager, 'POST', `/queue/take?evt=${EVENT}&id=${id}`, { car, open: [] })).outcome).toBe('done');
	}
}

/** Another person, with a browser of their own. */
async function anotherPerson(browser: Browser, username: string): Promise<Page> {
	const context = await browser.newContext({ ...test.info().project.use });
	const page = await context.newPage();
	await logIn(page, username);
	return page;
}

const giveAccess = (manager: Page, id: number, car: number) => send(manager, 'POST', `/queue/access?evt=${EVENT}&id=${id}`, { username: TEAM, car });

const publicPage = (id: number) => `/fila?evt=${EVENT}&fila=${id}`;
const managerPage = (id: number) => `/fila/gerenciar?evt=${EVENT}&fila=${id}`;
const teamPage = (id: number, car: number) => `/fila/equipe?evt=${EVENT}&fila=${id}&carro=${car}`;

const button = (page: Page, name: string | RegExp) => page.getByRole('button', { name, exact: true });
/** What somebody else did arrives with the next question, up to 5 seconds later. */
const NEWS = { timeout: 12_000 };
/** The parts of the manager's page. */
const nextPanel = (page: Page) => page.getByRole('region', { name: 'Próxima' });
const door = (page: Page) => page.getByRole('region', { name: 'Na porta' });

// ---- The team ---------------------------------------------------------------------

test('a team takes a number, goes to the end, leaves, and is called', async ({ page, browser }) => {
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await takeFor(manager, id, 1);
	await giveAccess(manager, id, 2);

	// They find it from the menu's page, without knowing any address.
	await logIn(page, TEAM);
	await page.goto('/filas');
	await page.locator(`a[href="${teamPage(id, 2)}"]`).click();
	await expect(page.locator('main')).toContainText('Vocês ainda não têm senha');

	await button(page, 'Pegar senha').click();
	await expect(page.locator('main')).toContainText('a sua senha é a 2');
	await expect(page.locator('main')).toContainText('2º da fila', NEWS);
	await expect(page.locator('main')).toContainText('Falta 1 carro antes de você');
	// Nobody is behind them, so going to the end would only lose time.
	await expect(button(page, 'Ir para o fim')).toBeDisabled();

	// Another team arrives, and theirs is not ready: they go behind it.
	await takeFor(manager, id, 3);
	await expect(button(page, 'Ir para o fim')).toBeEnabled(NEWS);
	await button(page, 'Ir para o fim').click();
	await expect(page.getByRole('dialog')).toContainText('entregam a senha 2');
	await page.getByRole('dialog').getByRole('button', { name: 'Ir para o fim' }).click();
	await expect(page.locator('main')).toContainText('a senha 2 foi trocada pela 4');
	await expect(page.locator('main')).toContainText('3º da fila', NEWS);

	// They leave, after the question, and come back with a new number.
	await expect(button(page, 'Desistir')).toBeEnabled();
	await button(page, 'Desistir').click();
	await page.getByRole('dialog').getByRole('button', { name: 'Desistir' }).click();
	await expect(page.locator('main')).toContainText('A senha 4 não vale mais');
	await expect(button(page, 'Pegar senha')).toBeEnabled();
	await button(page, 'Pegar senha').click();
	await expect(page.locator('main')).toContainText('a sua senha é a 5');

	// The manager calls them: their page says so by itself.
	const view = await (await manager.request.get(`/api/app/queue?evt=${EVENT}&id=${id}`)).json();
	const { seen } = view.content.numbers.find(({ number }: { number: number }) => number === 5);
	await send(manager, 'POST', `/queue/status?evt=${EVENT}&id=${id}`, { number: 5, seen, to: 'at_door', as_next: false });
	await expect(page.locator('main')).toContainText('É a sua vez!', NEWS);
	await expect(page.locator('main')).toContainText(/Tempo: [01]:\d\d/);
});

test("the event's page shows the queue with who is in it, and leads to it", async ({ page, browser }) => {
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await takeFor(manager, id, 1, 2);
	// A browser may keep the list for 5 seconds, and this one has never asked.
	await page.goto(`/evento?evt=${EVENT}`);
	const link = page.locator(`a[href="${publicPage(id)}"]`);
	await expect(link).toContainText('2 carros na fila');
	await link.click();
	await expect(page).toHaveURL(publicPage(id));
});

test('an older answer never takes back the number a team has just taken', async ({ page, browser }) => {
	// Cloudflare keeps the public queue for two seconds. Right after taking a
	// number, the team's phone may be handed the queue without it. Here that
	// lasts for as long as the test wants.
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await giveAccess(manager, id, 2);
	await logIn(page, TEAM);
	const before = await (await page.request.get(`/api/resultados/fila.php?evt=${EVENT}&id=${id}`)).text();
	await page.route('**/api/resultados/fila.php*', (route) => route.fulfill({ body: before, contentType: 'application/json' }));

	await page.goto(teamPage(id, 2));
	await button(page, 'Pegar senha').click();
	await expect(page.locator('main')).toContainText('a sua senha é a 1');
	// Two more turns of the old answer.
	for (let turn = 0; turn < 2; turn++) await page.waitForResponse('**/api/resultados/fila.php*');
	await expect(page.locator('.card .number')).toHaveText('1');
	await expect(page.locator('main')).toContainText('Vendo o seu lugar');

	await page.unroute('**/api/resultados/fila.php*');
	await expect(page.locator('main')).toContainText('Você é o próximo', NEWS);
});

test('a person without access to the car reads what to do', async ({ page, browser }) => {
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await logIn(page, TEAM);
	await page.goto(teamPage(id, 5));
	await expect(page.locator('main')).toContainText('Você não tem acesso a esta senha');
	await expect(page.locator('main')).toContainText(TEAM);
	await page.goto(managerPage(id));
	await expect(page.locator('main')).toContainText('Você não gerencia esta fila');
	await page.goto(`/filas/configurar?evt=${EVENT}`);
	await expect(page.locator('main')).toContainText('Você não configura as filas deste evento');
});

// ---- The managers -------------------------------------------------------------------

test('a manager calls, waits at the door, corrects and undoes', async ({ page }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2, 9);
	await slowServer(page);
	await page.goto(managerPage(id));

	// Car 9 has a very long name, which must not make the page wider.
	const room = await page.locator('main').evaluate((main) => main.getBoundingClientRect().right - parseFloat(getComputedStyle(main).paddingRight));
	const panel = (await nextPanel(page).boundingBox())!;
	expect(panel.x + panel.width).toBeLessThanOrEqual(room + 0.5);

	// The button names the car, so there is no doubt before the press.
	await expect(button(page, 'Atender #1')).toBeEnabled();
	await button(page, 'Atender #1').click();
	await expect(button(page, 'Atender #2')).toBeEnabled();
	await expect(page.locator('main')).toContainText('Você atendeu a senha 1 (carro 1)');

	// A mistake: undone with one press, without a question.
	await button(page, /^Desfazer/).click();
	await expect(button(page, 'Atender #1')).toBeEnabled();
	// Nothing more to undo: a second press does not go further back.
	await expect(button(page, /^Desfazer/)).toBeDisabled();

	// Put on hold at the door, with the time running, and then arrived.
	await button(page, 'Pôr #1 em espera').click();
	await expect(door(page)).toContainText('Tucano');
	await expect(door(page)).toContainText(/[12]:\d\d/);
	await expect(button(page, 'Pôr #2 em espera')).toBeEnabled();
	await button(page, 'Pôr #2 em espera').click();
	await expect(door(page)).toContainText('Capivara');

	// Car 1 goes in. The card of car 2 stays exactly where it is.
	const absent = door(page).getByRole('button', { name: 'Ausente: senha 2, carro 2' });
	await expect(absent).toBeEnabled();
	const before = await absent.boundingBox();
	await door(page).getByRole('button', { name: 'Chegou: senha 1, carro 1' }).click();
	await expect(door(page)).toContainText('Você atendeu a senha 1');
	expect(await absent.boundingBox()).toEqual(before);
	await expect(absent).toBeEnabled();
	await absent.click();

	// It came after all: put back in the line, from the list.
	await page.getByLabel('Mostrar todas').check();
	await expect(page.getByRole('region', { name: 'Senhas' }).getByRole('listitem').filter({ hasText: 'Capivara' })).toContainText('Ausente');
	await button(page, 'Mudar a senha 2, carro 2').click();
	await expect(page.getByRole('dialog')).toContainText('Agora: Ausente');
	await page.getByRole('dialog').getByRole('button', { name: 'Devolver à fila' }).click();
	await expect(nextPanel(page)).toContainText('Mostrar a próxima');
	await button(page, 'Mostrar a próxima').click();
	await expect(button(page, 'Atender #2')).toBeVisible();
	await expect(page.getByRole('region', { name: 'Histórico' })).toContainText('Você devolveu a senha 2 à fila (carro 2)');
});

test('a manager takes a number for a team, and gives a person access', async ({ page, browser }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await slowServer(page);
	await page.goto(managerPage(id));
	await expect(nextPanel(page)).toContainText('Ninguém na fila');
	await expect(button(page, 'Tirar senha')).toBeEnabled();
	await button(page, 'Tirar senha').click();
	const dialog = page.getByRole('dialog');
	await dialog.getByLabel('Número do carro').fill('77');
	await expect(dialog).toContainText('Este carro não é deste evento');
	await dialog.getByLabel('Número do carro').fill('3');
	await expect(dialog).toContainText('Minuano');
	await dialog.getByRole('button', { name: 'Tirar senha' }).click();
	await expect(dialog).toContainText('Senha tirada para o carro 3');
	// The same car again: it says why not.
	await dialog.getByLabel('Número do carro').fill('3');
	await expect(dialog).toContainText('já está na fila com a senha 1');
	await expect(dialog.getByRole('button', { name: 'Tirar senha' })).toBeDisabled();
	await page.keyboard.press('Escape');
	await expect(button(page, 'Atender #3')).toBeVisible();

	await button(page, 'Acesso').click();
	await dialog.getByLabel('Usuário do fórum').fill(TEAM);
	await dialog.getByLabel('Número do carro').fill('3');
	await dialog.getByRole('button', { name: 'Dar acesso' }).click();
	await expect(dialog).toContainText(`Pronto: ${TEAM} pode tirar senha para o carro 3`);

	const team = await anotherPerson(browser, TEAM);
	await team.goto(teamPage(id, 3));
	await expect(team.locator('.card .number')).toHaveText('1');
});

test('when the other manager calls the car on the panel, no button changes under the finger', async ({ page, browser }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2, 3);
	const other = await anotherPerson(browser, OTHER_MANAGER);
	await Promise.all([page.goto(managerPage(id)), other.goto(managerPage(id))]);
	await expect(button(page, 'Atender #1')).toBeEnabled();
	await expect(button(other, 'Atender #1')).toBeEnabled();
	const panel = await nextPanel(other).boundingBox();

	await button(page, 'Atender #1').click();

	// The other phone does not go on to car 2 by itself. It keeps showing
	// car 1, says who called it, and waits.
	await expect(nextPanel(other)).toContainText(`${MANAGER} atendeu a senha 1`, NEWS);
	await expect(nextPanel(other)).toContainText('Tucano');
	await expect(button(other, /^Atender/)).toHaveCount(0);
	expect(await nextPanel(other).boundingBox()).toEqual(panel);
	await button(other, 'Mostrar a próxima').click();
	await expect(button(other, 'Atender #2')).toBeEnabled();
});

test('a number changes while its window is open: the button to close it stays under the finger', async ({ page, browser }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2);
	const other = await anotherPerson(browser, OTHER_MANAGER);
	await Promise.all([page.goto(managerPage(id)), other.goto(managerPage(id))]);
	await button(page, 'Mudar a senha 1, carro 1').click();
	const dialog = page.getByRole('dialog');
	const close = dialog.getByRole('button', { name: 'Fechar' });
	const before = await close.boundingBox();

	await button(other, 'Atender #1').click();

	await expect(dialog).toContainText(`${OTHER_MANAGER} atendeu a senha 1`, NEWS);
	expect(await close.boundingBox()).toEqual(before);
	await dialog.getByRole('button', { name: 'Ver como está agora' }).click();
	await expect(dialog).toContainText('Agora: Atendida');
});

test('two managers press at the same moment: one calls, the other reads who did', async ({ page, browser }) => {
	// The second phone has not heard of the first press yet. Its news are
	// held back here, so that this is certain.
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2);
	const other = await anotherPerson(browser, OTHER_MANAGER);
	await Promise.all([page.goto(managerPage(id)), other.goto(managerPage(id))]);
	await expect(button(other, 'Atender #1')).toBeEnabled();
	await other.route(/\/api\/app\/queue\?/, () => {});

	await expect(button(page, 'Atender #1')).toBeEnabled();
	await button(page, 'Atender #1').click();
	await expect(button(page, 'Atender #2')).toBeVisible();
	await button(other, 'Atender #1').click();
	await expect(other.locator('main')).toContainText('Nada foi feito.');
	await expect(other.locator('main')).toContainText(`${MANAGER} atendeu a senha 1`);

	// Car 2 is still waiting: the second press did not slip through to it.
	const now = await (await page.request.get(`/api/resultados/fila.php?evt=${EVENT}&id=${id}`)).json();
	expect(now.waiting.map(({ car }: { car: number }) => car)).toEqual([2]);
	expect(now.called.car).toBe(1);
});

test('a press twice by mistake calls one car, not two', async ({ page }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2, 3);
	await page.goto(managerPage(id));
	const call = button(page, /^Atender #/);
	await expect(call).toBeEnabled();
	const { x, y, width, height } = (await call.boundingBox())!;
	// As a nervous finger does: at the same place, whatever is there.
	for (let press = 0; press < 4; press++) await page.mouse.click(x + width / 2, y + height / 2, { delay: 20 });
	await expect(button(page, 'Atender #2')).toBeEnabled();
	const now = await (await page.request.get(`/api/resultados/fila.php?evt=${EVENT}&id=${id}`)).json();
	expect(now.waiting.map(({ car }: { car: number }) => car)).toEqual([2, 3]);
});

// ---- Without a mouse ------------------------------------------------------------------

/** Presses Tab until the keyboard is on the wanted element. */
async function tabTo(page: Page, wanted: Locator) {
	for (let presses = 0; presses < 40; presses++) {
		if (await wanted.evaluate((element) => element === document.activeElement)) return;
		await page.keyboard.press('Tab');
	}
	throw new Error('40 presses of Tab did not reach it');
}

test('the keyboard alone calls one car after the other', async ({ page }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2, 3);
	await slowServer(page);
	await page.goto(managerPage(id));
	await expect(button(page, 'Atender #1')).toBeEnabled();
	await tabTo(page, button(page, 'Atender #1'));
	await page.keyboard.press('Enter');
	// The keyboard is still on the same button, which now names the next car.
	await expect(button(page, 'Atender #2')).toBeEnabled();
	await expect(button(page, 'Atender #2')).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(button(page, 'Atender #3')).toBeEnabled();
	await tabTo(page, button(page, /^Desfazer/));
	await page.keyboard.press('Enter');
	await expect(button(page, 'Atender #2')).toBeEnabled();
});

test('the keyboard alone takes a number and leaves the queue', async ({ page, browser }) => {
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await giveAccess(manager, id, 4);
	await logIn(page, TEAM);
	await page.goto(teamPage(id, 4));
	await expect(button(page, 'Pegar senha')).toBeEnabled();
	await tabTo(page, button(page, 'Pegar senha'));
	await page.keyboard.press('Enter');
	await expect(page.locator('.card .number')).toHaveText('1');
	await expect(button(page, 'Desistir')).toBeEnabled();
	await tabTo(page, button(page, 'Desistir'));
	await page.keyboard.press('Enter');
	// Esc says no.
	await expect(page.getByRole('dialog')).toBeVisible();
	await page.keyboard.press('Escape');
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expect(button(page, 'Desistir')).toBeFocused();
	await page.keyboard.press('Enter');
	await tabTo(page, page.getByRole('dialog').getByRole('button', { name: 'Desistir' }));
	await page.keyboard.press('Enter');
	await expect(page.locator('main')).toContainText('A senha 1 não vale mais');
});

// ---- Without signal -------------------------------------------------------------------

test('without signal no old number is shown, and nothing is kept to be sent later', async ({ page, browser }) => {
	test.setTimeout(60_000);
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	await takeFor(page, id, 1, 2);
	await giveAccess(page, id, 1);
	const visitor = await (await browser.newContext({ ...test.info().project.use })).newPage();
	const team = await anotherPerson(browser, TEAM);
	await Promise.all([page.goto(managerPage(id)), visitor.goto(publicPage(id)), team.goto(teamPage(id, 1))]);
	await expect(button(page, 'Atender #1')).toBeEnabled();
	await expect(visitor.locator('main')).toContainText('Tucano');
	await expect(button(team, 'Desistir')).toBeEnabled();

	for (const someone of [page, visitor, team]) await someone.context().setOffline(true);
	// A press now does nothing, and says that it is not certain.
	await button(page, 'Atender #1').click();
	await expect(page.locator('main')).toContainText('O servidor não respondeu');
	for (const someone of [page, visitor, team]) {
		await expect(someone.locator('main')).toContainText(/Sem conexão desde \d\d:\d\d/, { timeout: 25_000 });
		await expect(someone.locator('main')).not.toContainText('Tucano 1');
		await expect(someone.locator('main .number')).toHaveCount(0);
	}
	await expect(button(page, /^Atender/)).toHaveCount(0);

	for (const someone of [page, visitor, team]) await someone.context().setOffline(false);
	// Everything is back by itself, and car 1 was not called behind their backs.
	await expect(button(page, 'Atender #1')).toBeEnabled(NEWS);
	await expect(visitor.locator('main')).toContainText('Nenhuma ainda', NEWS);
	await expect(team.locator('main')).toContainText('Você é o próximo', NEWS);
});

// ---- Everybody, and the big screen ----------------------------------------------------

test('the big screen follows the queue, and nothing on it moves', async ({ page, browser }) => {
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await takeFor(manager, id, 1, 2, 3, 9);
	await page.setViewportSize({ width: 1920, height: 1080 });
	await page.goto(publicPage(id));
	const called = page.getByRole('region', { name: 'Senha chamada' });
	const line = page.getByRole('region', { name: 'Fila', exact: true });
	await expect(called).toContainText('Nenhuma ainda');
	await expect(line).toContainText('4 carros');
	const rows = await line.getByRole('listitem').first().boundingBox();

	await manager.goto(managerPage(id));
	await expect(button(manager, 'Pôr #1 em espera')).toBeEnabled();
	await button(manager, 'Pôr #1 em espera').click();
	await expect(called.locator('.number')).toHaveText('1', NEWS);
	await expect(called).toContainText('Tucano');
	await expect(door(page)).toContainText(/[012]:\d\d/);
	await expect(line).toContainText('3 carros');
	expect(await line.getByRole('listitem').first().boundingBox()).toEqual(rows);

	// To be read from ten metres away.
	const size = await called.locator('.number').evaluate((element) => parseFloat(getComputedStyle(element).fontSize));
	expect(size).toBeGreaterThan(300);
	const sideways = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	expect(sideways).toBeLessThanOrEqual(0);
});

test('a visitor opens a queue without a login and reads no names of people', async ({ page, browser }) => {
	const manager = await anotherPerson(browser, MANAGER);
	const id = await makeQueue(manager);
	await takeFor(manager, id, 2);
	const answer = page.waitForResponse('**/api/resultados/fila.php*');
	await page.goto(publicPage(id));
	await expect(page.locator('main')).toContainText('Capivara');
	await expect(page.locator('main').getByRole('button')).toHaveCount(0);
	expect(await (await answer).text()).not.toContain(MANAGER);
	// The address as somebody types it.
	await page.goto(publicPage(id).replace(EVENT, EVENT.toLowerCase()));
	await expect(page.locator('main')).toContainText('Capivara');
});

test('the queues open from the menu, at every width', async ({ page }) => {
	// The bar has no room for them, so they are in the menu's panel only.
	await page.goto('/resultados');
	const link = page.getByRole('link', { name: 'Filas', exact: true });
	await expect(link).toBeHidden();
	await page.getByRole('button', { name: 'Menu', exact: true }).click();
	await link.click();
	await expect(page).toHaveURL('/filas');
	await expect(page.getByRole('heading', { name: 'Filas', exact: true })).toBeVisible();
	// The panel closed, and does not cover the page.
	await expect(link).toBeHidden();
});

test('an address with a mistake says so, and leads to the list', async ({ page }) => {
	await page.goto(`/fila?evt=${EVENT}&fila=9999`);
	await expect(page.locator('main')).toContainText('Esta fila não existe');
	await page.goto('/fila?evt=26BR');
	await expect(page.locator('main')).toContainText('Falta dizer qual é a fila');
	await page.getByRole('link', { name: 'Ver as filas' }).click();
	await expect(page).toHaveURL('/filas');
	await expect(page.getByRole('heading', { name: 'Filas abertas' })).toBeVisible();
	await page.goto('/filas?evt=99ZZ');
	await expect(page.locator('main')).toContainText('Este evento não existe');
});

// ---- The settings -----------------------------------------------------------------------

test('somebody creates a queue, opens it, closes it, and it follows', async ({ page }) => {
	await logIn(page, MANAGER);
	await page.goto(`/filas/configurar?evt=${EVENT}`);
	await button(page, 'Criar uma fila').click();
	const name = `Nova ${test.info().project.name}`;
	// The mistakes are named beside the fields, and what was typed stays.
	await page.getByLabel('Abre na hora marcada').check();
	await button(page, 'Salvar').click();
	await expect(page.locator('main')).toContainText('Dê um nome à fila');
	await expect(page.locator('main')).toContainText('Diga quando a fila abre');
	await page.getByLabel('Nome').fill(name);
	await page.getByLabel('Abre em').fill('2090-03-31T08:00');
	await button(page, 'Salvar').click();
	await expect(page.locator('main')).toContainText(`Fila "${name}" criada`);
	const entry = page.getByRole('listitem').filter({ hasText: name });
	await expect(entry).toContainText('Abre em 31/03/2090, 08:00');

	await button(page, `Mudar a fila ${name}`).click();
	await expect(page.getByLabel('Nome')).toHaveValue(name);
	await expect(page.getByLabel('Abre em')).toHaveValue('2090-03-31T08:00');
	await expect(page.getByLabel('A equipe pode ir para o fim')).toBeChecked();
	await page.getByRole('radio', { name: /^Aberta As equipes/ }).check();
	await button(page, 'Salvar').click();
	await expect(entry).toContainText('Aberta');
	await entry.getByRole('link', { name: 'Ver' }).click();
	await expect(page.locator('main')).toContainText('Fila aberta');

	await page.goto(`/filas/configurar?evt=${EVENT}`);
	await button(page, `Mudar a fila ${name}`).click();
	await button(page, 'Apagar a fila').click();
	await button(page, 'Apagar mesmo').click();
	await expect(page.locator('main')).toContainText(`Fila "${name}" apagada`);
	await expect(entry).toHaveCount(0);
});

test('two people change the same queue: the second reads that it changed', async ({ page, browser }) => {
	await logIn(page, MANAGER);
	const id = await makeQueue(page);
	const { queues } = await (await page.request.get(`/api/app/queue/settings?evt=${EVENT}`)).json();
	const queue = queues.find((one: { id: number }) => one.id === id);
	await page.goto(`/filas/configurar?evt=${EVENT}`);
	await button(page, `Mudar a fila ${queue.name}`).click();
	await page.getByLabel('Um carro pode ter mais de uma senha').check();

	const other = await anotherPerson(browser, OTHER_MANAGER);
	const { seen, name, opens_at, closes_at, allows_swap, allows_multiple, calls_while_waiting, wait_seconds } = queue;
	await send(other, 'PUT', `/queue/settings?evt=${EVENT}&id=${id}`, {
		name, opens_at, closes_at, allows_swap, allows_multiple, calls_while_waiting, wait_seconds, seen, mode: 'closed'
	});

	await button(page, 'Salvar').click();
	await expect(page.locator('main')).toContainText('Outra pessoa mudou esta fila');
	await expect(page.getByLabel('Um carro pode ter mais de uma senha')).toBeChecked();
});
