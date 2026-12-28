/*
 * The bracket of a tournament, in a real browser, on each site, on a phone and
 * on a computer.
 *
 * Two brackets are used:
 *  - a running one of 16 places, from the test database
 *    (baja-infra/tests/app-stack/running-tournaments.sql). Its first round is
 *    done but for match 8, between cars 6 and 11.
 *  - 26BR's, of 64 places and finished: a copy of what the API sends, handed to
 *    the page in place of the running one. So Fórmula's site is tried with a
 *    large bracket too.
 *
 * To make a result "arrive", a test changes the API's answer on its way to the
 * page: the page asks again every 5 seconds, as during an event.
 *
 * fixtures.ts also checks, after every test, that nothing moved by itself.
 */
import { readFileSync } from 'node:fs';
import type { Locator, Page, Route } from '@playwright/test';
import type { TournamentAnswer } from '../../src/lib/api/types.ts';
import { expect, resizeWindow, test } from './fixtures';
import type { SiteUnderTest } from './sites.ts';

const THEMES = ['light', 'dark'] as const;
const API = '**/api/resultados/torneio.php*';

const addressOf = ({ results, tournament }: SiteUnderTest, more = '') => `${results}?evt=${tournament.event}&r=${tournament.resultado}${more}`;
const seedBracket = (event: string): TournamentAnswer =>
	JSON.parse(readFileSync(new URL(`../../src/lib/screens/resultados/bracket-fixtures/${event}.json`, import.meta.url), 'utf8'));

const nav = (page: Page) => page.getByRole('navigation', { name: 'Fases' });
const tree = (page: Page) => page.getByRole('region', { name: /^Chave/ });
/** A round's list of matches, under its title. */
const matchesOf = (page: Page, title: string) => page.locator(`h3:text-is("${title}") + ol > li`);
/** Every place a car has on the page. */
const carButtons = (page: Page, name: string) => page.locator('.tournament button', { hasText: name });

async function open(page: Page, address: string) {
	await page.goto(address);
	await expect(nav(page)).toBeVisible();
	await page.evaluate(() => document.fonts.ready);
}

/**
 * The event and the list of events are asked from the server once, and then
 * given again from memory. The API allows 120 requests a minute from one
 * address, and all these tests have the same one. The bracket itself is what
 * is being tested: it always comes from the server, or from the test.
 */
const remembered = new Map<string, { status: number; body: string }>();
async function rememberAnswer(route: Route) {
	const url = route.request().url();
	if (!remembered.has(url)) {
		const response = await route.fetch();
		if (!response.ok()) return route.fulfill({ response });
		remembered.set(url, { status: response.status(), body: await response.text() });
	}
	await route.fulfill({ ...remembered.get(url)!, contentType: 'application/json' });
}

test.beforeEach(async ({ page }) => {
	await page.route(/\/api\/resultados\/(evento|eventos)\.php/, rememberAnswer);
});

/** Where every match of the page is, to compare before and after. */
const placesOfMatches = (page: Page) =>
	page.locator('.tournament li, .tournament h3, .tournament nav a').evaluateAll((all) =>
		all.map((one) => {
			const { x, y, width, height } = one.getBoundingClientRect();
			return [x, y, width, height].map(Math.round).join(' ');
		})
	);

/** The page itself never slides sideways; only the tree does, in its frame. */
async function expectPageDoesNotSlide(page: Page) {
	const { content, window } = await page.evaluate(() => ({ content: document.documentElement.scrollWidth, window: document.documentElement.clientWidth }));
	expect(content, 'the page is not wider than the window').toBeLessThanOrEqual(window);
}

async function expectFullyInside(inner: Locator, outer: Locator) {
	const [a, b] = [(await inner.boundingBox())!, (await outer.boundingBox())!];
	expect(a.x).toBeGreaterThanOrEqual(b.x - 0.5);
	expect(a.x + a.width).toBeLessThanOrEqual(b.x + b.width + 0.5);
}

