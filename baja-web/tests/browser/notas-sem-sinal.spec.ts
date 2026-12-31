/*
 * Entering scores with a bad connection, or none.
 *
 * THE SITUATION. The judge stands in the mud, far from the Wi-Fi. What they
 * save must reach the server later, once, without anybody else's score being
 * replaced unseen, and at any moment the page must say truthfully what is on
 * the server and what is not.
 *
 * `context.setOffline(true)` cuts the whole browser from the network, as when
 * the phone has no signal.
 */
import { type Page, type Route } from '@playwright/test';
import { expect, fillLogin, logIn, test } from './fixtures';
import { address, carFor, fillNormal, hideAndShow, holdSaves, judges, onServer, openRefused, placeOf, refuseSaves, saveAs, statusBar } from './notas';

const save = (page: Page) => page.getByRole('button', { name: 'Salvar', exact: true }).click();

/** Opens the car's form and waits for the server's data. */
async function openCar(page: Page, car: number, prova = 'NOR') {
	await page.goto(address(prova, car));
	await expect(page.getByRole('heading', { name: `Carro ${car}` })).toBeVisible();
	await expect(statusBar(page)).not.toContainText('sem conexão');
}

/** Saves the car in the lap counting prova, which has only one field to fill in. */
async function saveLap(page: Page, car: number, value: 'SIM' | 'NÃO') {
	if (!page.url().endsWith(`p=LAP&carro=${car}`)) await page.goto(address('LAP', car));
	await expect(page.getByRole('heading', { name: `Carro ${car}` })).toBeVisible();
	await page.getByLabel('Desclassificado').selectOption(value);
	await save(page);
	await expect(page.locator('.bar p')).toContainText(/guardada neste aparelho|nota salva às/);
}

/** Every save this page tries to send, answered by `answer`. Returns the list, which goes on growing. */
async function onEachSave(page: Page, answer: (route: Route, sent: { car: number; values: Record<string, string> }) => Promise<void>) {
	const all: { car: number; value: string }[] = [];
	await page.route('**/api/app/scores?*', async (route) => {
		if (route.request().method() !== 'POST') return route.continue();
		const sent = route.request().postDataJSON();
		all.push({ car: sent.car, value: sent.values.DESCLAS });
		return answer(route, sent);
	});
	return all;
}
const failure = (status: number, code: string) => ({ status, json: { error: 'Erro no servidor. A nota não foi salva.', code } });
const busy = { status: 200, json: { result: 'busy', now: '2026-03-20 10:00:00', version: null, errors: {}, conflict: null, stored: { version: 0, exists: false, values: {}, entries: [] } } };

/** What the phone holds, straight from its database. */
const onDevice = (page: Page) =>
	page.evaluate(
		() =>
			new Promise<{ car: number; status: string }[]>((resolve) => {
				indexedDB.open('baja-notas').onsuccess = (event) => {
					const database = (event.target as IDBOpenDBRequest).result;
					database.transaction('saves').objectStore('saves').getAll().onsuccess = (all) => {
						resolve((all.target as IDBRequest).result);
						database.close();
					};
				};
			})
	);

test('two cars saved without signal arrive when it comes back', async ({ page, context }, info) => {
	// 1 and 2, both free of other tests in this prova.
	const [first, second] = [carFor(info, 1), carFor(info, 2)];
	await logIn(page, judges(info).me);
	await openCar(page, first);
	await context.setOffline(true);
	await fillNormal(page, { time: '10' });
	await save(page);
	await expect(page.locator('.bar p')).toContainText('guardada neste aparelho');
	await expect(statusBar(page)).toContainText('1 nota não enviada');

	// The same car again before it left: one save, the last, and no conflict with itself.
	await page.getByLabel('Tempo [s]').fill('10,5');
	await save(page);
	await expect.poll(async () => (await onDevice(page)).length).toBe(1);

	await page.getByRole('link', { name: `Próximo carro: ${second}` }).click();
	await expect(page.getByRole('heading', { name: `Carro ${second}` })).toBeVisible();
	await fillNormal(page, { time: '20' });
	await save(page);
	await expect(statusBar(page)).toContainText('2 notas não enviadas');
	await statusBar(page).getByRole('button').click();
	await expect(page.getByRole('dialog')).toContainText(`Carro ${first}: aguardando envio`);
	await expect(page.getByRole('dialog')).toContainText(`Carro ${second}: aguardando envio`);
	await page.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();

	await context.setOffline(false);
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 15_000 });
	expect(await onServer(page, 'NOR', first)).toMatchObject({ version: 1, values: { T: '10.5' } });
	expect(await onServer(page, 'NOR', second)).toMatchObject({ version: 1, values: { T: '20' } });
});

