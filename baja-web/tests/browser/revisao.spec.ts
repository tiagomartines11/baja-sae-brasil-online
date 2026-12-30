/*
 * The lap counting's review page, while a race runs.
 *
 * It is a page of the judge area (baja-php/juiz/contagem_revisao.php), not of
 * the app; it is tested here because only a browser knows where a button is.
 *
 * The races are invented, 45 minutes old when the tests begin, and made anew
 * before each run by baja-php/tests/Support/lap-counting-world.php, which says
 * what is in them. Each test has a race of its own. While a test runs, its race
 * goes on (but in the last test, where the event has ended): Race.pass() uploads what the counters' phones would, and that gives
 * new laps, new flags and flags that go away.
 *
 * WHAT MATTERS MOST: the reviewer's finger is on its way to a button when the
 * page changes. `heldStill` watches the thing about to be pressed for as long
 * as the race goes on, frame by frame.
 *
 * The phone is 360 px wide, the narrowest in use; the computer 1366 px. With
 * REVIEW_SCREENSHOTS=1 the tests also leave pictures in test-results/revisao/.
 */
import { type Locator, type Page, type TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';

const isPhone = (info: TestInfo) => info.project.name === 'celular';
const JUDGE_AREA = 'http://juiz.baja.local';
/** The race, and the login of its reviewer: say 1 to 3. */
const raceFor = (info: TestInfo, number: 1 | 2 | 3) => (isPhone(info) ? number : number + 3);
/** The race of an event that has ended. */
const endedRace = (info: TestInfo) => (isPhone(info) ? 7 : 8);
/** The race in which the sums of the counters are looked at. */
const sumsRace = (info: TestInfo) => (isPhone(info) ? 11 : 12);
/** A race that has only been started: its test types every pass. */
const startedRace = (info: TestInfo) => (isPhone(info) ? 9 : 10);

test.beforeEach(async ({ page }, info) => {
	if (isPhone(info)) await page.setViewportSize({ width: 360, height: 740 });
});

/** The counters of one race: what their phones send. */
class Race {
	readonly event: string;
	private readonly tokens: string[];

	constructor(
		private readonly page: Page,
		readonly number: number
	) {
		this.event = `15R${number.toString(16).toUpperCase()}`;
		this.tokens = JSON.parse(process.env.LAP_COUNTING_TOKENS ?? '{}')[this.event] ?? [];
		if (this.tokens.length !== 3) throw new Error('LAP_COUNTING_TOKENS is missing: run the tests with stack.sh browser');
	}

	/**
	 * These cars crossed the line so many seconds ago. `counters` are the ones
	 * that typed them. A pass that only one typed becomes a flag, once the
	 * others had 20 seconds to type it too.
	 */
	async pass(cars: number[], counters = [0, 1, 2], secondsAgo = 1) {
		const now = Date.now();
		await Promise.all(
			this.tokens.map(async (token, index) => {
				const entries = !counters.includes(index)
					? []
					: cars.map((car, place) => ({
							uuid: crypto.randomUUID(),
							car,
							ts_ms: now - 1000 * secondsAgo + 40 * place + 10 * index,
							time_quality: 'exato',
							ts_device_ms: now,
							typing_ms: 800,
							mode: 'teclado'
						}));
				const answer = await this.page.request.post(`${JUDGE_AREA}/${this.event}/contagem_sync.php`, {
					headers: { Authorization: `Bearer ${token}` },
					data: { entries, now_ms: now, queue_empty: true }
				});
				expect(answer.status()).toBe(200);
				expect((await answer.json()).refused ?? []).toEqual([]);
			})
		);
	}
}

/** Logs in, which holds for the judge area too, and opens the review page with its queue. */
async function openReview(page: Page, race: Race) {
	await logIn(page, `revisao${race.number}`);
	await page.goto(`${JUDGE_AREA}/${race.event}/contagem_revisao.php?p=LAP`);
	await expect(page.locator('#fila-abertos .item-fila').first()).toBeAttached({ timeout: 15000 });
}

const flags = (page: Page) => page.locator('#fila-abertos .item-fila');
const flagOf = (page: Page, car: number) => flags(page).filter({ has: page.locator('.carros', { hasText: new RegExp(`carro ${car}$`) }) });
const tab = (page: Page, name: string) => page.locator('#abas').getByText(name);
const decisions = (page: Page) => page.locator('.botoes-decisao');
/** The car's laps in the table, which is always up to date, also behind another tab. */
const lapsOf = (page: Page, car: number) =>
	page.locator(`#tabela-carros tr[data-carro="${car}"] td.voltas .numero`).evaluate((cell) => Number(cell.textContent));
/** The number of open flags beside the word "Alertas". */
const openFlags = (page: Page, info: TestInfo) =>
	page.locator(isPhone(info) ? '#contagem-aba' : '#contagem-alertas').evaluate((count) => Number(count.textContent?.replace(/\D/g, '')));

/** Cars that all three counters see, and one that only one of them does; waits until the page knows. */
async function raceGoesOn(page: Page, info: TestInfo, race: Race, seenByAll: number[], seenByOne: number) {
	const laps = await lapsOf(page, seenByAll[0]);
	const flagsBefore = await openFlags(page, info);
	await race.pass(seenByAll);
	await race.pass([seenByOne], [1], 25);
	await expect.poll(() => lapsOf(page, seenByAll[0]), { timeout: 20000 }).toBe(laps + 1);
	await expect.poll(() => openFlags(page, info), { timeout: 20000 }).toBeGreaterThan(flagsBefore);
}

const placeOnScreen = (thing: Locator) =>
	thing.evaluate((element) => {
		const { left, top, width, height } = element.getBoundingClientRect();
		return { left, top, width, height };
	});

/**
 * Watches the columns of the car table from now on, frame by frame. The
 * function it returns says every set of widths there was: one, if no column
 * moved. (Behind another tab the table has no width, and that is no move.)
 */
async function watchColumns(page: Page) {
	await page.evaluate(() => {
		const seen = new Set<string>();
		const look = () => {
			const widths = [...document.querySelectorAll('#tabela-carros thead th')].map((column) => column.getBoundingClientRect().width.toFixed(1));
			if (widths.some((width) => width !== '0.0')) seen.add(widths.join(' '));
			requestAnimationFrame(look);
		};
		(window as unknown as { __columns: Set<string> }).__columns = seen;
		look();
	});
	return () => page.evaluate(() => [...(window as unknown as { __columns: Set<string> }).__columns]);
}

/**
 * Lets `meanwhile` happen and says every place where `thing` was, frame by
 * frame. A page that jumps and comes back is caught too.
 */
async function placesDuring(page: Page, selector: string, meanwhile: () => Promise<void>) {
	await page.evaluate((what) => {
		const seen = new Set<string>();
		const look = () => {
			const element = document.querySelector(what);
			const box = element?.getBoundingClientRect();
			seen.add(box ? [box.left, box.top, box.width, box.height].map((n) => n.toFixed(1)).join(' ') + ` ${element?.getAttribute('data-alerta') ?? ''}` : 'gone');
			state.frame = requestAnimationFrame(look);
		};
		const state = { frame: 0, seen };
		(window as unknown as { __places: typeof state }).__places = state;
		look();
	}, selector);
	await meanwhile();
	return page.evaluate(() => {
		const { frame, seen } = (window as unknown as { __places: { frame: number; seen: Set<string> } }).__places;
		cancelAnimationFrame(frame);
		return [...seen];
	});
}

async function heldStill(page: Page, selector: string, meanwhile: () => Promise<void>) {
	const places = await placesDuring(page, selector, meanwhile);
	expect(places, `${selector} stayed where it was`).toHaveLength(1);
	expect(places[0]).not.toBe('gone');
}

/** The page is as wide as the screen: nothing makes it slide sideways. */
async function expectNoSidewaysScroll(page: Page) {
	const { wide, screen } = await page.evaluate(() => ({ wide: document.documentElement.scrollWidth, screen: document.documentElement.clientWidth }));
	expect(wide).toBeLessThanOrEqual(screen);
}

async function picture(page: Page, info: TestInfo, name: string) {
	if (process.env.REVIEW_SCREENSHOTS) await page.screenshot({ path: `test-results/revisao/${info.project.name}-${name}.png` });
}

/** The buttons a finger cannot hit well: under 44 px high. */
const smallButtons = (page: Page, inside: string) =>
	page.locator(`${inside} button:visible, ${inside} a:visible`).evaluateAll((all) =>
		all.filter((one) => one.getBoundingClientRect().height < 43.5).map((one) => `${one.textContent?.trim()} (${one.getBoundingClientRect().height} px)`)
	);

test('decisions taken while the race runs', async ({ page }, info) => {
	const race = new Race(page, raceFor(info, 1));
	await openReview(page, race);
	await picture(page, info, 'alertas');
	await expectNoSidewaysScroll(page);

	// The finger is over the third flag while cars pass and a new flag comes in.
	const third = await flags(page).nth(2).getAttribute('data-alerta');
	const cars = () => raceGoesOn(page, info, race, [1, 5], 7);
	if (isPhone(info)) {
		await heldStill(page, `[data-alerta="${third}"]`, cars);
		await expect(page.locator('#fila-parada')).toContainText(/alertas? novos?/);
		await expect(flagOf(page, 7)).toHaveCount(0);
		await picture(page, info, 'alertas-novos');
		await page.locator('#fila-parada').getByRole('button', { name: 'Mostrar' }).click();
		await expect(page.locator('#fila-parada')).toContainText('em dia');
	} else {
		await cars();
	}
	await expect(flagOf(page, 7)).not.toHaveCount(0);

	// Open car 4's flag. The button stays put while the race goes on.
	await flagOf(page, 4).click();
	const count = decisions(page).getByRole('button', { name: /Contar esta passagem/ });
	await expect(count).toBeEnabled({ timeout: 15000 });
	await picture(page, info, 'detalhe');
	await expectNoSidewaysScroll(page);
	await heldStill(page, '.botoes-decisao button', () => raceGoesOn(page, info, race, [3, 11, 13], 14));

	if (isPhone(info)) {
		// The reason the flag exists is on the first screen, above the buttons.
		const reason = await placeOnScreen(page.locator('#painel-detalhe .motivo'));
		const footer = await placeOnScreen(page.locator('#rodape-detalhe'));
		expect(reason.top + 20).toBeLessThan(footer.top);
		expect(await smallButtons(page, '#rodape-detalhe')).toEqual([]);

		// Held sideways, everything still fits, and there is room for the flag.
		await page.setViewportSize({ width: 740, height: 360 });
		await expectNoSidewaysScroll(page);
		await expect(count).toBeInViewport({ ratio: 1 });
		expect((await placeOnScreen(page.locator('.revisao-zonas'))).height).toBeGreaterThan(150);
		await picture(page, info, 'deitado');
		await page.setViewportSize({ width: 360, height: 740 });
	}

	page.on('dialog', (question) => question.accept());
	await count.click();
	await expect(page.locator(isPhone(info) ? '#recado' : '#aviso-mensagem')).toContainText('Decisão registrada');

	if (!isPhone(info)) {
		// A window made narrow and wide again: the buttons move to the bottom and back.
		await flagOf(page, 2).click();
		await expect(page.locator('#painel-detalhe .botoes-decisao')).toHaveCount(1);
		await page.setViewportSize({ width: 360, height: 740 });
		await expect(page.locator('#barra-decisao .botoes-decisao')).toHaveCount(1);
		await expect(page.locator('#painel-detalhe .botoes-decisao')).toHaveCount(0);
		await page.setViewportSize({ width: 1366, height: 768 });
		await expect(page.locator('#painel-detalhe .botoes-decisao')).toHaveCount(1);
		await expect(page.locator('#barra-decisao .botoes-decisao')).toHaveCount(0);
	}

	// The next one, voided by the other button.
	if (isPhone(info)) await tab(page, 'Alertas').click();
	await expect(flagOf(page, 4)).toHaveCount(0);
	await flagOf(page, 6).click();
	const annul = decisions(page).getByRole('button', { name: /Anular registro/ });
	await expect(annul).toBeEnabled({ timeout: 15000 });
	await annul.click();
	await expect(page.locator(isPhone(info) ? '#recado' : '#aviso-mensagem')).toContainText('Decisão registrada');
	if (isPhone(info)) await tab(page, 'Alertas').click();
	await expect(flagOf(page, 6)).toHaveCount(0);

	// A pass whose number nobody could read: one button for each car it may
	// have been. They are in the panel, not at the bottom, and stay put too.
	const unread = flags(page).filter({ hasText: '??' });
	await unread.first().click();
	const candidate = page.locator('.lista-candidatos button[data-carro="11"]');
	await expect(candidate).toBeEnabled({ timeout: 15000 });
	await candidate.scrollIntoViewIfNeeded();
	await heldStill(page, '.lista-candidatos button[data-carro="11"]', () => raceGoesOn(page, info, race, [2, 5], 8));
	await expectNoSidewaysScroll(page);
	await picture(page, info, 'sem-numero');
	if (isPhone(info)) expect(await smallButtons(page, '.revisao-zonas .zona-alerta')).toEqual([]);
	await candidate.click();
	await expect(page.locator(isPhone(info) ? '#recado' : '#aviso-mensagem')).toContainText('Decisão registrada');

	// All three are in the history, by this reviewer.
	if (isPhone(info)) await tab(page, 'Carros').click();
	await expect(page.locator('#tabela-historico tr', { hasText: `revisao${race.number}` })).toHaveCount(3);
});

test('another reviewer decides the open flag', async ({ page, browser }, info) => {
	const race = new Race(page, raceFor(info, 2));
	await openReview(page, race);
	const other = await browser.newContext({ viewport: { width: 1366, height: 768 }, locale: 'pt-BR', timezoneId: 'America/Sao_Paulo' });
	const otherPage = await other.newPage();
	otherPage.on('dialog', (question) => question.accept());
	await openReview(otherPage, race);

	await flagOf(page, 8).click();
	const count = decisions(page).getByRole('button', { name: /Contar esta passagem/ });
	await expect(count).toBeEnabled({ timeout: 15000 });
	const place = await placeOnScreen(count);

	await otherPage.locator('#fila-abertos .item-fila', { hasText: 'carro 8' }).click();
	const theirs = otherPage.locator('.botoes-decisao').getByRole('button', { name: /Contar esta passagem/ });
	await expect(theirs).toBeEnabled({ timeout: 15000 });
	await theirs.click();
	await expect(otherPage.locator('#aviso-mensagem')).toContainText('Decisão registrada');

	// What happened is still said once the timeline has loaded and more cars
	// have passed: the reviewer may have been looking elsewhere.
	const staysGone = async () => {
		const panel = page.locator('#painel-detalhe');
		await expect(panel).toContainText('Este alerta não existe mais', { timeout: 15000 });
		await raceGoesOn(page, info, race, [1, 5], 7);
		expect(await panel.textContent()).toContain('Este alerta não existe mais');
	};
	if (!isPhone(info)) {
		await staysGone();
		await other.close();
		return;
	}
	// On the phone the button is still there, in the same place, and does nothing.
	const line = page.locator('#rodape-linha');
	await expect(line).toContainText('Este alerta já foi resolvido', { timeout: 15000 });
	expect(await placeOnScreen(count)).toEqual(place);
	await expect(page.locator('#barra-decisao')).toHaveJSProperty('inert', true);
	await picture(page, info, 'detalhe-resolvido');
	// In the queue it stays in its place, in grey; asking for the list takes it out.
	await line.getByRole('button', { name: 'Atualizar' }).click();
	await staysGone();

	await tab(page, 'Alertas').click();
	const second = otherPage.locator('#fila-abertos .item-fila', { hasText: 'carro 10' });
	await second.click();
	const theirSecond = otherPage.locator('.botoes-decisao').getByRole('button', { name: /Anular registro/ });
	await expect(theirSecond).toBeEnabled({ timeout: 15000 });
	const last = await flags(page).last().getAttribute('data-alerta');
	await heldStill(page, `[data-alerta="${last}"]`, async () => {
		await theirSecond.click();
		await expect(flagOf(page, 10)).toContainText('Resolvido', { timeout: 15000 });
	});
	await expect(flagOf(page, 10)).toBeDisabled();
	await picture(page, info, 'alertas-resolvido');
	await page.locator('#fila-parada').getByRole('button').click();
	await expect(flagOf(page, 10)).toHaveCount(0);
	await other.close();
});

test('the car table while cars pass', async ({ page }, info) => {
	const race = new Race(page, raceFor(info, 3));
	await openReview(page, race);
	if (isPhone(info)) await tab(page, 'Carros').click();
	const cars = () => page.locator('#tabela-carros tbody td.carro').allTextContents();
	const header = (name: string) => page.locator('#tabela-carros').getByRole('button', { name: new RegExp(`^${name}`) });

	// Sorted by the last pass, the car that has not passed for longest is on top, until it passes.
	await header('Última passagem').click();
	await expect(page.locator('#tabela-carros th[aria-sort]')).toContainText('Última passagem');
	const before = await cars();
	const passing = 14;
	expect(before[0]).toBe(String(passing));
	const lapsBefore = await lapsOf(page, passing);
	await race.pass([passing]);
	await expect.poll(() => lapsOf(page, passing), { timeout: 20000 }).toBe(lapsBefore + 1);
	if (isPhone(info)) {
		expect(await cars(), 'the numbers changed, the order did not').toEqual(before);
		await page.locator('#carros-parados').getByRole('button', { name: 'Reordenar' }).click();
	}
	await expect.poll(async () => (await cars())[0]).not.toBe(String(passing));
	await page.locator('#tabela-carros').scrollIntoViewIfNeeded();
	await picture(page, info, 'carros');

	// Every value under the middle of its header, except the words.
	const alignment = await page.locator('#tabela-carros tbody tr').first().locator('td').evaluateAll((cells) =>
		cells.map((cell) => [cell.className.split(' ').find((name) => ['equipe', 'avisos'].includes(name)) ?? 'other', getComputedStyle(cell).textAlign])
	);
	for (const [column, side] of alignment) expect(side, column).toBe(column === 'other' ? 'center' : 'left');

	if (!isPhone(info)) return;
	await expectNoSidewaysScroll(page);

	// The table slides in its own frame, and the car's number stays in sight.
	const frame = page.locator('.rolagem', { has: page.locator('#tabela-carros') });
	await frame.evaluate((box) => (box.scrollLeft = box.scrollWidth));
	const number = page.locator('#tabela-carros tbody td.carro').first();
	const [numberBox, frameBox] = [await placeOnScreen(number), await placeOnScreen(frame)];
	expect(Math.abs(numberBox.left - frameBox.left)).toBeLessThan(2);
	await picture(page, info, 'carros-de-lado');

	// What a computer reads in a tooltip opens with a tap, and does not open the car.
	await page.locator('#tabela-carros tbody tr').first().locator('td.num').last().click();
	await expect(page.locator('#dica')).toBeVisible();
	await picture(page, info, 'dica');
	await page.locator('#dica').getByRole('button', { name: /Abrir o carro/ }).click();
	await expect(page.locator('#painel-detalhe h2')).toContainText('Carro 13');
	await expect(page.locator('#dica')).toBeHidden();

	// A row's number opens the car right away.
	await tab(page, 'Carros').click();
	await number.click();
	await expect(page.locator('#painel-detalhe h2')).toContainText('Carro');
	await picture(page, info, 'carro');
	expect(await smallButtons(page, '.revisao-zonas .zona-alerta')).toEqual([]);

	// Everything that does not fit is one tap away.
	await page.locator('#tira').click();
	await expect(page.locator('#barra-estado')).toBeVisible();
	await expect(page.locator('#situacao').getByRole('link', { name: 'Fontes e configurações' })).toBeVisible();
	await expectNoSidewaysScroll(page);
	await picture(page, info, 'situacao');
	await page.locator('#tira').click();
	await expect(page.locator('#barra-estado')).toBeHidden();
	expect(await smallButtons(page, '.revisao-abas')).toEqual([]);

	// Race control, a page of its own.
	await tab(page, 'Corrida').click();
	await expect(page.getByRole('button', { name: 'Bandeira vermelha' })).toBeVisible();
	await expectNoSidewaysScroll(page);
	expect(await smallButtons(page, '.contagem-bloco')).toEqual([]);
	await picture(page, info, 'corrida');
	page.on('dialog', (question) => question.accept());
	await page.getByRole('button', { name: 'Bandeira vermelha' }).click();
	const event = page.locator('.contagem-cartoes tr', { hasText: 'Bandeira vermelha' });
	await event.scrollIntoViewIfNeeded();
	await expect(event.getByRole('button', { name: 'Cancelar' })).toBeInViewport();
	await picture(page, info, 'corrida-ocorrencias');
	await event.getByRole('button', { name: 'Cancelar' }).click();
	await expect(page.locator('.estado-corrida')).toHaveText('Corrida em andamento');
});

/*
 * What each counter saw of a car is a sum that gives the car's official
 * passes, and a click on it says which laps are missing. A third counter who
 * types a pass a few seconds late saw it: no miss, and no flag. The words in
 * the cells come and go during the race, and no column moves with them.
 */
test('the sum of each counter gives the official passes', async ({ page }, info) => {
	const race = new Race(page, sumsRace(info));
	await openReview(page, race);
	if (isPhone(info)) await tab(page, 'Carros').click();
	const row = (car: number) => page.locator(`#tabela-carros tr[data-carro="${car}"]`);
	const cell = (car: number, counter: number) => row(car).locator('button.conta').nth(counter - 1);
	const passesOf = async (car: number) => Number((await row(car).locator('.passagens').textContent())?.match(/^(\d+) passagens = \d+ voltas \+ a passagem zero$/)?.[1]);
	const flagsBefore = await openFlags(page, info);
	const columns = await watchColumns(page);

	// Counter 3 misses car 5, and types car 13 six seconds after the others.
	// The two are more than 20 s apart: closer, the 13 might be that 5 typed
	// wrong, and the page would ask.
	const before = { five: await passesOf(5), thirteen: await passesOf(13) };
	await race.pass([5], [0, 1], 33);
	await race.pass([13], [0, 1], 10);
	await race.pass([13], [2], 4);
	await expect(cell(5, 3)).toHaveText(`${before.five} + 1 perdida = ${before.five + 1}`, { timeout: 20000 });
	await expect(cell(5, 1)).toHaveText(String(before.five + 1));
	await expect(cell(13, 3)).toHaveText(String(before.thirteen + 1), { timeout: 20000 });
	expect(await passesOf(13)).toBe(before.thirteen + 1);
	expect(await openFlags(page, info), 'the late entry is no flag').toBe(flagsBefore);

	// The click opens the laps and times, does not open the car, and stays
	// while the race goes on.
	const detail = page.locator('#conta-aberta');
	await cell(5, 3).click();
	await expect(detail).toContainText(new RegExp(`Contagem 3, carro 5: viu ${before.five} de ${before.five + 1} passagens`));
	// (Any hour: late in a long run of the tests the race is over an hour old.)
	await expect(detail).toContainText(/1 perdida: volta \d+ \(\d:\d\d:\d\d\)/);
	await expect(row(5)).not.toHaveClass(/selecionado/);
	await race.pass([1]);
	await expect.poll(() => passesOf(1), { timeout: 20000 }).toBeGreaterThan(before.five);
	await expect(detail).toBeVisible();
	await cell(5, 3).scrollIntoViewIfNeeded();
	await picture(page, info, 'soma-aberta');
	if (isPhone(info)) {
		await expectNoSidewaysScroll(page);
		expect(await smallButtons(page, '#tabela-carros tbody')).toEqual([]);
		// The words are in view although the table is wider than the screen.
		const text = await placeOnScreen(detail.locator('.conta-texto'));
		expect(text.left).toBeGreaterThanOrEqual(0);
		expect(text.left + text.width).toBeLessThanOrEqual(360);
	}
	await cell(5, 3).click();
	await expect(detail).toHaveCount(0);

	// A pass a reviewer adds, that no counter saw, is said on the row.
	page.on('dialog', (question) => question.accept());
	await row(7).locator('td.carro').click();
	const form = page.locator('#painel-detalhe form.acao-manual', { hasText: 'Adicionar passagem' });
	await form.getByLabel('tempo de prova').fill('0:44:55');
	await form.getByRole('button', { name: 'Adicionar' }).click();
	if (isPhone(info)) await tab(page, 'Carros').click();
	await expect(row(7).locator('.sem-contador')).toHaveText(/^Passagem que nenhum contador viu: adicionada pelo revisor \(volta \d+, 0:44:55\)$/, { timeout: 20000 });
	await expect(cell(7, 1)).toContainText('+ 1 só do revisor =');
	await row(7).locator('.sem-contador').scrollIntoViewIfNeeded();
	await picture(page, info, 'soma-do-revisor');

	// "14" became "13 + 1 perdida = 14", a row opened and closed, and a long
	// warning came: a column is as wide as before, whatever is in it.
	expect(await columns(), 'the widths of the columns, every one there was').toHaveLength(1);
	// And with more words than a race ever puts in a cell, in every column.
	await row(5).locator('td').evaluateAll((cells) => cells.forEach((cell) => (cell.textContent = '52 + 12 perdidas + 11 aguardando envio '.repeat(3))));
	await page.evaluate(() => new Promise((next) => requestAnimationFrame(() => requestAnimationFrame(next))));
	expect(await columns(), 'the widths of the columns with long words').toHaveLength(1);
});

/*
 * The results of an ended event are official: a published value that differs
 * from the count is shown and not corrected, also in a phone's two lines. No
 * decision can be taken either, and the page says so.
 */
test('an ended event says what differs from the count', async ({ page }, info) => {
	await openReview(page, new Race(page, endedRace(info)));
	await expect(page.locator('#faixa-evento-terminado')).toContainText('terminou');
	const inFull = page.locator('#aviso-diferencas');
	await expect(inFull).toContainText('não corrigido: o evento já terminou');
	await expect(inFull).toContainText('BEST');
	await expect(page.locator('#barra-estado'), 'counted when the page was opened, not in an earlier run').toContainText('calculado agora');
	// The clock of a race that is over can be read: white on dark.
	const clock = page.locator('#barra-estado .relogio');
	await expect(clock).toHaveCSS('color', 'rgb(255, 255, 255)');
	await expect(clock).toHaveCSS('background-color', 'rgb(43, 47, 54)');
	if (!isPhone(info)) {
		await expect(inFull).toBeVisible();
		await picture(page, info, 'evento-terminado');
		return;
	}
	const notice = page.locator('#recado .recado-texto');
	await expect(notice).toContainText('Ele não foi corrigido.');
	expect(await notice.evaluate((text) => text.scrollHeight <= text.clientHeight + 1), 'the whole notice fits').toBe(true);
	await expectNoSidewaysScroll(page);
	await picture(page, info, 'evento-terminado');
	// The notice in full is one tap away, and comes and goes without moving the page.
	await expect(inFull).toBeHidden();
	const tabs = await placeOnScreen(page.locator('#abas'));
	await notice.click();
	await expect(inFull).toBeInViewport();
	await picture(page, info, 'evento-terminado-situacao');
	await page.locator('#tira').click();
	await expect(inFull).toBeHidden();
	expect(await placeOnScreen(page.locator('#abas'))).toEqual(tabs);
});

/*
 * Nearly all the cars became late together: the page asks whether the track
 * changed. The question waits ten minutes at most, so on a phone it must be
 * in the line of notices, and its answers one tap away, under a finger that
 * finds them where they were.
 */
test('all the cars late together: did the track change?', async ({ page }, info) => {
	const race = new Race(page, startedRace(info));
	// Laps of 220 s until 400 s ago, and nothing since: everybody is late.
	// One pass that only one counter saw, for the queue to have a flag.
	const cars = [1, 2, 3, 4, 5, 6, 7, 8, 10, 11, 12, 13, 14];
	for (let lap = 9; lap >= 0; lap--) {
		const secondsAgo = 400 + 220 * lap;
		await race.pass(lap === 4 ? cars.filter((car) => car !== 8) : cars, [0, 1, 2], secondsAgo);
		if (lap === 4) await race.pass([8], [0], secondsAgo);
	}
	await openReview(page, race);

	const inFull = page.locator('#aviso-pista');
	const line = page.locator('#recado .recado-texto');
	const wholeLineFits = () => line.evaluate((text) => text.scrollHeight <= text.clientHeight + 1);
	await expect(inFull).toContainText('A pista mudou?', { timeout: 20000 });
	await expect(page.locator('#tabela-carros tr[data-carro="14"]'), 'held while nobody answers').toHaveClass(/status-correndo/);

	if (isPhone(info)) {
		await expect(line).toContainText('A pista mudou? Toque para responder.');
		expect(await wholeLineFits(), 'the whole question fits').toBe(true);
		await expect(inFull).toBeHidden();
		await expectNoSidewaysScroll(page);
		await picture(page, info, 'pista-pergunta');
		await line.click();
		expect(await smallButtons(page, '#aviso-pista')).toEqual([]);
	}
	await expect(inFull).toBeInViewport({ ratio: 1 });
	await picture(page, info, 'pista-respostas');
	const laps = await lapsOf(page, 5);
	await heldStill(page, '#aviso-pista button', async () => {
		await race.pass([5]);
		await expect.poll(() => lapsOf(page, 5), { timeout: 20000 }).toBe(laps + 1);
	});

	// It comes and goes by itself, so it must not move what the mouse is about
	// to press. Hidden and shown here by hand: the race would need minutes.
	if (!isPhone(info)) {
		await flagOf(page, 8).click();
		await expect(decisions(page).getByRole('button', { name: /Contar esta passagem/ })).toBeEnabled({ timeout: 15000 });
		await heldStill(page, '.botoes-decisao button', () =>
			inFull.evaluate(async (notice) => {
				const nextFrame = () => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
				notice.classList.add('oculto');
				await nextFrame();
				notice.classList.remove('oculto');
				await nextFrame();
			})
		);
		await expect(inFull).toBeInViewport({ ratio: 1 });
		await picture(page, info, 'pista-com-alerta');
	}

	// Nothing is stored before the best laps that would change were shown.
	await inFull.getByRole('button', { name: 'Mudança de pista' }).click();
	const question = page.locator('.contagem-pergunta');
	await expect(question).toContainText('Nada foi alterado ainda');
	await expect(question).toContainText('O número de voltas não muda para nenhum carro');
	await expectNoSidewaysScroll(page);
	if (isPhone(info)) expect(await smallButtons(page, '.contagem-pergunta')).toEqual([]);
	await picture(page, info, 'pista-confirmar');
	await question.getByRole('button', { name: 'Confirmar' }).click();

	// Back on this page, which now says why nobody shows as late.
	await expect(page).toHaveURL(/contagem_revisao/);
	await expect(inFull).toContainText('aprendendo o ritmo novo', { timeout: 20000 });
	await expect(inFull.getByRole('button', { name: 'Não mudou', includeHidden: true })).toBeHidden();
	if (isPhone(info)) {
		await expect(line).toContainText('aprendendo o ritmo novo');
		expect(await wholeLineFits(), 'the whole notice fits').toBe(true);
	}
	await picture(page, info, 'pista-aprendendo');
});
