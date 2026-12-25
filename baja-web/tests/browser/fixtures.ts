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
 */
import { expect, test as base, type Page } from '@playwright/test';

interface Shift {
	score: number;
	moved: string[];
}

declare global {
	interface Window {
		__shifts: Shift[];
		__refused: string[];
	}
}

/** Runs inside the page, before any of its own scripts. */
function watchThePage() {
	window.__shifts = [];
	window.__refused = [];
	new PerformanceObserver((list) => {
		for (const entry of list.getEntries()) {
			const shift = entry as PerformanceEntry & {
				value: number;
				hadRecentInput: boolean;
				sources: { node: Node | null }[];
			};
			// Within half a second of a press, movement is an answer to it.
			if (shift.hadRecentInput) continue;
			window.__shifts.push({
				score: shift.value,
				moved: shift.sources.map(({ node }) =>
					node instanceof Element ? node.outerHTML.slice(0, 120) : String(node?.textContent).slice(0, 80)
				)
			});
		}
	}).observe({ type: 'layout-shift', buffered: true });
	document.addEventListener('securitypolicyviolation', (event) => {
		window.__refused.push(`${event.violatedDirective}: ${event.blockedURI}`);
	});
}

/** Fails if anything moved by itself on the page as it is now. */
export async function expectNothingMoved(page: Page) {
	// Two frames: gives the browser time to report the last movement.
	await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
	expect(await page.evaluate(() => window.__shifts), 'something on the page moved by itself').toEqual([]);
}

export const test = base.extend({
	page: async ({ page }, use) => {
		const crashes: string[] = [];
		page.on('pageerror', (error) => crashes.push(String(error)));
		await page.addInitScript(watchThePage);

		await use(page);

		if (page.url().startsWith('http://app.')) {
			await expectNothingMoved(page);
			expect(await page.evaluate(() => window.__refused), 'refused by the Content-Security-Policy').toEqual([]);
		}
		expect(crashes, 'a script crashed').toEqual([]);
	}
});

export { expect };
