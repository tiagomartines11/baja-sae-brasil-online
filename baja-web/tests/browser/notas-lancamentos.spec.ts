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
import { address, carFor, hideAndShow, holdSaves, judges, onServer, openRefused, refuseSaves, saveAs, statusBar } from './notas';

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

/*
 * A refused entry comes back with "Abrir", in the form or in its window. From
 * then on it is the judge's: only another press may put the refused values
 * there again (BAJAAPP-171).
 */
test('a refused entry opens once for each "Abrir", and the correction being typed stays', async ({ page }, info) => {
	const [car, another] = [carFor(info, 7), carFor(info, 8)];
	const points = page.getByLabel('Pontos');
	page.on('dialog', (dialog) => dialog.accept());
	await logIn(page, judges(info).me);
	const accept = await refuseSaves(page, car);
	const release = await holdSaves(page, another);
	await page.goto(address('ROL'));
	await enter(page, car, '5');
	await expect(statusBar(page)).toContainText('1 nota precisa de você');
	await enter(page, another, '3');

	await openRefused(page);
	await expect(points).toHaveValue('5');
	await points.fill('6');
	await hideAndShow(page);
	await expect(points).toHaveValue('6');
	// Another entry reaches the server meanwhile.
	release();
	await expect(rowOf(page, another)).not.toContainText('não enviado');
	await page.waitForTimeout(500);
	await expect(points).toHaveValue('6');

	await openRefused(page);
	await expect(points).toHaveValue('5');
	await expect(page.getByLabel('Carro', { exact: true })).toHaveValue(String(car));
	await points.fill('6');
	accept();
	await page.getByRole('button', { name: 'Lançar' }).click();
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect(await pointsOf(page, car)).toEqual(['6']);
});

test('a refused correction, and a refused removal, open once for each "Abrir"', async ({ page, browser }, info) => {
	const car = carFor(info, 10);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address('ROL'));
	await enter(page, car, '5');
	await enter(page, car, '7', 'Bandeira');
	// Not from the status bar: it may still say "Tudo enviado" of the first entry.
	await expect.poll(() => pointsOf(page, car)).toEqual(['5', '7']);
	const [first, second] = (await onServer(page, 'ROL', car)).entries.map(({ id }: { id: string }) => id);
	const window_ = page.getByRole('dialog');
	const back = () => window_.getByRole('button', { name: 'Voltar' }).click();

	// Somebody else corrects each entry while its window is open here.
	await rowOf(page, car).filter({ hasText: '5 · Excesso' }).getByRole('button', { name: 'Corrigir' }).click();
	await saveAs(other, 'ROL', car, 'correct', { PTS: '8', MOT: 'Excesso' }, first);
	await window_.getByLabel('Pontos').fill('6');
	await window_.getByRole('button', { name: 'Salvar correção' }).click();
	await expect(window_).toContainText(`${judges(info).other} salvou`);
	await back();
	await openRefused(page);
	await expect(window_.getByLabel('Pontos')).toHaveValue('6');
	await window_.getByLabel('Pontos').fill('9');
	await hideAndShow(page);
	await expect(window_.getByLabel('Pontos')).toHaveValue('9');
	await back();
	await hideAndShow(page);
	await expect(window_, 'left for later').toHaveCount(0);
	await openRefused(page);
	await expect(window_.getByLabel('Pontos')).toHaveValue('6');
	await window_.getByRole('button', { name: 'Deixar como está gravado' }).click();
	await expect(statusBar(page)).toContainText('Tudo enviado');

	await rowOf(page, car).filter({ hasText: '7 · Bandeira' }).getByRole('button', { name: 'Remover' }).click();
	await saveAs(other, 'ROL', car, 'correct', { PTS: '4', MOT: 'Bandeira' }, second);
	await window_.getByRole('button', { name: 'Remover', exact: true }).click();
	await expect(window_).toContainText(`${judges(info).other} salvou`);
	await back();
	await openRefused(page);
	await expect(window_).toContainText(`Remover o lançamento do carro ${car}?`);
	await back();
	await hideAndShow(page);
	await expect(window_, 'left for later').toHaveCount(0);
	await openRefused(page);
	await window_.getByRole('button', { name: 'Remover', exact: true }).click();
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect(await pointsOf(page, car)).toEqual(['8']);
	await other.close();
});