test('a running tournament: the tree, the board and where each car will come from', async ({ page, request, site }) => {
	const answer = await (await request.get(`/api/resultados/torneio.php?evt=${site.tournament.event}&id=${site.tournament.resultado}`)).json();
	// The situation: spoilers are on. The order the bracket was made from comes
	// from scores that are still secret, so not even the API may send it.
	expect(answer.spoilers_active).toBe(true);
	expect(JSON.stringify(answer)).not.toMatch(/"seed":\d/);

	await open(page, addressOf(site));
	await expect(matchesOf(page, 'Quartas de final')).toHaveCount(4);
	await expect(matchesOf(page, 'Semifinais')).toHaveCount(2);
	await expect(matchesOf(page, 'Final')).toHaveCount(1);
	await expect(matchesOf(page, 'Disputa de 3º lugar')).toHaveCount(1);
	await expect(matchesOf(page, 'Quartas de final').nth(3)).toContainText(/Vencedor de Oitavas\s8/);
	await expect(matchesOf(page, 'Disputa de 3º lugar')).toContainText(/Perdedor de Semifinal\s1/);

	// 5 real matches; the 3 cars without an opponent are in a list apart.
	await expect(matchesOf(page, 'Oitavas de final')).toHaveCount(5);
	const passed = page.locator('details');
	await expect(passed.getByRole('button', { name: 'Tucano' })).toBeHidden();
	await passed.getByText('3 carros passaram direto').click();
	await expect(passed.getByRole('button', { name: 'Tucano' })).toBeVisible();

	// The links count the results and say which round is being raced.
	await expect(nav(page).getByRole('link', { name: /Oitavas/ })).toContainText('4 de 5 decididas, em disputa');
	// "Reordenar" is for tables. A bracket has nothing to put in order.
	await expect(page.getByText('Reordenar')).toHaveCount(0);
	await expectPageDoesNotSlide(page);
});

test('a result arrives while people read, and nothing changes place', async ({ page, site }) => {
	// The situation: match 8 ends. On the same refresh the winner gets its
	// tick, a long name fills an open place of the tree and the counts change.
	let isOver = false;
	await page.route(API, async (route) => {
		const response = await route.fetch();
		const answer: TournamentAnswer = await response.json();
		const all = answer.rounds.flatMap(({ matches }) => matches);
		const match = all.find(({ match_id }) => match_id === 8)!;
		match.slots[1].team!.short_name = 'Um Nome de Equipe Realmente Muito Comprido';
		if (isOver) {
			match.winner = 11;
			all.find(({ match_id }) => match_id === 12)!.slots[1] = match.slots[1];
			all.find(({ match_id }) => match_id === 13)!.slots[0].wins = 1;
		}
		await route.fulfill({ response, json: answer });
	});
	await open(page, addressOf(site));
	await page.getByText('3 carros passaram direto').click();
	await expect(page.locator('details[open]')).toBeVisible();
	const before = await placesOfMatches(page);

	isOver = true;
	await expect(matchesOf(page, 'Quartas de final').nth(3)).toContainText('Realmente Muito Comprido', { timeout: 15_000 });
	await expect(nav(page).getByRole('link', { name: /Oitavas/ })).toContainText('5 de 5');
	expect(await placesOfMatches(page)).toEqual(before);
	// The list somebody opened stays open.
	await expect(page.locator('details[open]')).toBeVisible();
	await expectPageDoesNotSlide(page);
});

test('the placings appear in the place kept for them when the final is decided', async ({ page, site }) => {
	// The situation: people wait for the end with the page open. Before the
	// last race the places are empty; then all four are filled at once.
	const finished = seedBracket('26BR');
	const beforeFinal = structuredClone(finished);
	const final = beforeFinal.rounds.find(({ round }) => round === 0)!.matches[0];
	final.winner = null;
	let isOver = false;
	await page.route(API, (route) => route.fulfill({ json: isOver ? finished : beforeFinal }));
	await open(page, addressOf(site));
	const placings = page.getByRole('list', { name: 'Classificação' }).getByRole('listitem');
	await expect(placings).toHaveText([/1º.*a definir/s, /2º.*a definir/s, /3º.*a definir/s, /4º.*a definir/s]);
	const before = await placesOfMatches(page);

	isOver = true;
	await expect(placings.first()).toContainText('Poli', { timeout: 15_000 });
	await expect(placings).toHaveText([/1º.*Poli/s, /2º.*Sinuelo/s, /3º.*Caraubaja/s, /4º.*Cactus/s]);
	expect(await placesOfMatches(page)).toEqual(before);
});

