/*
 * A rolling prova (penalties at the endurance): every "Lançar" adds an entry
 * to the car's list, and one entry can be corrected or removed.
 *
 * notas.ts says which event this is. Whether the server stores the right
 * thing for each kind of save is tested in PHP; here, whether a judge can do
 * it, sees what happened, and nothing on the page moves by itself.
 */
import { type Page } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { address, carFor, judges, onServer, saveAs, statusBar } from './notas';

async function enter(page: Page, car: number, points: string, reason = 'Excesso') {
	await page.getByLabel('Carro', { exact: true }).fill(String(car));
	await page.getByLabel('Pontos').fill(points);
	await page.getByLabel('Motivo').selectOption(reason);
	await page.getByRole('button', { name: 'Lançar' }).click();
}

const rowOf = (page: Page, car: number) => page.locator('section li').filter({ has: page.locator('.number', { hasText: new RegExp(`^${car}$`) }) });
const pointsOf = async (page: Page, car: number) => (await onServer(page, 'ROL', car)).entries.map((entry: { values: Record<string, string> }) => entry.values.PTS);

test('enter two entries in a row, correct one and remove the other', async ({ page }, info) => {
	const car = carFor(info, 1);
	await logIn(page, judges(info).me);
	await page.goto(address('ROL'));

	// The form is empty and in the car's field again: ready for the next one.
	await enter(page, car, '5');
	await expect(page.getByLabel('Carro', { exact: true })).toBeFocused();
	await expect(page.getByLabel('Carro', { exact: true })).toHaveValue('');
	await expect(page.getByLabel('Pontos')).toHaveValue('');
	await enter(page, car, '7', 'Bandeira');
	await expect(rowOf(page, car)).toHaveCount(2);
	await expect(page.locator('.entry-form .message')).toContainText(`Carro ${car}: lançamento salvo às`);
	expect(await pointsOf(page, car)).toEqual(['5', '7']);

	await rowOf(page, car).filter({ hasText: '5 · Excesso' }).getByRole('button', { name: 'Corrigir' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByLabel('Pontos')).toHaveValue('5');
	await dialog.getByLabel('Pontos').fill('50');
	await dialog.getByRole('button', { name: 'Salvar correção' }).click();
	await expect(dialog).toBeHidden();
	await expect(rowOf(page, car).filter({ hasText: '50 · Excesso' })).toHaveCount(1);
	expect(await pointsOf(page, car)).toEqual(['50', '7']);

	// Removing asks first, and says which car and what.
	await rowOf(page, car).filter({ hasText: '7 · Bandeira' }).getByRole('button', { name: 'Remover' }).click();
	await expect(dialog).toContainText(`Remover o lançamento do carro ${car}?`);
	await expect(dialog).toContainText('Bandeira');
	await dialog.getByRole('button', { name: 'Voltar' }).click();
	expect(await pointsOf(page, car)).toEqual(['50', '7']);
	await rowOf(page, car).filter({ hasText: '7 · Bandeira' }).getByRole('button', { name: 'Remover' }).click();
	await dialog.getByRole('button', { name: 'Remover', exact: true }).click();
	await expect(dialog).toBeHidden();
	await expect(rowOf(page, car).filter({ hasText: 'removido' })).toHaveCount(1);
	expect(await pointsOf(page, car)).toEqual(['50']);
});

test('a wrong entry is not saved, and the page says what is wrong', async ({ page }, info) => {
	await logIn(page, judges(info).me);
	await page.goto(address('ROL'));
	await enter(page, 9, '5');
	await expect(page.locator('#rolling-car-note')).toHaveText('O carro 9 não está presente nesta prova.');
	await enter(page, carFor(info, 2), '-5');
	await expect(page.locator('.field', { hasText: 'Pontos' })).toContainText('Não aceita valor negativo.');
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect(await pointsOf(page, carFor(info, 2))).toEqual([]);
});

test('what another judge enters waits for a press, and moves nothing', async ({ page, browser }, info) => {
	const car = carFor(info, 3);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address('ROL', car));
	await expect(page.getByText('Nenhum lançamento ainda.')).toBeVisible();

	await saveAs(other, 'ROL', car, 'add', { PTS: '3', MOT: 'Excesso' });
	// The page asks every 10 seconds. The fixtures fail the test if anything moves.
	const show = page.getByRole('button', { name: 'Mostrar 1 novo' });
	await expect(show).toBeVisible({ timeout: 15_000 });
	await expect(rowOf(page, car)).toHaveCount(0);
	await show.click();
	await expect(rowOf(page, car)).toContainText('3 · Excesso');
	await other.close();
});

test('a correction is refused when somebody corrected the same entry first', async ({ page, browser }, info) => {
	// Both judges see "5". The other makes it 8. Mine, 6, must not replace
	// the 8 before I have seen it, and what I typed must not be lost.
	const car = carFor(info, 4);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	const theirs = await other.newPage();
	await logIn(theirs, judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address('ROL'));
	await enter(page, car, '5');
	await rowOf(page, car).getByRole('button', { name: 'Corrigir' }).click();
	const dialog = page.getByRole('dialog');

	await theirs.goto(address('ROL', car));
	await theirs.getByRole('button', { name: /^Corrigir/ }).click();
	await theirs.getByRole('dialog').getByLabel('Pontos').fill('8');
	await theirs.getByRole('button', { name: 'Salvar correção' }).click();
	await expect(theirs.getByRole('dialog')).toBeHidden();

	await dialog.getByLabel('Pontos').fill('6');
	await dialog.getByRole('button', { name: 'Salvar correção' }).click();
	await expect(dialog).toContainText(`${judges(info).other} salvou`);
	await expect(dialog.getByRole('row', { name: /Pontos/ })).toHaveText(/Pontos\s*6\s*8/);
	await expect(dialog.getByLabel('Pontos')).toHaveValue('6');
	await expect(dialog.locator('.field', { hasText: 'Pontos' })).toContainText('Gravado agora: 8');
	expect(await pointsOf(page, car)).toEqual(['8']);

	// Having seen both, the judge decides.
	await dialog.getByRole('button', { name: 'Salvar correção' }).click();
	await expect(dialog).toBeHidden();
	expect(await pointsOf(page, car)).toEqual(['6']);
	await expect(statusBar(page)).toContainText('Tudo enviado');
	await other.close();
});

test('entries with the keyboard alone', async ({ page }, info) => {
	const car = carFor(info, 5);
	await logIn(page, judges(info).me);
	await page.goto(address('ROL'));
	await expect(page.getByLabel('Carro', { exact: true })).toBeFocused();
	await page.keyboard.type(String(car));
	await page.keyboard.press('Enter');
	await page.keyboard.type('4');
	await page.keyboard.press('Enter');
	await expect(page.getByLabel('Motivo')).toBeFocused();
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('Tab');
	await expect(page.getByRole('button', { name: 'Lançar' })).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(page.locator('.entry-form .message')).toContainText('salvo às');
	expect(await pointsOf(page, car)).toEqual(['4']);
});
