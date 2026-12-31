/*
 * Sorting a table by its headers (ColumnSortHeader.svelte), in each table that
 * uses them. What goes before what is tested without a browser, in
 * columnSort.spec.ts; here is what a person sees.
 *
 * fixtures.ts makes every test here fail when something on the page moves by
 * itself: more than half a second after the last press.
 */
import { type Locator, type Page, type TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { address, carFor, judges, saveAs } from './notas';

const header = (table: Locator, name: string) => table.getByRole('columnheader', { name });
const press = (table: Locator, name: string) => header(table, name).getByRole('button').click();
/** The first cell of each line: which rows there are, in their order. */
const firstCells = (table: Locator) => table.locator('tbody tr > :first-child').allInnerTexts();
/** How wide and high each header is. A sort must change none. */
const sizes = (table: Locator) => table.locator('thead th').evaluateAll((all) => all.map((one) => [one.getBoundingClientRect().width, one.getBoundingClientRect().height]));

/** The prova of the list of cars that only this device's run uses. It starts with four scores: score-screens-world.php. */
const provaOf = (info: TestInfo) => (info.project.name === 'celular' ? 'OR1' : 'OR2');
const byNumber = Array.from({ length: 45 }, (_, index) => String(index + 1)).filter((car) => car !== '9'); // absent
const others = (...cars: string[]) => byNumber.filter((car) => !cars.includes(car));

test('the list of cars: three presses, and a save by another judge moves no row', async ({ page, browser }, info) => {
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address(provaOf(info)));
	const table = page.getByRole('table');
	await expect(table.locator('tbody tr')).toHaveCount(44);
	expect(await firstCells(table)).toEqual(byNumber);
	const before = await sizes(table);
	for (const [, height] of before) expect(height).toBeGreaterThanOrEqual(44);
	const time = header(table, 'Tempo [s]');
	await expect(time).toHaveAttribute('aria-sort', 'none');

	// As numbers (9,5 before 21,25 and 100), equal ones by car, empty ones last.
	await press(table, 'Tempo [s]');
	await expect(time).toHaveAttribute('aria-sort', 'ascending');
	expect(await firstCells(table)).toEqual(['3', '8', '5', '2', ...others('3', '8', '5', '2')]);
	expect(await sizes(table)).toEqual(before);
	await press(table, 'Tempo [s]');
	await expect(time).toHaveAttribute('aria-sort', 'descending');
	const down = ['2', '5', '3', '8', ...others('2', '5', '3', '8')];
	expect(await firstCells(table)).toEqual(down);
	expect(await sizes(table)).toEqual(before);

	// The highest time of all, for the last car: its value changes, and its place does not.
	await saveAs(other, provaOf(info), 45, 'save', { T: '300' });
	const row = table.locator('tbody tr').filter({ has: page.getByRole('link', { name: '45', exact: true }) });
	await expect(row).toContainText('300', { timeout: 15_000 });
	expect(await firstCells(table)).toEqual(down);

	// Into a car and back: the same order, the car in sight, and the table as far to the side.
	const region = page.getByRole('region', { name: 'Carros e notas' });
	const slid = await region.evaluate((element) => {
		element.scrollLeft = 150;
		return element.scrollLeft;
	});
	if (info.project.name === 'celular') expect(slid).toBe(150);
	await page.getByRole('link', { name: '40', exact: true }).click();
	await expect(page.getByRole('heading', { name: 'Carro 40' })).toBeVisible();
	await page.goBack();
	await expect(time).toHaveAttribute('aria-sort', 'descending');
	expect(await firstCells(table)).toEqual(down);
	await expect(page.getByRole('link', { name: '40', exact: true })).toBeInViewport();
	await expect.poll(() => region.evaluate((element) => element.scrollLeft)).toBe(slid);

	// The third press: by number again. From there, a new sort counts the save.
	await press(table, 'Tempo [s]');
	await expect(time).toHaveAttribute('aria-sort', 'none');
	expect(await firstCells(table)).toEqual(byNumber);
	await press(table, 'Tempo [s]');
	expect((await firstCells(table)).slice(0, 5)).toEqual(['3', '8', '5', '2', '45']);

	// Another column starts from its own first press. Words as in a dictionary: Ótimo before Ruim.
	await press(table, 'Nota');
	await expect(time).toHaveAttribute('aria-sort', 'none');
	expect((await firstCells(table)).slice(0, 4)).toEqual(['5', '3', '2', '1']);
	await other.close();
});