test('a bracket of 64 places can be read on any window, also the narrowest', async ({ page, site, isMobile }) => {
	await page.route(API, (route) => route.fulfill({ json: seedBracket('26BR') }));
	for (const width of isMobile ? [320, 360, 412] : [720, 960, 1366, 1920]) {
		await resizeWindow(page, width);
		await open(page, addressOf(site));
		await expect(matchesOf(page, '32 avos de final')).toHaveCount(6);
		await expect(matchesOf(page, '16 avos de final')).toHaveCount(16);
		await expect(page.getByText('26 carros passaram direto')).toBeVisible();
		await expectPageDoesNotSlide(page);

		// Every match is one line, and its two cars and the result are beside
		// each other: nothing covers anything.
		const overlaps = await page.locator('.matches .match').evaluateAll((rows) =>
			rows.flatMap((row) => {
				const [left, middle, right] = ['.side', '.middle', '.side.right'].map((piece) => row.querySelector(piece)!.getBoundingClientRect());
				return left.right <= middle.left + 0.5 && middle.right <= right.left + 0.5 && row.getBoundingClientRect().height <= 44 ? [] : [row.textContent];
			})
		);
		expect(overlaps, `at ${width}px`).toEqual([]);

		// Most names are whole. Under 4 letters visible, a cut name says nothing.
		const narrowest = await page.locator('.matches .team').evaluateAll((names) => Math.min(...names.filter((name) => name.scrollWidth > name.clientWidth).map((name) => name.clientWidth), 999));
		expect(narrowest, `a cut name at ${width}px`).toBeGreaterThan(50);

		// The final can be reached, sliding the tree only.
		const final = matchesOf(page, 'Final').first();
		await final.scrollIntoViewIfNeeded();
		await expectFullyInside(final, tree(page));
	}
});

test('the links lead to each round, also inside the tree', async ({ page, site }) => {
	await page.route(API, (route) => route.fulfill({ json: seedBracket('26BR') }));
	await open(page, addressOf(site));
	for (const [link, title] of [['32 avos', '32 avos de final'], ['Final', 'Final'], ['Quartas', 'Quartas de final']]) {
		await nav(page).getByRole('link', { name: new RegExp(`^${link}`) }).click();
		await expect(page.getByRole('heading', { name: title, exact: true })).toBeInViewport({ ratio: 1 });
	}
	// The address still names the event and the tournament.
	expect(new URL(page.url()).searchParams.get('r')).toBe(site.tournament.resultado);
});

test('pressing a car marks its whole way, and pressing it again removes the mark', async ({ page, site }) => {
	await page.route(API, (route) => route.fulfill({ json: seedBracket('26BR') }));
	await open(page, addressOf(site));
	// Car 7: listed as passed directly, then 5 matches, and 2nd place.
	const everyPlace = carButtons(page, 'Sinuelo');
	await expect(everyPlace).toHaveCount(7);
	const inBoard = matchesOf(page, 'Oitavas de final').getByRole('button', { name: /Sinuelo/ });
	await inBoard.click();
	await expect(page.locator('.tournament button[aria-pressed="true"]')).toHaveCount(7);
	// The lines of its two wins in the tree.
	await expect(page.locator('.marked-way')).toHaveCount(2);

	const bar = page.getByRole('group', { name: 'Carro marcado' });
	await expect(bar).toContainText('FAHOR');
	await expect(bar.getByRole('link', { name: 'Ver equipe' })).toHaveAttribute('href', `?evt=${site.tournament.event}&equipe=7`);

	await inBoard.click();
	await expect(page.locator('.tournament button[aria-pressed="true"]')).toHaveCount(0);
	await expect(bar).toHaveCount(0);
});