test('the server saved, but its answer never arrived: sent again, it counts once', async ({ page }, info) => {
	// With a rolling prova, because there a second save would show: the
	// team would be punished twice.
	const car = carFor(info, 6);
	await logIn(page, judges(info).me);
	await page.goto(address('ROL'));
	let sent = 0;
	await page.route('**/api/app/scores?*', async (route) => {
		if (route.request().method() !== 'POST') return route.continue();
		sent++;
		if (sent > 1) return route.continue();
		await route.fetch(); // the server does its work...
		await route.abort(); // ...and the connection drops
	});
	await page.getByLabel('Carro', { exact: true }).fill(String(car));
	await page.getByLabel('Pontos').fill('5');
	await page.getByLabel('Motivo').selectOption('Excesso');
	await page.getByRole('button', { name: 'Lançar' }).click();
	await expect(statusBar(page)).toContainText('1 nota não enviada');
	await expect(statusBar(page)).toContainText('Tudo enviado', { timeout: 15_000 });
	expect(sent).toBe(2);
	expect((await onServer(page, 'ROL', car)).entries).toHaveLength(1);
});

// The server is there and saves other cars, but one save always fails: a
// defect on that car, or a prova that is always busy. The others behind it
// must not wait for ever, and the judge must see which car is the problem.
for (const [name, first, answer] of [
	['an error', 1, failure(500, 'internal_error')],
	['"busy"', 4, busy]
] as const) {
	test(`one car always gets ${name}: the cars behind it go on, and the page says which one is stuck`, async ({ page }, info) => {
		const [stuck, second, third] = [carFor(info, first), carFor(info, first + 1), carFor(info, first + 2)];
		page.on('dialog', (dialog) => dialog.accept());
		await logIn(page, judges(info).me);
		let isBroken = true;
		await onEachSave(page, (route, { car }) => (car === stuck && isBroken ? route.fulfill(answer) : route.continue()));
		await saveLap(page, stuck, 'SIM');
		await saveLap(page, second, 'SIM');
		await saveLap(page, third, 'SIM');

		await expect(statusBar(page)).toContainText('1 nota não enviada', { timeout: 20_000 });
		await expect(statusBar(page)).toContainText(`Carro ${stuck}: o servidor não está conseguindo salvar.`);
		await expect(statusBar(page)).not.toContainText('sem conexão');
		for (const car of [second, third]) expect((await onServer(page, 'LAP', car)).values.DESCLAS).toBe('SIM');
		expect((await onServer(page, 'LAP', stuck)).exists).toBe(false);

		// The same in the list behind the bar and in the list of cars.
		await statusBar(page).getByRole('button').click();
		await expect(page.getByRole('dialog')).toContainText(`Carro ${stuck}: envio parado`);
		await page.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();
		await page.getByRole('link', { name: 'Todos os carros' }).click();
		await expect(page.locator('tbody tr').filter({ has: page.getByRole('link', { name: String(stuck), exact: true }) })).toContainText('envio parado');

		// It was never given up: when the server can, it goes by itself.
		isBroken = false;
		await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 20_000 });
		expect(await onServer(page, 'LAP', stuck)).toMatchObject({ version: 1, values: { DESCLAS: 'SIM' } });
	});
}

