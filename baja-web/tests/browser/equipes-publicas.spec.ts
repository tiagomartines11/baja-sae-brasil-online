/*
 * The public pages of the permanent teams, /equipes and /equipe, in a real
 * browser, on each site. Nobody logs in here: anybody may open them.
 *
 * The teams are invented (baja-php/tests/Support/teams-screens-world.php), and
 * sites.ts says which each site has. What the public may see is tested with
 * the database (PublicTeamsTest.php). fixtures.ts makes every test here fail
 * when something moves by itself.
 */
import type { Page } from '@playwright/test';
import { expect, resizeWindow, test } from './fixtures';

/** The table's rows, without the one of the headers. */
const rows = (page: Page) => page.locator('tbody tr');

/**
 * Invents every results table. A car's page asks for more than twenty, and the
 * API answers 120 a minute to one address: with the real ones, these tests would
 * use up what resultados.spec.ts needs.
 */
async function inventTables(page: Page) {
	const kinds = ['position', 'team_number', 'team'];
	await page.route('**/api/resultados/resultado.php*', (route) =>
		route.fulfill({
			json: {
				name: 'Inventada', spoilers_active: false, prova_state: null, ranking: null,
				columns: kinds.map((kind) => ({ header: kind, kind, ranking: false })),
				rows: [1, 2, 3].map((number) => ({
					position: number,
					team: { number, name: `Carro ${number}`, school: 'Escola', state: 'SP', disqualified: false },
					cells: kinds.map(() => ({ raw: number }))
				}))
			}
		})
	);
}

test('from the list to a team, to its car in an event, and back to the team', async ({ page, site }) => {
	await inventTables(page);
	await page.goto('/equipes');
	await page.getByRole('link', { name: site.teams.known, exact: true }).click();
	await expect(page).toHaveURL(/\/equipe\?id=[0-9]+$/);
	const address = page.url();

	await expect(page.getByRole('heading', { level: 1 })).toHaveText(site.teams.known);
	await expect(page).toHaveTitle(new RegExp(`^${site.teams.known} - `));
	// This school has two campuses, so the page says which one it is.
	await expect(page.getByText('Escola Teste Pública, campus Vila Pública')).toBeVisible();
	await expect(page.getByText('Vila Pública, SP')).toContainText('Fundada em 1995');
	// Three rows for two events: two cars went to one of them.
	await expect(rows(page)).toHaveCount(3);

	await page.getByRole('link', { name: 'resultados do carro 2' }).click();
	await expect(page).toHaveURL(`${site.results}?evt=${site.event}&equipe=2`);
	await page.getByRole('link', { name: 'Todos os eventos desta equipe' }).click();
	await expect(page).toHaveURL(address);
	await expect(page.getByRole('heading', { level: 1 })).toHaveText(site.teams.known);
});

test("the menu leads to the teams on Baja's site only, and the page of an event does not", async ({ page, site }) => {
	await page.goto(`/evento?evt=${site.event}`);
	// Fórmula has no teams registered yet. Its page works, but nothing leads there.
	const expected = site.program === 'BAJA' ? 1 : 0;
	await expect(page.getByRole('navigation', { name: 'Durante o evento' })).toBeVisible();
	await expect(page.getByRole('navigation', { name: 'Durante o evento' }).getByRole('link', { name: 'Equipes' })).toHaveCount(0);
	await page.getByRole('button', { name: 'Menu', exact: true }).click();
	const more = page.getByRole('navigation', { name: 'Mais' });
	await expect(more.getByRole('link', { name: 'Relógio Oficial' })).toBeVisible();
	const link = more.getByRole('link', { name: 'Equipes', exact: true });
	await expect(link).toHaveCount(expected);
	if (expected === 0) return;
	await expect(more.getByRole('link').last()).toHaveText('Equipes');
	await link.click();
	await expect(page).toHaveURL('/equipes');
	await expect(page.getByRole('link', { name: site.teams.known, exact: true })).toBeVisible();
});

