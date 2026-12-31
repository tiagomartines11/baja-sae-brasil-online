/*
 * The results page, in a real browser, with the development database.
 *
 * Anybody can open this page, without logging in. It is the page an audience
 * keeps open on their phones during an event.
 *
 * Every test here runs on each site, with what sites.ts says about it.
 */
import { expect, expectBarFits, resizeWindow, test } from './fixtures';
import type { SiteUnderTest } from './sites.ts';

const tableAddress = (site: SiteUnderTest) => `${site.results}?evt=${site.event}&r=${site.overall}`;

test('a visitor finds the results from the front page', async ({ page, site, isMobile }) => {
	await page.goto('/');
	// On some sites the results are the front page. On the others the link is
	// in the bar; a phone has no room for it there, so it is in the menu.
	if (site.results !== '/') {
		if (isMobile) await page.getByRole('button', { name: 'Menu', exact: true }).click();
		await page.getByRole('link', { name: 'Resultados', exact: true }).click();
	}
	await expect(page).toHaveURL(site.results);
	await expect(page.getByRole('heading', { level: 1 })).not.toBeEmpty();
	await expect(page.getByRole('table').first()).toBeVisible();
});

test('a table shows every column the API sends, on a phone too', async ({ page, request, site }) => {
	// The situation: 9 or more columns do not fit on a phone. Hiding some
	// would hide results, so the table slides sideways instead.
	const answer = await request.get(`/api/resultados/resultado.php?evt=${site.event}&id=${site.overall}&display=1`);
	const { columns, rows } = await answer.json();

	await page.goto(tableAddress(site));
	const table = page.getByRole('table').first();
	await expect(table.locator('tbody tr')).toHaveCount(rows.length);
	await expect(table.locator('thead').first().locator('th')).toHaveCount(columns.length);

	// The last column can really be reached, not only found in the page's code.
	const lastHeader = table.locator('thead').first().locator('th').last();
	await lastHeader.scrollIntoViewIfNeeded();
	await expect(lastHeader).toBeInViewport();
});

test('nothing moves while the data is on its way, however slow the connection', async ({ page, site }) => {
	// The placeholders shown while loading must have the size of what replaces
	// them. Each answer is held back, so that every loading state is really
	// drawn. The check itself is in fixtures.ts and runs after each test.
	await page.route('**/api/resultados/**', async (route) => {
		await new Promise((done) => setTimeout(done, 400));
		await route.continue();
	});
	await page.goto(tableAddress(site));
	await expect(page.getByRole('table').first()).toBeVisible();
});

test('nothing moves when the event arrives, however long its name and its place', async ({ page, site, isMobile }) => {
	const words = 'Competição de Nome Muito Comprido, ';
	// The situations: the event as it is; one with texts longer than any so far; one with almost none.
	const events = [{}, { name: words.repeat(5), dates: '28 de setembro a 2 de outubro de 2026', location: words.repeat(5) }, { name: 'Curta', dates: null, location: null }];
	let changes = {};
	// Each answer is asked for once and then repeated: the API takes 120 requests
	// a minute from one address, and the other tests need them.
	const answers = new Map<string, string>();
	await page.route('**/api/resultados/**', async (route) => {
		const address = route.request().url();
		if (!answers.has(address)) answers.set(address, await (await route.fetch()).text());
		const json = JSON.parse(answers.get(address)!);
		if (address.includes('/evento.php')) {
			Object.assign(json.event, changes);
			// Longer than 500 ms: for that long after a window changes size, the
			// browser does not report what moves.
			await new Promise((done) => setTimeout(done, 700));
		}
		await route.fulfill({ json });
	});
	for (const width of isMobile ? [320, 412] : [600, 768, 960, 1366]) {
		for (changes of events) {
			await resizeWindow(page, width);
			await page.goto(`${site.results}?evt=${site.event}`);
			await expect(page.getByRole('link', { name: 'Página do evento' })).toBeVisible();
			expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
		}
	}
});

test('without the results server, the page says so and does not stay blank', async ({ page, site }) => {
	await page.route('**/api/resultados/**', (route) => route.abort());
	await page.goto(tableAddress(site));
	await expect(page.getByRole('alert')).toContainText('Sem conexão com o servidor de resultados');
});