test('the list of cars, with the keyboard alone', async ({ page }, info) => {
	await logIn(page, judges(info).me);
	await page.goto(address(provaOf(info)));
	const table = page.getByRole('table');
	const car = header(table, 'Carro');
	await car.getByRole('button').focus();
	await page.keyboard.press('Enter');
	await page.keyboard.press('Space');
	await expect(car).toHaveAttribute('aria-sort', 'descending');
	expect(await firstCells(table)).toEqual([...byNumber].reverse());
	// The keyboard is still there, and "Tab" goes to the next header.
	await expect(car.getByRole('button')).toBeFocused();
	await page.keyboard.press('Tab');
	await expect(header(table, 'Equipe').getByRole('button')).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(car).toHaveAttribute('aria-sort', 'none');
	// "EQUIPE 2" before "EQUIPE 10".
	expect(await firstCells(table)).toEqual(byNumber);
});

test('what I typed beside what is stored', async ({ page, browser }, info) => {
	const car = carFor(info, 20);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address('OR3', car));
	await page.getByLabel('Tempo [s]').fill('30');
	await page.getByLabel('Nota').selectOption('Ruim');
	await saveAs(other, 'OR3', car, 'save', { T: '4', NOTA: 'Bom' });
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();

	const table = page.getByRole('dialog').getByRole('table');
	await expect(table.locator('tbody tr')).toHaveCount(2);
	expect(await firstCells(table)).toEqual(['Tempo [s]', 'Nota']);
	const before = await sizes(table);
	await press(table, 'Campo');
	expect(await firstCells(table)).toEqual(['Nota', 'Tempo [s]']);
	await press(table, 'Campo');
	expect(await firstCells(table)).toEqual(['Tempo [s]', 'Nota']);
	await press(table, 'Campo');
	await expect(header(table, 'Campo')).toHaveAttribute('aria-sort', 'none');
	// Numbers before words.
	await press(table, 'Você digitou');
	await press(table, 'Você digitou');
	expect(await firstCells(table)).toEqual(['Nota', 'Tempo [s]']);
	expect(await sizes(table)).toEqual(before);
	await other.close();
});

test('what a save would change: all the cars are sorted, and then the first 8 shown', async ({ page }, info) => {
	// The test event has four cars in each prova. The check's answer gets twelve on its way.
	const value = (after: number) => [{ name: 'Pontos', before: '0', after: String(after) }];
	const cars = Array.from({ length: 12 }, (_, index) => ({ car: index + 1, team: `EQUIPE ${index + 1}`, values: value(index * 10) }));
	await page.route('**/api/app/config/prova?*', async (route) => {
		if (route.request().method() !== 'POST') return route.continue();
		const answer = await (await route.fetch()).json();
		answer.changes = {
			provas: [{ id: 'A10', name: 'Prova', cars }],
			// Car 1 becomes the last and car 12 the first; car 6 is left without a position.
			resultados: [{ id: '14NE_A10', name: 'Resultado', cars: cars.map((car) => ({ ...car, position: { before: car.car, after: car.car === 6 ? null : 13 - car.car } })) }],
			awards: [],
			unchanged: [],
			unsent: 0
		};
		await route.fulfill({ json: answer });
	});
	await logIn(page, info.project.name === 'celular' ? 'config2' : 'config5');
	await page.goto(`/configurar?evt=14NE&tipo=prova&id=${info.project.name === 'celular' ? 'A10' : 'A20'}`);
	await page.getByRole('button', { name: 'Conferir e salvar' }).click();
	const dialog = page.getByRole('dialog');
	const [table, points] = [dialog.getByRole('table').first(), dialog.getByRole('table').nth(1)];
	const numbersIn = async (of: Locator) => (await firstCells(of)).map((text) => parseInt(text));

	await expect(table.locator('tbody tr')).toHaveCount(8);
	expect(await numbersIn(table)).toEqual([1, 2, 3, 4, 5, 6, 7, 8]);
	await expect(table.locator('tbody tr').first()).toHaveText(/1\s*EQUIPE 1\s*1º → 12º\s*Pontos: 0 → 0/);
	const before = await sizes(table);
	await press(table, 'Posição');
	expect(await numbersIn(table)).toEqual([12, 11, 10, 9, 8, 7, 5, 4]);
	await dialog.getByRole('button', { name: 'Mostrar todos os 12 carros' }).first().click();
	// The one without a position is the last, in both directions.
	expect(await numbersIn(table)).toEqual([12, 11, 10, 9, 8, 7, 5, 4, 3, 2, 1, 6]);
	await press(table, 'Posição');
	expect(await numbersIn(table)).toEqual([1, 2, 3, 4, 5, 7, 8, 9, 10, 11, 12, 6]);
	await press(table, 'Posição');
	expect(await numbersIn(table)).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]);
	expect(await sizes(table)).toEqual(before);

	// The other table is sorted apart, and points have no positions.
	await expect(points.locator('thead th')).toHaveText(['Carro', 'O que muda']);
	await press(points, 'O que muda');
	await press(points, 'O que muda');
	expect(await numbersIn(points)).toEqual([12, 11, 10, 9, 8, 7, 6, 5]);
});

