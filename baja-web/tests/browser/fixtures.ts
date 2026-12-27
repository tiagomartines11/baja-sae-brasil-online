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
 *
 *  2. THE BROWSER REFUSED SOMETHING because of the Content-Security-Policy.
 *     The page may look fine and still have a piece that never works.
 *
 *  3. A SCRIPT CRASHED. An error nobody caught.
 *
 * All three are watched on every page of the app the test opens, one after the
 * other or in several windows, and not only on the last one.
 */
import { expect, test as base, type BrowserContext, type Page } from '@playwright/test';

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

/** Runs inside every page, before any of its own scripts. */
function watchThePage() {
	// The forum and the judge area are not what is tested here.
	if (!location.hostname.startsWith('app.')) return;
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
		if (!page.url().startsWith('http://app.')) continue;
		await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
	}
}

export const test = base.extend<{ problems: Problems }>({
	// auto: watches every test, also one that does not ask for it.
	problems: [
		async ({ context }, use) => {
			const problems: Problems = { moved: [], refused: [], crashed: [] };
			context.on('weberror', (event) => {
				if (event.page()?.url().startsWith('http://app.')) problems.crashed.push(String(event.error()));
			});
			await context.exposeBinding('__report', (_source, kind: 'moved' | 'refused', what: string) => {
				problems[kind].push(what);
			});
			await context.addInitScript(watchThePage);

			await use(problems);

			await waitForReports(context);
			expect(problems.moved, 'something on the page moved by itself').toEqual([]);
			expect(problems.refused, 'refused by the Content-Security-Policy').toEqual([]);
			expect(problems.crashed, 'a script crashed').toEqual([]);
		},
		{ auto: true }
	]
});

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

export { expect };