test('an event that does not exist gives a clear message', async ({ page, site }) => {
	await page.goto(`${site.results}?evt=99ZZ`);
	await expect(page.getByRole('alert')).toContainText('Este evento não existe');
});

test('an address that does not exist gives our own page, with a way out', async ({ page, site }) => {
	const response = await page.goto('/nada-aqui');
	expect(response?.status()).toBe(404);
	await expect(page.getByRole('alert')).toContainText('Esta página não existe');
	await page.getByRole('link', { name: 'Ver os resultados' }).click();
	await expect(page).toHaveURL(site.results);
});

test('the links to the other sites stay on this domain', async ({ page, site }) => {
	// The same files run in development, staging and production. A link with
	// the production address in it would take a tester to the real forum.
	await page.goto(site.results);
	await expect(page.locator('a', { hasText: 'Fórum' }).first()).toHaveAttribute('href', site.forum);
	// The certificates are Baja's: no other site may link to them.
	const certificates = page.locator('a', { hasText: 'Certificados' });
	if (site.certificates === null) await expect(certificates).toHaveCount(0);
	else await expect(certificates.first()).toHaveAttribute('href', site.certificates);
	// So are the notifications, in the menu's panel.
	await expect(page.locator('a', { hasText: 'Notificações' })).toHaveCount(site.program === 'BAJA' ? 1 : 0);
});

test('the bar fits in every window, also the narrowest', async ({ page, site, isMobile }) => {
	// 320px is the narrowest phone. The sections are in the bar from 720px up,
	// or from 840px on a site with an account in it (Baja), so that is where
	// it is fullest. The widths after it are where it stops
	// being tight. A bar that does not fit makes the whole page slide sideways.
	for (const width of isMobile ? [320, 360, 412] : [720, 768, 840, 1024]) {
		await resizeWindow(page, width);
		await page.goto(site.results);
		await expect(page.getByRole('heading', { level: 1 })).not.toBeEmpty();
		await expectBarFits(page);
	}
});

test('the chosen theme is kept for the next visit', async ({ page, site }) => {
	await page.goto(site.results);
	await page.getByRole('button', { name: 'Menu' }).click();
	await page.getByRole('button', { name: site.otherTheme.button }).click();
	await expect(page.locator('html')).toHaveAttribute('data-theme', site.otherTheme.value);
	await page.reload();
	await expect(page.locator('html')).toHaveAttribute('data-theme', site.otherTheme.value);
});

test('a script that is not ours does not run', async ({ page, problems, site }) => {
	// The situation: somebody manages to put a script into the page, for
	// example inside a team's name. The Content-Security-Policy is the last
	// line of defence: the browser itself must refuse to run it.
	await page.goto(site.results);
	const ran = await page.evaluate(() => {
		const script = document.createElement('script');
		script.textContent = 'window.attackerWasHere = true';
		document.body.append(script);
		return 'attackerWasHere' in window;
	});
	expect(ran).toBe(false);
	// This refusal is the point of the test, so it is not a problem to report.
	await expect.poll(() => problems.refused.length).toBe(1);
	problems.refused = [];
});

test('a site lists only the events of its own competition', async ({ page, request, site }) => {
	// The situation: both competitions are in the same database. Somebody who
	// follows Baja must not have to look among Fórmula's events, nor the reverse.
	const { events } = await (await request.get('/api/resultados/eventos.php')).json();
	expect(events.length).toBeGreaterThan(0);
	for (const { event } of events) expect(event.program.site, event.id).toBe(site.program);

	await page.goto(site.results);
	await expect(page.getByRole('table').first()).toBeVisible();
	await page.getByRole('button', { name: /Evento/ }).click();
	// The menu has those events, one button each, and no others.
	await expect(page.getByRole('dialog').locator('.group button')).toHaveCount(events.length);
});

test('an event of another competition is not shown, and the page says where it is', async ({ page, site }) => {
	// The situation: somebody pastes an event's code from one site into the
	// address of the other. Its numbers under the wrong logo would look like
	// that competition's results.
	await page.goto(`${site.results}?evt=${site.foreign.event}`);
	const message = page.locator('main');
	await expect(message).toContainText(site.foreign.message);
	await expect(page.getByRole('link', { name: site.foreign.link, exact: true })).toHaveAttribute('href', site.foreign.address);
	await expect(page.getByRole('table')).toHaveCount(0);
});

