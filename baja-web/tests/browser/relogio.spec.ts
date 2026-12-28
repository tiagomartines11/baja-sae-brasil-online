/*
 * The official clock, /relogio, in a real browser, on each site.
 *
 * When it asks the server and how wrong it may be are tested with an invented
 * time in src/lib/screens/relogio/clock.spec.ts, where hours pass at once. Here
 * the server is real, and what is looked at is the screen.
 */
import type { APIRequestContext, Page } from '@playwright/test';
import { expect, resizeWindow, test } from './fixtures';

const time = (page: Page) => page.getByRole('timer').locator('.visually-hidden');

/** Seconds since midnight in Brasília, by the server. */
async function serverSeconds(request: APIRequestContext) {
	const answer = await request.get('/api/hora');
	return Math.floor((await answer.json()).server_time_s - 3 * 3600) % 86400;
}

async function shownSeconds(page: Page) {
	const [hours, minutes, seconds] = (await time(page).innerText()).split(':').map(Number);
	return hours * 3600 + minutes * 60 + seconds;
}

test.describe('on a phone that is 5 hours wrong and thinks it is in Japan', () => {
	test.use({ timezoneId: 'Asia/Tokyo' });

	test("it shows Brasília's time by the server", async ({ page, request }) => {
		await page.addInitScript(() => {
			const right = Date.now;
			Date.now = () => right() + 5 * 3_600_000;
		});
		await page.goto('/relogio');
		await expect(time(page)).toHaveText(/^\d\d:\d\d:\d\d$/);
		await expect(page.getByRole('status')).toHaveText(/^± \d,\d s$/);
		const difference = (await shownSeconds(page)) - (await serverSeconds(request));
		// One second for the time the two questions take. 86400: midnight between them.
		expect(Math.min(Math.abs(difference), 86400 - Math.abs(difference))).toBeLessThanOrEqual(1);
	});
});

test('it goes on by itself, and asks the server only 5 times', async ({ page }) => {
	let questions = 0;
	page.on('request', (request) => {
		if (request.url().endsWith('/api/hora')) questions++;
	});
	await page.goto('/relogio');
	await expect(time(page)).toHaveText(/^\d/);
	const first = await time(page).innerText();
	await expect(time(page)).not.toHaveText(first);
	const second = await time(page).innerText();
	await expect(time(page)).not.toHaveText(second);
	expect(questions).toBe(5);
});

test("without signal it does not show the phone's own time", async ({ page }) => {
	await page.route('**/api/hora', (route) => route.abort());
	await page.goto('/relogio');
	await expect(page.getByRole('status')).toHaveText('Sem sinal. O relógio ainda não foi acertado.');
	await expect(time(page)).toHaveText('--:--:--');
});

test('it opens from the menu with the keyboard alone', async ({ page, site }) => {
	await page.goto(site.results);
	await page.getByRole('button', { name: 'Menu', exact: true }).focus();
	await page.keyboard.press('Enter');
	const link = page.getByRole('link', { name: 'Relógio Oficial', exact: true });
	for (let presses = 0; presses < 12; presses++) {
		if (await link.evaluate((element) => element === document.activeElement)) break;
		await page.keyboard.press('Tab');
	}
	await expect(link).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(page).toHaveURL('/relogio');
	await expect(page.getByRole('heading', { level: 1 })).toHaveText('Horário oficial de Brasília');
});

test('it fits in every window, and is large on a TV', async ({ page, isMobile }) => {
	const windows = isMobile ? [[320, 568], [412, 839], [839, 412]] : [[1366, 768], [1920, 1080]];
	for (const [width, height] of windows) {
		await resizeWindow(page, width, height);
		await page.goto('/relogio');
		await expect(time(page)).toHaveText(/^\d/);
		const size = await page.evaluate(() => {
			const figures = document.querySelector('.figures')!.getBoundingClientRect();
			return { left: figures.left, right: figures.right, height: figures.height, page: document.documentElement.scrollWidth };
		});
		expect(size.left).toBeGreaterThanOrEqual(0);
		expect(size.right).toBeLessThanOrEqual(width);
		expect(size.page).toBeLessThanOrEqual(width);
		if (width === 1920) expect(size.height).toBeGreaterThan(350);
	}
});