test('a car without a permanent team has its results as always, and no link', async ({ page, site }) => {
	await inventTables(page);
	await page.goto(`${site.results}?evt=${site.event}&equipe=3`);
	await expect(page.getByText('Toque no nome de uma prova')).toBeVisible();
	await expect(page.getByRole('link', { name: 'Todos os eventos desta equipe' })).toHaveCount(0);
});

test('the results do not need the list of teams', async ({ page, site }) => {
	await inventTables(page);
	// The situation: the server fails for that one answer. Only the link is missing.
	await page.route('**/api/resultados/equipes.php*', (route) => route.fulfill({ status: 500, json: {} }));
	await page.goto(`${site.results}?evt=${site.event}&equipe=1`);
	await expect(page.getByText('Toque no nome de uma prova')).toBeVisible();
	await expect(page.getByRole('link', { name: 'Todos os eventos desta equipe' })).toHaveCount(0);
});

test('each site lists its own teams, and not those of events the public does not see', async ({ page, site }) => {
	await page.goto('/equipes');
	await expect(page.getByRole('link', { name: site.teams.known, exact: true })).toBeVisible();
	await expect(page.getByRole('link', { name: site.teams.foreign, exact: true })).toHaveCount(0);
	// "Baja Volta" was only in an event that is still hidden.
	await expect(page.getByRole('link', { name: 'Baja Volta', exact: true })).toHaveCount(0);
});

test('the search and the filters, and "back" finds them as they were', async ({ page, site }) => {
	await page.goto('/equipes');
	const known = page.getByRole('link', { name: site.teams.known, exact: true });
	const abroad = page.getByRole('link', { name: site.teams.abroad, exact: true });
	await expect(known).toBeVisible();

	await page.getByLabel('Estado').selectOption('Exterior');
	await expect(abroad).toBeVisible();
	await expect(known).toHaveCount(0);
	await expect(page.getByRole('cell', { name: 'Córdoba, AR' })).toBeVisible();
	await page.getByRole('button', { name: 'Limpar filtros' }).click();
	await expect(known).toBeVisible();

	// Without the accent, and with the school chosen too.
	await page.getByLabel('Buscar').pressSequentially('publica');
	await page.getByLabel('Escola').selectOption('Escola Teste Pública');
	await expect(rows(page)).toHaveCount(1);
	await expect(page).toHaveURL(/busca=publica&escola=Escola\+Teste/);
	await known.click();
	await expect(page.getByRole('heading', { level: 1 })).toHaveText(site.teams.known);
	await page.goBack();
	await expect(page.getByLabel('Buscar')).toHaveValue('publica');
	await expect(page.getByLabel('Escola')).toHaveValue('Escola Teste Pública');
	await expect(rows(page)).toHaveCount(1);

	await page.getByLabel('Buscar').pressSequentially(' xyz');
	await expect(page.getByText('Nenhuma equipe com esta busca.')).toBeVisible();
});

/*
 * The list writes the search in the address a quarter of a second after the
 * last key. On a slow connection a team tapped before that is still opening
 * then, and the new address must not stop it (BAJAAPP-169).
 */
test('a team tapped right after typing opens on a slow connection, and "back" finds the search', async ({ page, site }) => {
	await page.goto('/equipes');
	const known = page.getByRole('link', { name: site.teams.known, exact: true });
	await expect(known).toBeVisible();
	// The situation: what the team's page still needs from the server takes more than a second.
	let isSlow = 0;
	await page.route('**/_app/**', async (route) => {
		isSlow += 1;
		await new Promise((done) => setTimeout(done, 1200));
		await route.continue();
	});
	await page.getByLabel('Buscar').fill('publica');
	await known.click();
	await expect(page).toHaveURL(/\/equipe\?id=[0-9]+$/);
	await expect(page.getByRole('heading', { level: 1 })).toHaveText(site.teams.known);
	expect(isSlow, 'the page was opened slowly').toBeGreaterThan(0);

	await page.goBack();
	await expect(page).toHaveURL('/equipes?busca=publica');
	await expect(page.getByLabel('Buscar')).toHaveValue('publica');
	await expect(rows(page)).toHaveCount(1);
});