test('two saves of the car that is stuck stay in order, while another car passes them', async ({ page }, info) => {
	// The judge saved SIM, then corrected it to NÃO. If NÃO went first, SIM
	// would arrive after it and be what stays.
	const [stuck, other] = [carFor(info, 7), carFor(info, 8)];
	page.on('dialog', (dialog) => dialog.accept());
	await logIn(page, judges(info).me);
	let isBroken = true;
	const sent = await onEachSave(page, (route, { car }) => (car === stuck && isBroken ? route.fulfill(failure(500, 'internal_error')) : route.continue()));
	await saveLap(page, stuck, 'SIM');
	await expect.poll(() => sent.length).toBeGreaterThan(0); // tried: from here on the server may have it
	await saveLap(page, stuck, 'NÃO');
	await saveLap(page, other, 'SIM');

	await expect(statusBar(page)).toContainText('2 notas não enviadas', { timeout: 20_000 });
	expect((await onServer(page, 'LAP', other)).values.DESCLAS).toBe('SIM');
	expect(sent.filter(({ car }) => car === stuck).map(({ value }) => value)).not.toContain('NÃO');
	await statusBar(page).getByRole('button').click();
	await expect(page.getByRole('dialog')).toContainText(`Carro ${stuck}: envio parado`);
	await expect(page.getByRole('dialog')).toContainText(`Carro ${stuck}: espera a anterior`);

	isBroken = false;
	const list = page.getByRole('dialog');
	const closing = list.getByRole('button', { name: 'Fechar' });
	const before = await placeOf(closing);
	await list.getByRole('button', { name: 'Enviar agora' }).click();
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 20_000 });
	// The open list stays still, says what happened, and is made anew when asked.
	await expect(list.getByRole('listitem').filter({ hasText: `Carro ${stuck}: não está mais esperando` })).toHaveCount(2);
	expect(await placeOf(closing)).toEqual(before);
	await list.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(list).toContainText('já está no servidor');
	expect(sent.filter(({ car }) => car === stuck).slice(-2).map(({ value }) => value)).toEqual(['SIM', 'NÃO']);
	expect(await onServer(page, 'LAP', stuck)).toMatchObject({ version: 2, values: { DESCLAS: 'NÃO' } });
});

test('a server that is down stops every car, and none is called stuck', async ({ page }, info) => {
	// Trying the others would be of no use, and would call each one a problem.
	const [first, second] = [carFor(info, 10), carFor(info, 11)];
	page.on('dialog', (dialog) => dialog.accept());
	await logIn(page, judges(info).me);
	let isDown = true;
	const sent = await onEachSave(page, (route) => (isDown ? route.fulfill(failure(503, 'unavailable')) : route.continue()));
	await saveLap(page, first, 'SIM');
	await saveLap(page, second, 'SIM');
	await statusBar(page).getByRole('button').click();
	const tries = sent.length + 4;
	await expect
		.poll(async () => {
			await page.getByRole('button', { name: 'Enviar agora' }).click();
			return sent.length;
		})
		.toBeGreaterThan(tries);
	expect(new Set(sent.map(({ car }) => car))).toEqual(new Set([first]));
	await expect(statusBar(page)).toContainText('2 notas não enviadas');
	await expect(statusBar(page)).not.toContainText('não está conseguindo salvar');

	isDown = false;
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 20_000 });
	expect(sent.slice(-2).map(({ car }) => car)).toEqual([first, second]);
});

test('somebody else saved the car meanwhile: nothing is replaced, and it waits for the judge', async ({ page, context, browser }, info) => {
	const car = carFor(info, 3);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await openCar(page, car);
	await context.setOffline(true);
	await fillNormal(page, { time: '10' });
	await save(page);
	await saveAs(other, 'NOR', car, 'save', { PRES: 'SIM', T: '11', PEN: '0', HORA: '10:30' });
	await page.getByRole('link', { name: 'Todos os carros' }).click();
	await context.setOffline(false);

	await expect(statusBar(page)).toContainText('1 nota precisa de você', { timeout: 15_000 });
	expect((await onServer(page, 'NOR', car)).values.T).toBe('11');
	// It stays after closing and opening the page.
	page.on('dialog', (dialog) => dialog.accept());
	await page.reload();
	await expect(statusBar(page)).toContainText('1 nota precisa de você');
	await statusBar(page).getByRole('button').click();
	await page.getByRole('dialog').getByRole('link', { name: 'Abrir' }).click();
	await expect(page.getByRole('dialog', { name: new RegExp(`Carro ${car}`) })).toContainText(`${judges(info).other} salvou`);
	await page.getByRole('button', { name: 'Voltar ao formulário' }).click();
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('10');
	await save(page);
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect(await onServer(page, 'NOR', car)).toMatchObject({ version: 2, values: { T: '10' } });
	await other.close();
});

