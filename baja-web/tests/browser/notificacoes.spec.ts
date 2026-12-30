/*
 * The notifications, on a phone and on a computer: turning them on, choosing
 * what to follow, receiving, tapping and turning them off; and the
 * organisers' two pages.
 *
 * What is real here and what is made up: push.ts. Who receives what, and what
 * happens when things go wrong, is tested in PHP (tests/Push). The event is
 * baja-infra/tests/app-stack/notifications.sql.
 */
import type { Page } from '@playwright/test';
import { expect, logIn, movesOnly, test, type Problems } from './fixtures';
import { Phone } from './push.ts';

const EVENT = '98NA';
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const team = (page: Page, name: string) => page.getByRole('checkbox', { name });
/** Presses it. The mark changes when the server confirms, a moment later. */
async function choose(page: Page, name: string) {
	await team(page, name).click();
	await expect(team(page, name)).toBeChecked();
}

/** Titles are different in each run, because both runs share the event. */
const unique = (title: string) => `${title} ${test.info().project.name} ${Date.now() % 1_000_000}`;

/** Presses "Ligar". What there is to follow then appears, over the place of the help for iPhones. */
const pressOn = (page: Page, problems: Problems) =>
	movesOnly(page, problems, '<details>', async () => {
		await button(page, 'Ligar as notificações').click();
		await expect(page.getByText('Ligadas', { exact: true })).toBeVisible();
	});
/** Presses "Desligar", and the help for iPhones comes back up. */
const pressOff = (page: Page, problems: Problems) =>
	movesOnly(page, problems, '<details>', async () => {
		await button(page, 'Desligar').click();
		await expect(page.getByText('Desligadas', { exact: true })).toBeVisible();
	});

/** Opens the page and turns them on, as a person does. */
async function turnOn(page: Page, problems: Problems) {
	await page.goto(`/notificacoes?evt=${EVENT}`);
	await pressOn(page, problems);
}

/** Sends one as an organiser, by the API, and expects it to be taken. */
async function send(page: Page, body: Record<string, unknown>) {
	const { csrf_token } = await (await page.request.get('/api/app/session')).json();
	const response = await page.request.post(`/api/app/notifications/send?evt=${EVENT}`, {
		data: { text: 'Texto', link: `/resultados?evt=${EVENT}`, teams: null, request: crypto.randomUUID(), ...body },
		headers: { 'X-CSRF-Token': csrf_token }
	});
	expect(response.status(), await response.text()).toBe(200);
}

test('from turning on to turning off', async ({ page, context, isMobile, problems }) => {
	const phone = await Phone.in(context);
	await page.goto('/resultados');
	await button(page, 'Menu').click();
	await page.getByRole('link', { name: 'Notificações', exact: true }).click();
	await expect(page).toHaveURL('/notificacoes');
	await expect(page.getByText('Desligadas', { exact: true })).toBeVisible();

	await pressOn(page, problems);
	// The event of the page is followed from the start; the teams are chosen.
	await expect(team(page, 'Avisos gerais do evento')).toBeChecked();
	const [number, name] = isMobile ? [2, 'Capivara'] : [3, 'Minuano'];
	await page.getByRole('searchbox', { name: 'Buscar equipe' }).fill(name.toLowerCase());
	await choose(page, `${number} · ${name}`);
	await expect(page.getByRole('checkbox', { name: /·/ })).toHaveCount(1);

	// The server has it: another visit shows the same, with the team first.
	await page.reload();
	await expect(team(page, `${number} · ${name}`)).toBeChecked();
	await expect(page.getByRole('checkbox', { name: /·/ }).first()).toHaveAccessibleName(new RegExp(`^${number} ·`));

	// "Enviar um teste para mim": from our server to this screen.
	await button(page, 'Enviar um teste para mim').click();
	await expect(page.getByText('Teste pedido.')).toBeVisible();
	await phone.deliver(page, await phone.receives('Teste'));
	await expect.poll(() => phone.shown()).toMatchObject([{ title: 'Teste', body: 'As notificações chegam neste aparelho.' }]);

	// Tapping: the app's page, and it leaves the phone's list.
	expect(await phone.tap('Teste')).toEqual({ toTheFront: 'http://app.baja.local/notificacoes' });
	await expect.poll(() => phone.shown()).toEqual([]);

	await pressOff(page, problems);
	await page.reload();
	await expect(button(page, 'Ligar as notificações')).toBeVisible();
	// And the server forgot what it followed: turned on again, it starts anew.
	await pressOn(page, problems);
	await expect(team(page, 'Avisos gerais do evento')).toBeChecked();
	await expect(team(page, `${number} · ${name}`)).not.toBeChecked();
});