test('an address that says the same in another way stays as it is', async ({ page }) => {
	await page.goto('/equipes?busca=Escola%20Teste');
	await expect(rows(page).first()).toBeVisible();
	// Longer than the list waits before it writes the address.
	await page.waitForTimeout(600);
	expect(page.url()).toMatch(/\?busca=Escola%20Teste$/);
});

test('both tables sort by their headers', async ({ page, site }) => {
	await page.goto(`/equipes?busca=${encodeURIComponent('Escola Teste')}`);
	await expect(rows(page).first()).toBeVisible();
	const names = () => page.locator('tbody td:first-child a').allInnerTexts();
	const before = await names();
	await page.getByRole('button', { name: 'Equipe', exact: true }).click();
	await page.getByRole('button', { name: 'Equipe', exact: true }).click();
	expect(await names()).toEqual([...before].sort((one, other) => other.localeCompare(one, 'pt-BR')));

	await page.getByRole('link', { name: site.teams.known, exact: true }).click();
	await page.getByRole('button', { name: 'Carro', exact: true }).click();
	expect(await page.locator('tbody td:nth-child(3)').allInnerTexts()).toEqual(['1', '1', '2']);
});

test("the team's own links open in another tab, and an inactive team says so", async ({ page, site }) => {
	await page.goto('/equipes');
	await page.getByRole('link', { name: site.teams.known, exact: true }).click();
	const link = page.getByRole('link', { name: 'Instagram' });
	await expect(link).toHaveAttribute('href', 'https://example.org/instagram');
	await expect(link).toHaveAttribute('target', '_blank');
	await expect(link).toHaveAttribute('rel', /nofollow/);

	await page.getByRole('link', { name: 'Todas as equipes' }).click();
	await page.getByRole('link', { name: site.teams.abroad, exact: true }).click();
	await expect(page.getByText('Equipe inativa')).toBeVisible();
});

test('a team that is not there, and an answer that does not come', async ({ page }) => {
	for (const address of ['/equipe', '/equipe?id=abc', '/equipe?id=999999999']) {
		await page.goto(address);
		await expect(page.getByText('Esta equipe não existe')).toBeVisible();
	}
	await page.route('**/api/resultados/equipe*permanente*.php*', (route) => route.abort());
	for (const address of ['/equipes', '/equipe?id=1']) {
		await page.goto(address);
		await expect(page.getByRole('alert')).toContainText('Sem conexão com o servidor.');
	}
	// With signal again, the button is enough.
	await page.goto('/equipes');
	await expect(page.getByRole('alert')).toBeVisible();
	await page.unroute('**/api/resultados/equipe*permanente*.php*');
	await page.getByRole('button', { name: 'Tentar de novo' }).click();
	await expect(rows(page).first()).toBeVisible();
});

test('nothing moves while the answer is on its way, and it fits in every window', async ({ page, site, isMobile }) => {
	await page.goto('/equipes');
	const team = await page.getByRole('link', { name: site.teams.known, exact: true }).getAttribute('href');
	await page.route('**/api/resultados/**', async (route) => {
		// Longer than 500 ms: for that long after a window changes size, the
		// browser does not report what moves.
		await new Promise((done) => setTimeout(done, 700));
		await route.continue();
	});
	for (const width of isMobile ? [320, 412] : [768, 1366]) {
		for (const address of ['/equipes', '/equipes?estado=SP', team!]) {
			await resizeWindow(page, width);
			await page.goto(address);
			await expect(rows(page).first()).toBeVisible();
			expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
		}
	}
});

test('it asks once and then leaves the server alone', async ({ page, site }) => {
	await page.clock.install();
	const asked: string[] = [];
	page.on('request', (request) => {
		if (request.url().includes('permanente')) asked.push(new URL(request.url()).pathname);
	});
	await page.goto('/equipes');
	await expect(rows(page).first()).toBeVisible();
	await page.getByLabel('Buscar').pressSequentially('publica');
	await page.clock.runFor(10 * 60_000);
	expect(asked).toEqual(['/api/resultados/equipespermanentes.php']);
	await expect(page.getByRole('link', { name: site.teams.known, exact: true })).toBeVisible();
});