test('refused late, with the car still open: the page says it, and "Abrir" shows both values', async ({ page, context, browser }, info) => {
	const car = carFor(info, 13);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await openCar(page, car, 'TEN');
	await context.setOffline(true);
	await page.getByLabel('Tempo [s]').fill('7');
	await page.getByLabel('Cones').fill('0');
	await save(page);
	await expect(page.locator('.bar p')).toContainText('guardada neste aparelho');
	await saveAs(other, 'TEN', car, 'save', { T_1: '8', C_1: '0' });
	await context.setOffline(false);

	await expect(page.locator('.bar p')).toContainText('Esta nota não foi aceita', { timeout: 15_000 });
	await statusBar(page).getByRole('button').click();
	await page.getByRole('dialog').getByRole('link', { name: 'Abrir' }).click();
	const dialog = page.getByRole('dialog', { name: new RegExp(`Carro ${car}`) });
	await expect(dialog.getByRole('row', { name: /Tempo/ })).toHaveText(/7\s*8/);
	await dialog.getByRole('button', { name: 'Deixar como está gravado' }).click();
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('8');
	await expect(statusBar(page)).toContainText('Tudo enviado');
	await other.close();
});

/*
 * A refused score comes back to the form with "Abrir". From then on the form is
 * the judge's: only another press may put the refused values there again. It
 * once opened by itself each time the list of waiting scores was read, and
 * what the judge had typed was gone (BAJAAPP-171).
 */
test('a refused score opens once for each "Abrir", and the correction being typed stays', async ({ page }, info) => {
	const [car, another] = [carFor(info, 14), carFor(info, 17)];
	page.on('dialog', (dialog) => dialog.accept());
	await logIn(page, judges(info).me);
	const accept = await refuseSaves(page, car);
	const release = await holdSaves(page, another);
	const refused = page.getByRole('dialog', { name: new RegExp(`Carro ${car}`) });
	const toTheForm = () => refused.getByRole('button', { name: /^Voltar ao formulário/ }).click();
	const time = page.getByLabel('Tempo [s]');
	await openCar(page, car);
	await fillNormal(page, { time: '10' });
	await save(page);
	await toTheForm();
	// Another score, still on its way to the server.
	await page.getByRole('link', { name: 'Todos os carros' }).click();
	await page.getByLabel('Ir para o carro').fill(String(another));
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: `Carro ${another}` })).toBeVisible();
	await fillNormal(page, { time: '30' });
	await save(page);
	await expect(page.locator('.bar p')).toContainText('guardada neste aparelho');

	await openRefused(page);
	await toTheForm();
	await expect(time).toHaveValue('10');
	await time.fill('12');
	await hideAndShow(page);
	await expect(refused).toHaveCount(0);
	await expect(time).toHaveValue('12');

	release();
	await expect(statusBar(page)).toContainText('1 nota precisa de você');
	await expect.poll(async () => (await onServer(page, 'NOR', another)).values.T).toBe('30');
	await page.waitForTimeout(500);
	await expect(refused).toHaveCount(0);
	await expect(time).toHaveValue('12');

	// Pressed again, with the car already open: the refused score again.
	await openRefused(page);
	await toTheForm();
	await expect(time).toHaveValue('10');
	await time.fill('12');
	await hideAndShow(page);
	await expect(time).toHaveValue('12');
	accept();
	await save(page);
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect((await onServer(page, 'NOR', car)).values.T).toBe('12');
});

