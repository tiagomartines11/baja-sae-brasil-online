/*
 * The list of cars of a prova, and the form of one car.
 *
 * notas.ts says which event this is. What each field accepts is tested with
 * the list of cases PHP uses too (scoreForm.spec.ts); here, what the judge
 * sees and does.
 */
import { expect, logIn, test } from './fixtures';
import { address, carFor, fillNormal, judges, onServer, saveAs, statusBar } from './notas';

test('save and go on to the next present car', async ({ page }, info) => {
	// Car 9 did not come: after 8 comes 10. (The computer's run has its own cars.)
	const [car, next] = info.project.name === 'celular' ? [8, 10] : [30, 31];
	await logIn(page, judges(info).me);
	await page.goto(address('NOR', car));
	await expect(page.getByRole('heading', { name: `Carro ${car}` })).toBeVisible();
	await fillNormal(page, { time: '4,35', penalty: '' });
	// The keypad of many phones has no minus sign: the ± button makes it.
	await page.getByLabel('Penalidade', { exact: true }).fill('1,5');
	await page.getByRole('button', { name: 'Trocar o sinal de Penalidade' }).click();
	await expect(page.getByLabel('Penalidade', { exact: true })).toHaveValue('-1,5');

	await page.getByRole('button', { name: 'Salvar e avançar' }).click();
	await expect(page.getByRole('heading', { name: `Carro ${next}` })).toBeVisible();
	await expect(page.locator('.bar p')).toContainText(`Carro ${car}: nota salva às`);
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('');
	await expect(statusBar(page)).toContainText('Tudo enviado às');
	const stored = await onServer(page, 'NOR', car);
	expect(stored.values).toEqual({ PRES: 'SIM', T: '4.35', PEN: '-1.5', HORA: '10:30' });
	expect(stored.version).toBe(1);
});

test('a problem shows when the field is left, in room that was already there', async ({ page }, info) => {
	await logIn(page, judges(info).me);
	await page.goto(address('NOR', carFor(info, 11)));
	const penalty = page.getByLabel('Penalidade', { exact: true });
	const before = await penalty.boundingBox();
	await page.getByLabel('Tempo [s]').fill('4,355');
	const time = page.locator('.field', { hasText: 'Tempo [s]' });
	await expect(time).not.toContainText('casas decimais'); // not while still typing
	await penalty.focus();
	await expect(time).toContainText('No máximo 2 casas decimais.');
	expect(await penalty.boundingBox()).toEqual(before);

	// Saving points at everything that is missing, and saves nothing.
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	await expect(page.locator('.bar p')).toContainText('Nada foi salvo');
	await expect(page.locator('.field', { hasText: 'Hora' })).toContainText('Falta preencher.');
	expect((await onServer(page, 'NOR', carFor(info, 11))).exists).toBe(false);
});

test('two judges on the same car: the second sees both values before anything is replaced', async ({ page, browser }, info) => {
	const car = carFor(info, 12);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR', car));
	await fillNormal(page, { time: '10' });
	await saveAs(other, 'NOR', car, 'save', { PRES: 'SIM', T: '11', PEN: '0', HORA: '10:30' });

	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText('Outra pessoa salvou antes');
	await expect(dialog).toContainText(`${judges(info).other} salvou`);
	await expect(dialog.getByRole('row', { name: /Tempo/ })).toHaveText(/Tempo \[s\]\s*10\s*11/);
	await expect(statusBar(page)).toContainText('1 nota precisa de você');
	expect((await onServer(page, 'NOR', car)).values.T).toBe('11');

	await dialog.getByRole('button', { name: 'Voltar ao formulário' }).click();
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('10');
	await expect(page.locator('.field', { hasText: 'Tempo [s]' })).toContainText('Gravado agora: 11');
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	await expect(page.locator('.bar p')).toContainText('nota salva às');
	await expect(statusBar(page)).toContainText('Tudo enviado');
	expect(await onServer(page, 'NOR', car)).toMatchObject({ version: 2, values: { T: '10' } });
	await other.close();
});

test('the old page and the new one notice each other', async ({ page }, info) => {
	// The form is open here when the same car is saved on the judge area's page.
	const car = carFor(info, 13);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR', car));
	await fillNormal(page, { time: '10' });

	const old = await page.context().newPage();
	await old.goto(`http://juiz.baja.local/13SE/entry.php?p=NOR&t=${car}`);
	await old.locator('[name="PRES"]').selectOption('SIM');
	await old.locator('[name="T"]').fill('12');
	await old.locator('[name="PEN"]').fill('0');
	await old.locator('[name="HORA"]').fill('10:30');
	await old.locator('#submit1').click();
	await expect.poll(async () => (await onServer(page, 'NOR', car)).values.T).toBe('12');

	await page.bringToFront();
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	await expect(page.getByRole('dialog')).toContainText('Outra pessoa salvou antes');
	await page.getByRole('dialog').getByRole('button', { name: 'Deixar como está gravado' }).click();
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('12');
	await expect(statusBar(page)).toContainText('Tudo enviado');
});