test('a name that is cut is shown whole when its car is pressed', async ({ page, site }) => {
	await resizeWindow(page, 320);
	await open(page, addressOf(site));
	const cut = matchesOf(page, 'Oitavas de final').getByText('Quero-Quero do Planalto');
	expect(await cut.evaluate((name) => name.scrollWidth > name.clientWidth)).toBe(true);
	await cut.click();
	const whole = page.getByRole('group', { name: 'Carro marcado' }).getByText('Quero-Quero do Planalto');
	expect(await whole.evaluate((name) => name.scrollWidth <= name.clientWidth)).toBe(true);
	await expectPageDoesNotSlide(page);
});

test('everything can be done with the keyboard alone', async ({ page, site }) => {
	await open(page, addressOf(site));
	// The order of the Tab key is the order of the rounds: from the first car
	// of the tree on, each press goes to the next car.
	const cars = page.locator('.tree button');
	await cars.first().focus();
	await page.keyboard.press('Tab');
	await expect(cars.nth(1)).toBeFocused();

	// Marking a car leads to the bar, which comes after all the other cars.
	await page.keyboard.press('Enter');
	const link = page.getByRole('link', { name: 'Ver equipe' });
	await expect(link).toBeFocused();
	// Esc removes the mark and goes back to where the person was.
	await page.keyboard.press('Escape');
	await expect(link).toHaveCount(0);
	await expect(cars.nth(1)).toBeFocused();

	// The list of cars without an opponent opens with Enter too.
	await page.locator('summary').focus();
	await page.keyboard.press('Enter');
	await expect(page.locator('details[open]')).toBeVisible();
});

test('a screen reader hears each match with its result', async ({ page, site }) => {
	// Colours, ticks and lines say nothing to somebody who cannot see them.
	await page.route(API, (route) => route.fulfill({ json: seedBracket('26BR') }));
	await open(page, addressOf(site));
	const final = matchesOf(page, 'Final');
	await expect(final.getByRole('button', { name: /^5\s*Poli\s*Poli\s*, 2 vitórias, venceu$/ })).toBeVisible();
	await expect(final.getByRole('button', { name: /^7\s*Sinuelo\s*FAHOR\s*, 0 vitórias, perdeu$/ })).toBeVisible();
	const oitavas = matchesOf(page, 'Oitavas de final').first();
	await expect(oitavas.getByRole('button', { name: /^6\s*Imperador.*, venceu$/s })).toBeVisible();
});

for (const theme of THEMES) {
	test(`the winner and the loser look different in the ${theme} theme`, async ({ page, site }) => {
		// The choice is kept under the site's own name (src/app.html).
		await page.addInitScript(([key, value]) => localStorage.setItem(key, value), [`${site.program.toLowerCase()}-theme`, theme]);
		await page.route(API, (route) => route.fulfill({ json: seedBracket('26BR') }));
		await open(page, addressOf(site));
		await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
		const colourOf = (selector: string) => page.locator(selector).first().evaluate((plate) => getComputedStyle(plate).backgroundColor);
		const colours = [await colourOf('.winner .plate'), await colourOf('.loser .plate'), await colourOf('.placings .plate')];
		expect(new Set(colours).size, colours.join(' ')).toBe(3);
	});
}

test('the page of a team lists its matches, and leads back to its way in the bracket', async ({ page, site }) => {
	// The situation: this event has only a tournament, and no table yet. The
	// team's page must still know who car 9 is.
	await page.goto(`${site.results}?evt=${site.tournament.event}&equipe=9`);
	await expect(page.getByRole('heading', { name: 'Quero-Quero do Planalto' })).toBeVisible();
	const matches = page.locator('section ol li');
	await expect(matches).toHaveText([/Oitavas.*Venceu.*Sabiá/s, /Quartas.*Venceu.*Tucano/s, /Semifinal.*A disputar.*Vencedor de Quartas\s2/s]);

	await page.getByRole('link', { name: 'Super Prime' }).last().click();
	await expect(page).toHaveURL(/destaque=9/);
	await expect(page.getByRole('group', { name: 'Carro marcado' })).toContainText('Quero-Quero do Planalto');
});