test('the tab says which result is open', async ({ page, site }) => {
	// The situation: somebody follows three results in three tabs. With only
	// "Resultados" on each, finding the right one means opening them all.
	for (const id of [site.overall, site.ofOneProva]) {
		await page.goto(`${site.results}?evt=${site.event}&r=${id}`);
		const name = page.getByRole('heading', { level: 2 }).first();
		await expect(name).not.toBeEmpty();
		await expect(page).toHaveTitle(new RegExp(`^${await name.textContent()} - Resultados - `));
	}
});

test('a closed prova says so, and when it last changed', async ({ page, site }) => {
	await page.goto(`${site.results}?evt=${site.event}&r=${site.ofOneProva}`);
	const heading = page.locator('.heading');
	await expect(heading).toContainText('Prova finalizada');
	await expect(heading).toContainText(/Última alteração: \d\d\/\d\d\/\d{4} às \d\d:\d\d/);
	// The event is over: these numbers are final.
	await expect(heading).not.toContainText('Sujeito a alterações');

	// The overall standings are made of many provas, so no state is theirs.
	await page.goto(tableAddress(site));
	await expect(page.getByRole('table').first()).toBeVisible();
	await expect(heading).not.toContainText('Prova finalizada');
	await expect(heading).not.toContainText('Última alteração');
});

test('a result that was corrected says when, and another one of the same event does not', async ({ page, site, isMobile }) => {
	test.skip(site.program !== 'BAJA', 'The other site shows a demonstration, and says so.');
	// The test database has no correction, so one answer is changed on its way.
	const correctedAt = Date.UTC(2027, 3, 5, 15);
	await page.route(`**/api/resultados/resultado.php?*${site.ofOneProva}*`, async (route) => {
		const answer = await (await route.fetch()).json();
		await route.fulfill({ json: { ...answer, official: { version: 2, saved_at_ms: correctedAt, corrected_at_ms: correctedAt } } });
	});
	if (isMobile) await resizeWindow(page, 320);
	await page.goto(`${site.results}?evt=${site.event}&r=${site.ofOneProva}`);
	const line = page.getByText('Resultado oficial, corrigido em 05/04/2027', { exact: true });
	await expect(line).toBeVisible();
	expect(await line.evaluate((text) => text.scrollWidth <= text.clientWidth), 'none of it is cut off').toBe(true);

	await page.goto(tableAddress(site));
	await expect(page.getByText('Resultado oficial', { exact: true })).toBeVisible();
});

test('a prova going on shows its time, and that it may still change', async ({ page, site, isMobile }) => {
	// The situation: the middle of an event, with everything on at once: the
	// prova's time, hidden scores, and the warning. The test database has no
	// such moment, so the server's answers are changed on their way. They are
	// also slow, to see that the text finds its place free when it arrives.
	await page.route('**/api/resultados/evento.php?*', async (route) => {
		const answer = await (await route.fetch()).json();
		Object.assign(answer.status, { finished: false, spoilers_active: true });
		await route.fulfill({ json: answer });
	});
	await page.route('**/api/resultados/resultado.php?*', async (route) => {
		const answer = await (await route.fetch()).json();
		answer.spoilers_active = true;
		Object.assign(answer.prova_state, { status: 'partial', elapsed_ms: 85 * 60_000 });
		await new Promise((done) => setTimeout(done, 400));
		await route.fulfill({ json: answer });
	});
	if (isMobile) await resizeWindow(page, 320);
	await page.goto(`${site.results}?evt=${site.event}&r=${site.ofOneProva}`);
	const heading = page.locator('.heading');
	for (const text of ['Prova em andamento: 01:25', 'Pontuações ocultas até a premiação', /^Última alteração/, 'Sujeito a alterações']) {
		await expect(heading.getByText(text)).toBeVisible();
	}

	// Nothing hangs out of the block, over the line that comes after it.
	const hangsOut = await heading.evaluate((block) => {
		const end = block.getBoundingClientRect().bottom;
		return [...block.querySelectorAll('span')].filter((span) => span.getBoundingClientRect().bottom > end + 0.5).map((span) => span.textContent);
	});
	expect(hangsOut).toEqual([]);
});