test('a correction of a refused score is still there after a reload', async ({ page }, info) => {
	// Not in TEN: the list of phones is tested there, and a refused score shows in it.
	const car = carFor(info, 14);
	const answer = page.getByLabel('Desclassificado');
	page.on('dialog', (dialog) => dialog.accept());
	await logIn(page, judges(info).me);
	const accept = await refuseSaves(page, car);
	const toTheForm = () => page.getByRole('button', { name: /^Voltar ao formulário/ }).click();
	await openCar(page, car, 'LAP');
	await answer.selectOption('SIM');
	await save(page);
	await toTheForm();
	await page.getByRole('link', { name: 'Todos os carros' }).click();
	await openRefused(page);
	await toTheForm();
	await answer.selectOption('NÃO');
	await page.waitForTimeout(500); // the draft is on the device
	await page.reload();
	await toTheForm();
	await expect(answer).toHaveValue('NÃO');
	accept();
	await save(page);
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect((await onServer(page, 'LAP', car)).values.DESCLAS).toBe('NÃO');
});

/** Waits until the service worker holds the app's files. */
const isReadyForNoSignal = (page: Page) => page.evaluate(async () => (await navigator.serviceWorker.getRegistration('/notas'))?.active?.state === 'activated');

test('without signal, the page still opens, saves, and sends later', async ({ page, context }, info) => {
	const car = carFor(info, 4);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR'));
	await expect(page.locator('tbody tr')).toHaveCount(44);
	await expect.poll(() => isReadyForNoSignal(page)).toBe(true);

	await context.setOffline(true);
	await page.reload();
	await expect(page.locator('tbody tr')).toHaveCount(44);
	await expect(statusBar(page)).toContainText('sem conexão');
	await expect(statusBar(page)).toContainText('a lista é a da última vez');
	await page.getByLabel('Ir para o carro').fill(String(car));
	await page.keyboard.press('Enter');
	await fillNormal(page, { time: '14' });
	await save(page);
	await expect(statusBar(page)).toContainText('1 nota não enviada');

	await context.setOffline(false);
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 15_000 });
	expect((await onServer(page, 'NOR', car)).values.T).toBe('14');
});

/**
 * Another service worker takes the place of the one there is, as after a
 * deploy or with APP_OFFLINE=off. Under another address, because the tests
 * cannot change what the server gives at the usual one.
 */
async function replaceWorker(page: Page, address: string, change: (text: string) => string = (text) => text) {
	await page.context().route(`**${address}?new`, async (route) => {
		const answer = await route.fetch();
		await route.fulfill({ response: answer, body: change(await answer.text()) });
	});
	await page.evaluate((script) => navigator.serviceWorker.register(script, { scope: '/notas' }), `${address}?new`);
}

test('an update of the app keeps the saves that wait', async ({ page, context }, info) => {
	const car = carFor(info, 5);
	await logIn(page, judges(info).me);
	await openCar(page, car);
	await expect.poll(() => isReadyForNoSignal(page)).toBe(true);
	const cachesBefore = await page.evaluate(() => caches.keys());
	await context.setOffline(true);
	await fillNormal(page, { time: '15' });
	await save(page);
	await expect(statusBar(page)).toContainText('1 nota não enviada');
	// One a NEWER version of the app wrote, before it was taken back. This
	// version cannot read it: it must stay, and the page must say so.
	await page.evaluate(
		() =>
			new Promise<void>((resolve) => {
				indexedDB.open('baja-notas').onsuccess = (event) => {
					const database = (event.target as IDBOpenDBRequest).result;
					database.transaction('saves', 'readwrite').objectStore('saves').put({ id: 'from-the-future', format: 99 }).onsuccess = () => {
						database.close();
						resolve();
					};
				};
			})
	);

	// The new version arrives: another worker, with a cache of its own.
	page.on('dialog', (dialog) => dialog.accept());
	await context.route('**/api/app/scores?*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
	await context.setOffline(false);
	await replaceWorker(page, '/service-worker.js', (text) => text.replace(/version:`(\d+)`/, 'version:`$1-new`'));
	await expect.poll(async () => (await page.evaluate(() => caches.keys())).filter((name) => !cachesBefore.includes(name))).toHaveLength(1);
	await page.reload();
	await expect(statusBar(page)).toContainText('1 nota não enviada');
	await context.unroute('**/api/app/scores?*');
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 15_000 });
	expect((await onServer(page, 'NOR', car)).values.T).toBe('15');
	await expect(statusBar(page)).toContainText('1 nota guardada por outra versão do app');
	expect((await onDevice(page)).length).toBe(1);
});

