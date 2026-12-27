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
import { type Page } from '@playwright/test';
import { expect, fillLogin, logIn, test } from './fixtures';
import { address, carFor, fillNormal, judges, onServer, saveAs, statusBar } from './notas';

const save = (page: Page) => page.getByRole('button', { name: 'Salvar', exact: true }).click();

/** Opens the car's form and waits for the server's data. */
async function openCar(page: Page, car: number, prova = 'NOR') {
	await page.goto(address(prova, car));
	await expect(page.getByRole('heading', { name: `Carro ${car}` })).toBeVisible();
	await expect(statusBar(page)).not.toContainText('sem conexão');
}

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
	await other.close();
});