test('with a slow server, nothing moves but the help for iPhones, when it is asked for', async ({ page, context, problems }) => {
	await Phone.in(context);
	await page.route('**/api/**', async (route) => {
		// Longer than the half second in which the browser forgives what moves.
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
	await page.goto(`/notificacoes?evt=${EVENT}`);
	await expect(page.getByText('Desligadas', { exact: true })).toBeVisible();
	await pressOn(page, problems);
	// The second team comes to the first place: an answer to who types.
	await page.getByRole('searchbox', { name: 'Buscar equipe' }).fill('capivara');
	await choose(page, '2 · Capivara');
	await button(page, 'Enviar um teste para mim').click();
	await expect(page.getByText('Teste pedido.')).toBeVisible();
	await pressOff(page, problems);
});

test('an organiser writes one, and it arrives', async ({ page, browser, isMobile, problems }) => {
	// The audience: somebody else, with a browser of their own.
	const theirs = await browser.newContext({ ...test.info().project.use });
	const phone = await Phone.in(theirs);
	const theirPage = await theirs.newPage();
	await turnOn(theirPage, problems);
	// Each run has a team of its own, or they would count each other's phones.
	const mine = isMobile ? '1 · Tucano' : '12 · Jangada';
	await choose(theirPage, mine);

	await logIn(page, isMobile ? 'capitao1' : 'capitao2');
	await page.goto(`/?evt=${EVENT}`);
	await page.getByRole('link', { name: 'Enviar notificação' }).click();
	const title = unique('Reunião');
	// Nothing is sent before it is complete.
	await button(page, 'Revisar').click();
	await expect(page.getByText('Preencha este campo.')).toHaveCount(2);
	await page.getByLabel('Título').fill(title);
	await page.getByLabel('Mensagem').fill('Capitães na tenda às 18:00.');
	await page.getByLabel('Outra página dos nossos sites').check();
	await page.getByLabel('Endereço da página').fill('https://example.com/');
	await page.getByLabel('Quem segue uma ou mais equipes').check();
	await page.getByRole('checkbox', { name: mine }).check();
	await button(page, 'Revisar').click();
	await expect(page.getByText('Só uma página dos nossos sites')).toBeVisible();
	await page.getByLabel('Endereço da página').fill('/relogio');
	await button(page, 'Revisar').click();

	await expect(page.getByRole('heading', { level: 1 })).toHaveText('Confira antes de enviar');
	await expect(page.locator('main')).toContainText(/iria para \d+ aparelho/);
	await expect(page.locator('main')).toContainText('http://app.baja.local/relogio');
	expect(await phone.arrived()).toEqual([]);
	await button(page, 'Enviar').click();
	await expect(page.getByRole('heading', { level: 1 })).toHaveText('Notificação pedida');

	const message = await phone.receives(title);
	await phone.deliver(theirPage, message);
	await expect.poll(() => phone.shown()).toMatchObject([{ title, body: 'Capitães na tenda às 18:00.' }]);
	expect(await phone.tap(title)).toEqual({ opened: 'http://app.baja.local/relogio' });

	// What became of it, for whoever may send.
	await page.getByRole('link', { name: 'Ver o que aconteceu com ela' }).click();
	const line = page.getByRole('listitem').filter({ hasText: title });
	await expect(async () => {
		await button(page, 'Atualizar').click();
		await expect(line).toContainText(/Entregue a (\d+) de \1 aparelho/, { timeout: 1000 });
	}).toPass({ timeout: 15_000 });
	await line.locator('summary').click();
	await expect(line).toContainText('Capitães na tenda às 18:00.');
	await expect(line).toContainText('Escrita por capitao');
	// The secret of each device is on no screen.
	expect(await page.content()).not.toContain('push-teste');
	await theirs.close();
});

test('with a slow server, what is wrong in a notification moves nothing', async ({ page, isMobile }) => {
	await logIn(page, isMobile ? 'capitao1' : 'capitao2');
	await page.route('**/api/**', async (route) => {
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
	await page.goto(`/notificacoes/enviar?evt=${EVENT}`);
	await page.getByLabel('Outra página dos nossos sites').check();
	await page.getByLabel('Endereço da página').fill('https://example.com/');
	await button(page, 'Revisar').click();
	await expect(page.getByText('Preencha este campo.')).toHaveCount(2);
	await expect(page.getByText('Só uma página dos nossos sites')).toBeVisible();
});

test('a message is shown once, also when it comes twice, and only our own pages open', async ({ page, context, problems }) => {
	const phone = await Phone.in(context);
	await turnOn(page, problems);
	await phone.deliver(page, { id: 900, title: 'Primeira', text: 'a', link: 'http://app.baja.local/relogio' });
	await phone.deliver(page, { id: 900, title: 'Primeira', text: 'a', link: 'http://app.baja.local/relogio' });
	await phone.deliver(page, { id: 901, title: 'De fora', text: 'b', link: 'https://example.com/' });
	await phone.deliver(page, { id: 902, title: 'Parecida', text: 'c', link: 'http://notbaja.local/' });
	// A browser takes the permission away from who shows nothing.
	await phone.deliver(page, 'isto não é nosso');
	await expect.poll(async () => (await phone.shown()).map(({ title }) => title).sort()).toEqual(['Baja SAE BRASIL', 'De fora', 'Parecida', 'Primeira']);
	expect(await phone.tap('Primeira')).toEqual({ opened: 'http://app.baja.local/relogio' });
	// Elsewhere, so that the notifications' own page is not open.
	await page.goto('/relogio');
	expect(await phone.tap('De fora')).toEqual({ opened: 'http://app.baja.local/notificacoes' });
	expect(await phone.tap('Parecida')).toEqual({ opened: 'http://app.baja.local/notificacoes' });
});

test('the browser replaces the address: the new one follows the same', async ({ page, context, problems }) => {
	const phone = await Phone.in(context);
	await turnOn(page, problems);
	await choose(page, '2 · Capivara');

	// 1. With no page open, the browser tells our worker, with both addresses or with none.
	await page.goto('/relogio');
	for (const saysTheOldOne of [true, false]) await phone.replaceAddress(saysTheOldOne);

	await logIn(page, test.info().project.name === 'celular' ? 'capitao1' : 'capitao2');
	const title = unique('Trocou');
	await send(page, { title, teams: [2] });
	await phone.receives(title);
	const [first, second] = phone.ids;
	for (const old of [first, second]) expect((await phone.arrived(old)).map((message) => message.title)).not.toContain(title);

	// 2. The browser said nothing to anybody: the page notices when it opens.
	const fresh = await phone.newAddress();
	await page.evaluate((stored) => localStorage.setItem('test-subscription', stored), fresh);
	await page.goto(`/notificacoes?evt=${EVENT}`);
	await expect(team(page, '2 · Capivara')).toBeChecked();
	const again = unique('Trocou de novo');
	await send(page, { title: again, teams: [2] });
	await phone.receives(again);

	// 3. The browser lost it, and the person never turned them off.
	await page.evaluate(() => localStorage.removeItem('test-subscription'));
	await page.reload();
	await expect(team(page, '2 · Capivara')).toBeChecked();
	expect(phone.ids).toHaveLength(5);
});

test('whoever had the old ones is told to turn them on again', async ({ page }) => {
	// The address on the icons and links people have.
	await page.goto('http://resultados.baja.local/98NA/notificacoes.php');
	await expect(page).toHaveURL('http://app.baja.local/notificacoes?antigas=1&evt=98NA');
	await expect(page.getByText('As antigas não chegam mais.')).toBeVisible();
});

test('blocked: the page says so and what to do, and notices when it is allowed', async ({ page, context }) => {
	// A browser under test says "denied" until permission is given.
	await context.addInitScript(() => Object.defineProperty(Notification, 'permission', { configurable: true, get: () => (window.name === 'allowed' ? 'granted' : 'denied') }));
	await page.goto(`/notificacoes?evt=${EVENT}`);
	await expect(page.getByText('As notificações estão bloqueadas neste navegador')).toBeVisible();
	await expect(page.getByText(/ícone à esquerda do endereço/)).toBeVisible();
	await expect(button(page, 'Ligar as notificações')).toHaveCount(0);

	await page.evaluate(() => (window.name = 'allowed'));
	await button(page, 'Já liberei').click();
	await expect(button(page, 'Ligar as notificações')).toBeVisible();
});

test('on an iPhone outside its icon, how to make the icon', async ({ browser }) => {
	const iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
	const context = await browser.newContext({ ...test.info().project.use, userAgent: iphone });
	const page = await context.newPage();
	await page.goto('/notificacoes');
	await expect(page.getByText('Adicionar à Tela de Início')).toBeVisible();
	await expect(button(page, 'Ligar as notificações')).toHaveCount(0);
	// What the icon is made from.
	const address = await page.locator('link[rel="manifest"]').getAttribute('href');
	const manifest = await (await page.request.get(address!)).json();
	expect(manifest).toMatchObject({ start_url: '/notificacoes', display: 'standalone' });
	for (const { src } of manifest.icons) expect((await page.request.get(src)).headers()['content-type']).toBe('image/png');
	await context.close();
});

test('the two workers do not touch each other', async ({ page, context, problems }) => {
	await Phone.in(context);
	await turnOn(page, problems);
	const scopes = () => page.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).map(({ scope }) => new URL(scope).pathname).sort());
	expect(await scopes()).toEqual(['/notificacoes']);
	// The score screens' one, which APP_OFFLINE=off removes.
	await page.evaluate(async () => {
		await navigator.serviceWorker.register('/service-worker.js', { scope: '/notas', type: 'module' });
	});
	await expect.poll(scopes).toEqual(['/notas', '/notificacoes']);
	await page.evaluate(async () => {
		await navigator.serviceWorker.register('/service-worker-off.js', { scope: '/notas' });
	});
	await expect.poll(scopes).toEqual(['/notificacoes']);
	await page.reload();
	await expect(page.getByText('Ligadas', { exact: true })).toBeVisible();
	await expect(team(page, 'Avisos gerais do evento')).toBeChecked();
});

test('who may not send sees neither page', async ({ page }) => {
	await logIn(page, 'orientador1');
	for (const [address, sentence] of [['enviar', 'Você não envia notificações deste evento'], ['enviadas', 'Você não vê as notificações deste evento']]) {
		await page.goto(`/notificacoes/${address}?evt=${EVENT}`);
		await expect(page.getByText(sentence)).toBeVisible();
	}
});