test('turned off from the server, the worker leaves and the saves stay', async ({ page, context }, info) => {
	const car = carFor(info, 6);
	await logIn(page, judges(info).me);
	await openCar(page, car);
	await expect.poll(() => isReadyForNoSignal(page)).toBe(true);
	await context.setOffline(true);
	await fillNormal(page, { time: '16' });
	await save(page);
	await expect(statusBar(page)).toContainText('1 nota não enviada');

	await context.setOffline(false);
	await replaceWorker(page, '/service-worker-off.js');
	await expect.poll(() => page.evaluate(() => caches.keys())).toEqual([]);
	await expect(statusBar(page)).toContainText('Tudo enviado', { timeout: 15_000 });
	expect((await onServer(page, 'NOR', car)).values.T).toBe('16');
});

test('"Sair" asks first, the next person sees whose saves wait, and they go when the owner is back', async ({ page, context }, info) => {
	const car = carFor(info, 7);
	await logIn(page, judges(info).me);
	await openCar(page, car);
	// Only the saves cannot get through, so that logging out still works.
	await context.route('**/api/app/scores?*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
	await fillNormal(page, { time: '17' });
	await save(page);
	await expect(statusBar(page)).toContainText('1 nota não enviada');

	const logOut = async () => {
		const inBar = page.locator('.account').getByRole('button', { name: 'Sair' });
		if (!(await inBar.isVisible())) await page.getByRole('button', { name: 'Menu' }).click();
		await page.getByRole('button', { name: 'Sair' }).filter({ visible: true }).click();
	};
	await logOut();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('1 nota sua ainda não está no servidor');
	await dialog.getByRole('button', { name: 'Continuar aqui' }).click();
	await expect(dialog).toBeHidden();
	await logOut();
	await dialog.getByRole('button', { name: 'Sair mesmo assim' }).click();
	await page.waitForURL((url) => !url.pathname.startsWith('/notas'));

	await logIn(page, judges(info).other);
	await page.goto(address('NOR'));
	await expect(statusBar(page)).toContainText('Tudo enviado');
	await expect(statusBar(page)).toContainText(`notas não enviadas: 1 de ${judges(info).me}`);
	await context.unrouteAll();
	await page.waitForTimeout(3000);
	expect((await onServer(page, 'NOR', car)).exists, 'nobody else may send it').toBe(false);

	await context.clearCookies();
	await logIn(page, judges(info).me);
	await expect.poll(async () => (await onServer(page, 'NOR', car)).values.T, { timeout: 15_000 }).toBe('17');
	expect(await onDevice(page)).toEqual([]);
});

test('"Sair" with scores AND marks of attendance waiting asks about each, and "stay" in either one stays', async ({ page, context }, info) => {
	/*
	 * Somebody may be a judge and also lead an activity. Two parts of the app then
	 * keep unsent work on the same phone, and each has its own question at "Sair".
	 * The two were written apart, so this checks them together: the first must not
	 * log the person out before the second has asked.
	 *
	 * Neither ever reaches the server here, so no other test sees this car change.
	 */
	const me = judges(info).me;
	await logIn(page, me);
	await context.route('**/api/app/scores?*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
	await context.route('**/attendance/mark', (route) => route.abort());

	// A mark as the phone keeps it (lib/attendance/pendingMarks.ts): the page is
	// loaded again below, and finds it as if it had been made this morning.
	await page.evaluate(async () => {
		const { user } = await (await fetch('/api/app/session')).json();
		const mark = { round: 1, day: '2026-03-20', person: 1, activity: 1, mark: 'came', seen: null, tried: [] };
		localStorage.setItem(`baja-presenca-${user.code}`, JSON.stringify([mark]));
	});
	await saveLap(page, carFor(info, 7), 'SIM');
	await expect(statusBar(page)).toContainText('1 nota não enviada');

	const logOut = async () => {
		const inBar = page.locator('.account').getByRole('button', { name: 'Sair' });
		if (!(await inBar.isVisible())) await page.getByRole('button', { name: 'Menu' }).click();
		await page.getByRole('button', { name: 'Sair' }).filter({ visible: true }).click();
	};
	const aboutMarks = page.getByRole('dialog', { name: '1 marca de presença não foi enviada' });
	const aboutScores = page.getByRole('dialog', { name: 'Sair com notas não enviadas?' });

	// Yes to the first question and no to the second: still here, with no question left open.
	await logOut();
	await aboutMarks.getByRole('button', { name: 'Sair mesmo assim' }).click();
	await aboutScores.getByRole('button', { name: 'Continuar aqui' }).click();
	await expect(aboutScores).toBeHidden();
	await expect(aboutMarks).toBeHidden();
	await expect(statusBar(page)).toContainText('1 nota não enviada');

	// Yes to both: out, and both stay on the phone for when the person is back.
	await logOut();
	await aboutMarks.getByRole('button', { name: 'Sair mesmo assim' }).click();
	await aboutScores.getByRole('button', { name: 'Sair mesmo assim' }).click();
	await page.waitForURL((url) => !url.pathname.startsWith('/notas'));
	await page.goto('/');
	expect(await onDevice(page)).toHaveLength(1);
	expect(await page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith('baja-presenca-')))).toHaveLength(1);
});

