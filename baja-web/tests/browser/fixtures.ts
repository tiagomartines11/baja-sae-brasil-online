/**
 * What every browser test gets for free.
 *
 * Import `test` and `expect` from here, not from Playwright. Then, besides
 * what the test itself says, it also fails when:
 *
 *  1. ANYTHING MOVED BY ITSELF. The browser measures "layout shift": elements
 *     that change place without the person having just pressed something. A
 *     judge about to press "Salvar" must not find another button there. The
 *     score has to be exactly zero.
 *     "Just" is half a second, for the browser. Where a slow server's answer
 *     to a press may move something later than that, say so: movesOnly().
 *
 *  2. THE BROWSER REFUSED SOMETHING because of the Content-Security-Policy.
 *     The page may look fine and still have a piece that never works.
 *
 *  3. A SCRIPT CRASHED. An error nobody caught.
 *
 * All three are watched on every page of the app the test opens, one after the
 * other or in several windows, and not only on the last one.
 */
import { expect, test as base, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { sites, type SiteOption } from './sites.ts';

/** What went wrong by itself. A test that causes one on purpose empties the list. */
export interface Problems {
	moved: string[];
	refused: string[];
	crashed: string[];
}

declare global {
	interface Window {
		/** Hands a problem from the page to the test. */
		__report: (kind: 'moved' | 'refused', what: string) => void;
	}
}

/** The sites made here. The forum and the judge area are not what is tested. */
const OUR_SITES = Object.values(sites).map(({ address }) => address);
const isOurs = (url: string | undefined) => url !== undefined && OUR_SITES.includes(URL.parse(url)?.origin ?? '');

/** Runs inside every page, before any of its own scripts. */
function watchThePage(ourSites: string[]) {
	if (!ourSites.includes(location.origin)) return;
	new PerformanceObserver((list) => {
		for (const entry of list.getEntries()) {
			const shift = entry as PerformanceEntry & {
				value: number;
				hadRecentInput: boolean;
				sources: { node: Node | null; previousRect: DOMRectReadOnly; currentRect: DOMRectReadOnly }[];
			};
			// Within half a second of a press, movement is an answer to it.
			if (shift.hadRecentInput) continue;
			const place = (r: DOMRectReadOnly) => [r.x, r.y, r.width, r.height].map(Math.round).join(' ');
			const moved = shift.sources.map(
				({ node, previousRect, currentRect }) =>
					`[${place(previousRect)} -> ${place(currentRect)}] ${node instanceof Element ? node.outerHTML.slice(0, 120) : String(node?.textContent).slice(0, 80)}`
			);
			window.__report('moved', `${location.pathname}: ${shift.value} ${moved.join(' | ')}`);
		}
	}).observe({ type: 'layout-shift', buffered: true });
	document.addEventListener('securitypolicyviolation', (event) => {
		window.__report('refused', `${location.pathname}: ${event.violatedDirective} ${event.blockedURI}`);
	});
}

/** Gives the browser two frames: time to report the last movement. */
async function waitForReports(context: BrowserContext) {
	for (const page of context.pages()) {
		if (!isOurs(page.url())) continue;
		await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
	}
}

/**
 * Makes fill() count as typing.
 *
 * It writes the text with no key pressed. When the page answers, by filtering a
 * list for example, the browser finds that things moved with nobody pressing
 * anything, unless a click came less than half a second before: the test then
 * passes on a fast computer only. So a key that writes nothing goes first.
 */
function makeFillPressAKey(anyLocator: Locator) {
	const locators = Object.getPrototypeOf(anyLocator) as Locator;
	const fill = locators.fill;
	locators.fill = async function (this: Locator, ...text: Parameters<Locator['fill']>) {
		await this.press('Shift', { timeout: text[1]?.timeout });
		return fill.apply(this, text);
	};
}

export const test = base.extend<{ problems: Problems } & SiteOption, { fillPressesAKey: void }>({
	// Once for each of Playwright's processes, before its first test.
	fillPressesAKey: [
		async ({ browser }, use) => {
			const page = await browser.newPage();
			makeFillPressAKey(page.locator('html'));
			await page.close();
			await use();
		},
		{ scope: 'worker', auto: true }
	],

	// Which site this run is about; playwright.config.ts says it.
	site: [sites.baja, { option: true }],

	// auto: watches every test, also one that does not ask for it.
	problems: [
		async ({ context }, use) => {
			const problems: Problems = { moved: [], refused: [], crashed: [] };
			context.on('weberror', (event) => {
				if (isOurs(event.page()?.url())) problems.crashed.push(String(event.error()));
			});
			await context.exposeBinding('__report', (_source, kind: 'moved' | 'refused', what: string) => {
				problems[kind].push(what);
			});
			await context.addInitScript(watchThePage, OUR_SITES);

			await use(problems);

			await waitForReports(context);
			expect(problems.moved, 'something on the page moved by itself').toEqual([]);
			expect(problems.refused, 'refused by the Content-Security-Policy').toEqual([]);
			expect(problems.crashed, 'a script crashed').toEqual([]);
		},
		{ auto: true }
	]
});

/**
 * Does something whose answer may move one element, however late it comes, and
 * accepts that movement alone. `act` ends when the answer is on the screen.
 *
 *     await movesOnly(page, problems, '<details>', async () => {
 *         await button.click();
 *         await expect(page.getByText('Ligadas')).toBeVisible();
 *     });
 *
 * Only for what the person asked for with a press. Any other element that
 * moves meanwhile, and this one before or after, still fails the test.
 *
 * @param element how its HTML starts
 */
export async function movesOnly(page: Page, problems: Problems, element: string, act: () => Promise<void>) {
	await waitForReports(page.context());
	const before = problems.moved.length;
	await act();
	await waitForReports(page.context());
	const meanwhile = problems.moved.splice(before);
	// "/page: 0.04 [from -> to] <html> | [from -> to] <html>"
	const elementsOf = (report: string) => report.split(/\[[-0-9 ]+ -> [-0-9 ]+\] /).slice(1);
	problems.moved.push(...meanwhile.filter((report) => elementsOf(report).length === 0 || !elementsOf(report).every((html) => html.startsWith(element))));
}

/**
 * From here on every answer of the server to this page takes longer than the
 * half second in which the browser forgives what moves. With quick answers a
 * test misses what jumps for somebody with a slow connection.
 */
export async function slowServer(page: Page) {
	await page.route('**/api/**', async (route) => {
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
}

// ---- Logging in -----------------------------------------------------------

/** Everybody in the development database has this password. It exists nowhere else. */
export const PASSWORD = '123456';

/** Fills in the login form that is on the screen and sends it. */
export async function fillLogin(page: Page, username: string, password = PASSWORD, rememberMe = false) {
	await page.getByLabel('Usuário').fill(username);
	await page.getByLabel('Senha', { exact: true }).fill(password);
	if (rememberMe) await page.getByLabel('Lembrar-me neste aparelho').check();
	await page.locator('main').getByRole('button', { name: 'Entrar' }).click();
}

/** Logs in the way a person does and waits for the front page. */
export async function logIn(page: Page, username: string, rememberMe = false) {
	await page.goto('/entrar');
	await fillLogin(page, username, PASSWORD, rememberMe);
	await expect(page).toHaveURL('/');
	await expect(page.getByRole('heading', { name: 'Início' })).toBeVisible();
	await expectLoggedInAs(page, username);
}

/** The name at the right end of the bar. */
export async function expectLoggedInAs(page: Page, username: string) {
	await expect(page.locator('.account .name')).toHaveText(username);
}

/**
 * Ends the session the way time does: the browser still has its cookie, but
 * the forum has thrown the session away. A made-up session number does the
 * same. (Deleting the cookie would not: phpBB then ignores "Lembrar-me" too.)
 */
export async function endSession(context: BrowserContext) {
	const cookies = (await context.cookies()).filter((cookie) => cookie.name.endsWith('_sid'));
	expect(cookies.length, 'the forum has a session cookie').toBeGreaterThan(0);
	await context.addCookies(cookies.map((cookie) => ({ ...cookie, value: '0'.repeat(32) })));
}

// ---- The bar at the top ---------------------------------------------------

/**
 * Where each piece of the bar is, from left to right: the logo, the sections
 * that are shown, the menu button and the account.
 */
export function barPlaces(page: Page) {
	return page.locator('.bar-inner').evaluate((bar) => {
		const pieces = bar.querySelectorAll('.brand, :scope > .sections a, .opener, .account');
		return [...pieces]
			.map((piece) => piece.getBoundingClientRect())
			.filter((place) => place.width > 0)
			.map(({ left, right }) => ({ left, right }));
	});
}

/**
 * Gives the window another width. The page is left first: a page rearranges
 * itself for the new width, which would count as something that moved.
 */
export async function resizeWindow(page: Page, width: number, height = 700) {
	await page.goto('about:blank');
	await page.setViewportSize({ width, height });
}

/**
 * Fails when the bar does not fit in the window: a piece over the one beside
 * it, or past the right end, where the page would slide sideways.
 */
export async function expectBarFits(page: Page) {
	const places = await barPlaces(page);
	const width = page.viewportSize()!.width;
	expect(places.length).toBeGreaterThanOrEqual(2);
	for (let i = 1; i < places.length; i++) {
		expect(places[i].left, `piece ${i + 1} of the bar starts after the one before it, ${width}px wide`).toBeGreaterThanOrEqual(places[i - 1].right);
	}
	const end = await page.locator('.bar-inner').evaluate((bar) => bar.getBoundingClientRect().right - parseFloat(getComputedStyle(bar).paddingRight));
	expect(places.at(-1)!.right, `the bar ends inside a window ${width}px wide`).toBeLessThanOrEqual(end + 0.5);
}

export { expect };