test('attempts: one of time or distance, and in order', async ({ page }, info) => {
	const car = carFor(info, 14);
	await logIn(page, judges(info).me);
	await page.goto(address('TEN', car));
	await page.getByLabel('Tempo [s]').fill('3,2');
	await expect(page.getByLabel('Distância [m]')).toBeDisabled();
	await expect(page.locator('.field', { hasText: 'Distância' })).toContainText('Travado: "Tempo [s] (Tentativa 1)" está preenchido.');
	await page.getByRole('button', { name: 'Tentativa 2' }).click();
	await expect(page.getByLabel('Cones')).toBeDisabled();
	await page.getByRole('button', { name: 'Tentativa 1' }).click();
	await page.getByLabel('Cones').fill('0');
	await page.getByRole('button', { name: 'Tentativa 2' }).click();
	await page.getByLabel('Distância [m]').fill('12,5');

	// The first attempt is complete, so it is saved with the second half done.
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	await expect(page.locator('.bar p')).toContainText('nota salva às');
	expect((await onServer(page, 'TEN', car)).values).toEqual({ T_1: '3.2', C_1: '0', D_2: '12.5' });
	// Opened again, it shows the attempt that is not complete.
	await page.reload();
	await expect(page.getByRole('heading', { name: 'Tentativa 2' })).toBeVisible();
});

test('clearing a score asks first and names the car', async ({ page }, info) => {
	const car = carFor(info, 15);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR', car));
	await expect(page.getByRole('button', { name: 'Limpar' })).toBeDisabled(); // nothing to clear yet
	await fillNormal(page);
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	await expect(page.locator('.bar p')).toContainText('nota salva às');

	await page.getByRole('button', { name: 'Limpar' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog).toContainText(`Limpar a nota do carro ${car}?`);
	await dialog.getByRole('button', { name: `Limpar o carro ${car}` }).click();
	await expect(page.locator('.bar p')).toContainText('nota apagada às');
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('');
	expect((await onServer(page, 'NOR', car)).values).toEqual({});
});

test('the list: every column, a car by its number, and what others save', async ({ page, browser }, info) => {
	const car = carFor(info, 16);
	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	await logIn(await other.newPage(), judges(info).other);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR'));
	await expect(page.locator('thead th')).toHaveText(['Carro', 'Equipe', 'Situação', 'Presente', 'Tempo [s]', 'Penalidade', 'Hora', 'Itens', 'Nota']);
	await expect(page.locator('tbody tr')).toHaveCount(44); // 45, and one absent
	const row = page.locator('tbody tr').filter({ has: page.getByRole('link', { name: String(car), exact: true }) });
	await expect(row).toContainText('sem nota');

	// The number stays in view while the table slides.
	const number = row.getByRole('link');
	const before = (await number.boundingBox())!.x;
	await page.getByRole('region', { name: 'Carros e notas' }).evaluate((region) => (region.scrollLeft = 200)).catch(() => {});
	expect((await number.boundingBox())!.x).toBe(before);

	// Another judge's save appears by itself, in its cell. The fixtures fail
	// the test if anything moves.
	await saveAs(other, 'NOR', car, 'save', { PRES: 'SIM', T: '21.5', PEN: '0', HORA: '09:00' });
	await expect(row).toContainText('21,5', { timeout: 15_000 });
	await expect(row).toContainText('falta preencher');

	await page.getByLabel('Ir para o carro').fill('9');
	await page.keyboard.press('Enter');
	await expect(page.locator('#find-note')).toHaveText('O carro 9 não está presente nesta prova.');
	await page.getByLabel('Ir para o carro').fill(String(car));
	await expect(page.locator('#find-note')).toHaveText(`EQUIPE ${car}`);
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: `Carro ${car}` })).toBeVisible();
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('21,5');
	await other.close();
});

test('in a lap counting prova, only the typed fields can be typed', async ({ page }, info) => {
	const car = carFor(info, 17);
	await logIn(page, judges(info).me);
	await page.goto(address('LAP', car));
	await expect(page.locator('.field').first()).toContainText('Vem da contagem de voltas.');
	await expect(page.locator('form input')).toHaveCount(0);
	await page.getByLabel('Desclassificado').selectOption('SIM');
	await page.getByRole('button', { name: 'Salvar', exact: true }).click();
	await expect(page.locator('.bar p')).toContainText('nota salva às');
	expect((await onServer(page, 'LAP', car)).values.DESCLAS).toBe('SIM');
});

test('a whole car with the keyboard alone', async ({ page }, info) => {
	const car = carFor(info, 18);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR'));
	await page.getByLabel('Ir para o carro').focus();
	await page.keyboard.type(String(car));
	await page.keyboard.press('Enter');
	await expect(page.getByLabel('Presente')).toBeFocused();
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('Tab');
	await page.keyboard.type('8,25');
	await page.keyboard.press('Enter'); // the next field: never saves by itself
	await page.keyboard.type('-2');
	await page.keyboard.press('Enter');
	await expect(page.getByLabel('Hora')).toBeFocused();
	await page.getByLabel('Hora').fill('08:15');
	await page.getByRole('button', { name: 'Salvar', exact: true }).focus();
	await page.keyboard.press('Enter');
	await expect(page.locator('.bar p')).toContainText('nota salva às');
	expect((await onServer(page, 'NOR', car)).values).toEqual({ PRES: 'SIM', T: '8.25', PEN: '-2', HORA: '08:15' });
});

test('typed and not saved is still there when the car is opened again', async ({ page }, info) => {
	const car = carFor(info, 19);
	await logIn(page, judges(info).me);
	await page.goto(address('NOR', car));
	await page.getByLabel('Tempo [s]').fill('33');
	await page.getByRole('link', { name: 'Todos os carros' }).click();
	await expect(page.locator('tbody tr').filter({ has: page.getByRole('link', { name: String(car), exact: true }) })).toContainText('digitada, não salva');
	await page.goto(address('NOR', car));
	await expect(page.getByLabel('Tempo [s]')).toHaveValue('33');
	await expect(page.locator('.bar p')).toContainText('Você tinha digitado isto e não salvou.');
});