test('the session ends while typing: the save waits and goes after the login', async ({ page, context }, info) => {
	const car = carFor(info, 20);
	await logIn(page, judges(info).me);
	await openCar(page, car);
	await fillNormal(page, { time: '18' });
	await context.clearCookies();
	await save(page);
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Sua sessão terminou');
	await expect(statusBar(page)).toContainText('1 nota não enviada');
	const [second] = await Promise.all([context.waitForEvent('page'), dialog.getByRole('link', { name: 'Entrar de novo' }).click()]);
	await fillLogin(second, judges(info).me);
	await expect(dialog).toBeHidden();
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('18');
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 15_000 });
	expect((await onServer(page, 'NOR', car)).values.T).toBe('18');
});

test('closing the page with a save waiting asks first', async ({ page, context }, info) => {
	const car = carFor(info, 21);
	await logIn(page, judges(info).me);
	await openCar(page, car);
	await context.setOffline(true);
	await fillNormal(page, { time: '19' });
	await save(page);
	await expect(statusBar(page)).toContainText('1 nota não enviada');
	const asked = page.waitForEvent('dialog');
	await page.close({ runBeforeUnload: true });
	const question = await asked;
	expect(question.type()).toBe('beforeunload');
	await question.dismiss();
	await expect(statusBar(page)).toContainText('1 nota não enviada');
	await context.setOffline(false);
	await expect(statusBar(page)).toContainText('Tudo enviado', { timeout: 15_000 });
});

test('a browser that cannot keep anything says so and still saves online', async ({ page }, info) => {
	const car = carFor(info, 22);
	await page.addInitScript(() => {
		IDBFactory.prototype.open = () => {
			throw new DOMException('refused', 'SecurityError');
		};
	});
	await logIn(page, judges(info).me);
	await openCar(page, car);
	await expect(statusBar(page)).toContainText('Este aparelho não consegue guardar notas');
	await fillNormal(page, { time: '21' });
	await save(page);
	await expect(page.locator('.bar p')).toContainText('nota salva às');
	expect((await onServer(page, 'NOR', car)).values.T).toBe('21');
});