/** A race under way, which the test database does not have. The cars are read at each answer. */
async function serveRace(page: Page, cars: () => { number: number; laps: number; best: number | null }[]) {
	await page.route('**/api/resultados/evento.php?*', async (route) => {
		const answer = await (await route.fetch()).json();
		answer.status.finished = false;
		await route.fulfill({ json: answer });
	});
	await page.route('**/api/resultados/corrida.php?*', (route) =>
		route.fulfill({
			json: {
				event_id: '26BR', prova_id: 'END', name: 'Enduro', simulation: false,
				clock: { state: 'running', elapsed_ms: 600_000, server_time_ms: Date.now() },
				cars: cars().map(({ number, laps, best }, index) => ({ position: index + 1, number, team: `Equipe ${number}`, school: 'Escola', laps, last_lap_ms: best, best_lap_ms: best, status: 'running' }))
			}
		})
	);
}

test('the live race: with a column chosen the numbers change and no car moves', async ({ page, problems }) => {
	let cars = [
		{ number: 30, laps: 19, best: 61_000 },
		{ number: 4, laps: 18, best: null },
		{ number: 12, laps: 17, best: 59_000 }
	];
	await serveRace(page, () => cars);
	await page.goto('/resultados?evt=26BR&live=END');
	const table = page.getByRole('table');
	const numbers = () => table.locator('tbody tr td:nth-child(2)').allInnerTexts();
	const lapsOf = (car: number) => table.locator('tbody tr').filter({ hasText: `Equipe ${car}` }).locator('.laps');
	await expect(table.locator('tbody tr')).toHaveCount(3);
	expect(await numbers()).toEqual(['30', '4', '12']);
	const before = await sizes(table);
	const reorder = page.getByRole('button', { name: 'Reordenar', exact: true });

	// The car without a lap time is the last, in both directions.
	await press(table, 'Melhor volta');
	expect(await numbers()).toEqual(['12', '30', '4']);
	await press(table, 'Melhor volta');
	expect(await numbers()).toEqual(['30', '12', '4']);
	expect(await sizes(table)).toEqual(before);

	// Car 12 overtakes everybody with the best lap, and another car arrives.
	cars = [{ number: 12, laps: 21, best: 70_000 }, { number: 30, laps: 20, best: 61_000 }, { number: 4, laps: 19, best: null }, { number: 1, laps: 10, best: 90_000 }];
	await expect(lapsOf(12)).toHaveText('21');
	expect(await numbers()).toEqual(['30', '12', '4', '1']);
	expect(problems.moved).toEqual([]);
	// "Reordenar" sorts again by the same column.
	await reorder.click();
	expect(await numbers()).toEqual(['1', '12', '30', '4']);

	// The third press: the race's own order, as it is now.
	await press(table, 'Melhor volta');
	await expect(header(table, 'Melhor volta')).toHaveAttribute('aria-sort', 'none');
	expect(await numbers()).toEqual(['12', '30', '4', '1']);

	// Until here nothing may have moved by itself. From here on it does, because
	// it was asked for: whoever ticks the box sees each change of place.
	expect(problems.moved).toEqual([]);
	await page.getByLabel('Reordenar sozinho').check();
	cars = [cars[1], cars[0], cars[2], cars[3]];
	await expect.poll(numbers).toEqual(['30', '12', '4', '1']);
	await page.unrouteAll({ behavior: 'ignoreErrors' });
	await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
	problems.moved = [];
});