test('a phone slow to read what it keeps: the form waits for it, and nothing typed is lost', async ({ page, context }, info) => {
	// The server may answer before the phone has read its own store. A form
	// that opened then would look empty, and typing would replace what was kept.
	const [typed, saved] = [carFor(info, 20), carFor(info, 21)];
	page.on('dialog', (dialog) => dialog.accept());
	await logIn(page, judges(info).me);
	await context.route('**/api/app/scores?*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
	await openCar(page, saved, 'LAP');
	const field = page.getByLabel('Desclassificado');
	await field.selectOption('SIM');
	await save(page);
	await expect(page.locator('.bar p')).toContainText('guardada neste aparelho');
	await page.goto(address('LAP', typed));
	await field.selectOption('SIM');

	await page.addInitScript(() => {
		const open = IDBFactory.prototype.open;
		IDBFactory.prototype.open = function (...args) {
			const request = open.apply(this, args);
			Object.defineProperty(request, 'onsuccess', {
				set: (listener: () => void) => request.addEventListener('success', () => setTimeout(listener, 1500))
			});
			return request;
		};
	});
	await page.goto(address('LAP', typed));
	await expect(field).toHaveValue('SIM');
	await expect(page.locator('.bar p')).toContainText('Você tinha digitado isto e não salvou.');
	await page.goto(address('LAP', saved));
	await expect(field).toHaveValue('SIM');

	await context.unroute('**/api/app/scores?*');
	await expect(statusBar(page)).toContainText('Tudo enviado às', { timeout: 15_000 });
	expect((await onServer(page, 'LAP', saved)).values.DESCLAS).toBe('SIM');
	expect((await onServer(page, 'LAP', typed)).exists).toBe(false);
});

test('a phone whose store never answers does not stop the page', async ({ page }, info) => {
	const car = carFor(info, 22);
	await page.addInitScript(() => {
		IDBFactory.prototype.open = () => ({}) as IDBOpenDBRequest;
	});
	await logIn(page, judges(info).me);
	await page.goto(address('TEN', car));
	await expect(page.getByLabel('Tempo [s]')).toBeVisible({ timeout: 15_000 });
	await expect(statusBar(page)).toContainText('Este aparelho não consegue guardar notas');
	await page.getByLabel('Tempo [s]').fill('9');
	await page.getByLabel('Cones').fill('0');
	await save(page);
	await expect(page.locator('.bar p')).toContainText('nota salva às');
	expect((await onServer(page, 'TEN', car)).values.T_1).toBe('9');
});

test('the list of phones says which hold saves, and never vouches for a silent one', async ({ page, browser }, info) => {
	// In the prova TEN, where no other test leaves saves waiting.
	const car = carFor(info, 10);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	const theirs = await other.newPage();
	await logIn(theirs, judges(info).other);
	await openCar(theirs, car, 'TEN');
	await other.route('**/api/app/scores?*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
	await theirs.getByLabel('Tempo [s]').fill('5');
	await theirs.getByLabel('Cones').fill('0');
	await save(theirs);
	await expect(statusBar(theirs)).toContainText('1 nota não enviada');

	await logIn(page, judges(info).me);
	await page.goto(address('TEN'));
	const button = page.locator('button.phones');
	await expect(button).toContainText('com notas não enviadas', { timeout: 25_000 });
	await button.click();
	await expect(page.getByRole('listitem').filter({ hasText: judges(info).other }).filter({ hasText: '1 nota não enviada' }).first()).toBeVisible();
	await other.unrouteAll();
	await expect(statusBar(theirs)).toContainText('Tudo enviado', { timeout: 15_000 });

	// The open list stays as it was, and is made anew when asked.
	await expect(button).not.toContainText('com notas não enviadas', { timeout: 25_000 });
	const row = page.getByRole('listitem').filter({ hasText: judges(info).other }).first();
	await expect(row).toContainText('1 nota não enviada');
	await page.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(page.getByRole('listitem').filter({ hasText: '1 nota não enviada' })).toHaveCount(0);
	await other.close();
});
