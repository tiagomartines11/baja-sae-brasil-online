/*
 * The prova editor: "Campos" and "Fórmulas", next to what the judge will see
 * ("Tela do juiz") and to one car's points, step by step ("Conta").
 *
 * The invented event 14NE is made anew before each run by
 * baja-php/tests/Support/config-screens-world.php. Each test changes a prova
 * no other test touches. In every prova the judge types a time T, cars 1 to 4
 * have 10, 20, 30 and 40 seconds, and the points are
 * ROUND(100 * $Tmin / $T, 2): the best time divided by the car's own.
 *
 * What each press does to the text is tested, with every prova there is, in
 * src/lib/screens/configurar/*.spec.ts. fixtures.ts makes every test here
 * fail when something on the page moves by itself.
 */
import { type Page, type TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { placeOf } from './notas';

const EVENT = '14NE';
/** A prova of this test's own: say 1 to 15. */
const provaFor = (info: TestInfo, number: number) => `A${20 + number + (info.project.name === 'celular' ? 0 : 15)}`;
const admin = (info: TestInfo) => (info.project.name === 'celular' ? 'config7' : 'config8');

async function openProva(page: Page, info: TestInfo, number: number) {
	await logIn(page, admin(info));
	await page.goto(`/configurar?evt=${EVENT}&tipo=prova&id=${provaFor(info, number)}`);
	await expect(fields(page)).toBeVisible();
}
const see = (page: Page, view: 'Campos' | 'Fórmulas' | 'JSON' | 'Tela do juiz' | 'Conta') => page.getByRole('button', { name: view, exact: true }).click();
const press = (page: Page, name: string) => page.getByRole('button', { name, exact: true }).click();
const fields = (page: Page) => page.getByRole('region', { name: 'Lista de campos' });
const codes = (page: Page) => fields(page).locator('tbody button').allTextContents();
const judge = (page: Page) => page.getByRole('group', { name: 'Tela do juiz' });
const steps = (page: Page) => page.getByRole('group', { name: 'Conta', exact: true });
const formula = (page: Page) => page.getByLabel('Fórmula', { exact: true });
const formulaStatus = (page: Page) => page.getByRole('region', { name: 'Ajustes da fórmula' }).getByRole('status');
const text = (page: Page) => page.getByLabel('Texto da configuração (JSON)');
const dialog = (page: Page) => page.getByRole('dialog');

async function textNow(page: Page): Promise<string> {
	await see(page, 'JSON');
	return text(page).inputValue();
}

test('a field: another name, a new one, its place, and "Desfazer"', async ({ page }, info) => {
	await openProva(page, info, 1);
	await expect(judge(page).getByLabel('Tempo [s]')).toHaveValue('10');
	const before = await textNow(page);
	await see(page, 'Campos');

	await page.getByLabel('Nome do campo').fill('Tempo total [s]');
	await expect(judge(page).getByLabel('Tempo total [s]')).toHaveValue('10');
	expect(await textNow(page)).toBe(before.replace('Tempo [s]', 'Tempo total [s]'));

	await see(page, 'Campos');
	await press(page, 'Novo campo');
	expect(await codes(page)).toEqual(['T', 'CAMPO']);
	await expect(judge(page).getByLabel('Campo novo')).toBeVisible();
	const up = await placeOf(page.getByRole('button', { name: 'Subir', exact: true }));
	await press(page, 'Subir');
	expect(await codes(page)).toEqual(['CAMPO', 'T']);
	await expect(page.getByLabel('Código do campo')).toHaveValue('CAMPO');
	expect(await placeOf(page.getByRole('button', { name: 'Subir', exact: true }))).toEqual(up);

	await press(page, 'Desfazer');
	await press(page, 'Desfazer');
	expect(await codes(page)).toEqual(['T']);
	await press(page, 'Desfazer');
	expect(await textNow(page)).toBe(before);
	await expect(page.locator('.save p[role=status]')).toHaveText('');
});

test('another code for a field with scores: Enter alone changes nothing, and the formulas can follow', async ({ page }, info) => {
	await openProva(page, info, 2);
	const code = page.getByLabel('Código do campo');
	await code.fill('TEMPO');
	await code.press('Enter');
	await expect(dialog(page)).toContainText('Trocar o código T por TEMPO');
	await expect(dialog(page)).toContainText('4 carros já têm nota em T.');
	await expect(dialog(page).getByRole('button', { name: 'Manter T' })).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(dialog(page)).toHaveCount(0);
	await expect(code).toHaveValue('T');
	expect(await codes(page)).toEqual(['T']);

	await code.fill('TEMPO');
	await code.press('Enter');
	await dialog(page).getByRole('button', { name: /^Trocar também/ }).click();
	await expect(dialog(page).getByRole('alert')).toHaveText('Marque a caixa acima para continuar.');
	await dialog(page).getByRole('checkbox').check();
	await dialog(page).getByRole('button', { name: /^Trocar também/ }).click();
	expect(await codes(page)).toEqual(['TEMPO']);
	// The total of all cars is another T: it stays.
	const now = await textNow(page);
	expect(now).toContain('"T": "$TEMPO"');
	expect(now).toContain('$Tmin');
	// Nobody has a score under the new code.
	await see(page, 'Campos');
	await expect(page.getByRole('region', { name: 'Ajustes do campo' })).toContainText('Nenhum carro tem nota nele.');
});

test('a code that is not one, or is taken, is refused next to the box', async ({ page }, info) => {
	await openProva(page, info, 3);
	await press(page, 'Novo campo');
	const code = page.getByLabel('Código do campo');
	const settings = page.getByRole('region', { name: 'Ajustes do campo' });
	await code.fill('2 T');
	await code.press('Enter');
	await expect(settings).toContainText('sem começar com número');
	await code.fill('T');
	await code.press('Enter');
	await expect(settings).toContainText('Outro campo já tem este código.');
	expect(await codes(page)).toEqual(['T', 'CAMPO']);
});

test('a formula: the mistake while typing, a name inserted, and the car that is worked out', async ({ page }, info) => {
	await openProva(page, info, 4);
	await see(page, 'Fórmulas');
	await page.getByRole('region', { name: 'Lista de fórmulas' }).getByRole('button', { name: /^PTS_/ }).click();
	await expect(formulaStatus(page)).toHaveText('Sem erros');
	await formula(page).fill('100 * (');
	await expect(formulaStatus(page)).toContainText('A fórmula não pode ser lida');
	// Pressed, a name goes in where the cursor is.
	await formula(page).fill('100 * ');
	await press(page, '$Tmin');
	await formula(page).pressSequentially(' / ');
	await press(page, '$T');
	await expect(formula(page)).toHaveValue('100 * $Tmin / $T');
	await expect(formulaStatus(page)).toHaveText('Sem erros');
	await expect(steps(page).locator('[aria-current]')).toContainText('100 * 10 / 10');

	// Car 4 with other numbers: only here.
	await page.getByLabel('Carro', { exact: true }).selectOption('4');
	await expect(steps(page).locator('[aria-current]')).toContainText('= 25');
	await see(page, 'Tela do juiz');
	await judge(page).getByLabel('Tempo [s]').fill('5');
	await see(page, 'Conta');
	await expect(steps(page).locator('[aria-current]')).toContainText('100 * 5 / 5');
	await page.getByRole('button', { name: 'Notas do carro' }).click();
	await expect(steps(page).locator('[aria-current]')).toContainText('100 * 10 / 40');
});

test('a mistake in the JSON locks the other views, and keeps the text', async ({ page }, info) => {
	await openProva(page, info, 5);
	const before = await textNow(page);
	await text(page).fill(before.replace('"inputs": [', '"inputs": [,'));
	await expect(page.getByText(/O JSON tem um erro na linha \d+/)).toBeVisible();
	await expect(page.getByRole('button', { name: 'Campos', exact: true })).toBeDisabled();
	await expect(page.getByRole('button', { name: 'Fórmulas', exact: true })).toBeDisabled();
	await press(page, 'Desfazer');
	expect(await text(page).inputValue()).toBe(before);
	await see(page, 'Campos');
	expect(await codes(page)).toEqual(['T']);
});

test('what the screen does not show stays, with a way to it', async ({ page }, info) => {
	await openProva(page, info, 6);
	const before = await textNow(page);
	await text(page).fill(before.replace('{', '{\n  "Categoria": "antiga",'));
	await see(page, 'Campos');
	await expect(fields(page)).toContainText('"Categoria" só aparece no JSON.');
	await page.getByLabel('Nome do campo').fill('Outro');
	await press(page, 'Ver no JSON');
	await expect(text(page)).toBeFocused();
	expect(await text(page).evaluate((field: HTMLTextAreaElement) => field.value.slice(field.selectionStart, field.selectionEnd))).toContain('"Categoria": "antiga"');
});

test('a ready-made formula, which is undone in one go', async ({ page }, info) => {
	await openProva(page, info, 7);
	const before = await textNow(page);
	await see(page, 'Fórmulas');
	await press(page, 'Fórmulas prontas');
	await dialog(page).getByRole('radio', { name: 'Pontos entre o pior e o melhor' }).check();
	await dialog(page).getByRole('button', { name: 'Usar esta fórmula' }).click();
	await expect(dialog(page)).toBeVisible();
	await dialog(page).getByLabel('Valor comparado').selectOption('T');
	await dialog(page).getByLabel('Pontos do melhor').fill('60');
	await expect(dialog(page)).toContainText('$T > 0 ? ($T <= $Tmin ? 60');
	await dialog(page).getByRole('button', { name: 'Usar esta fórmula' }).click();
	await expect(page.getByLabel('Nome da fórmula')).toHaveValue('PTS');
	await expect(formulaStatus(page)).toHaveText('Sem erros');
	await expect(steps(page).locator('[aria-current]')).toContainText('PTS = 60');
	await press(page, 'Desfazer');
	expect(await textNow(page)).toBe(before);
});

test('a new prova, without writing any JSON', async ({ page }, info) => {
	const own = info.project.name === 'celular' ? 'E1' : 'E2';
	await logIn(page, admin(info));
	await page.goto(`/configurar?evt=${EVENT}&tipo=prova&novo=1`);
	await page.getByLabel('Código', { exact: true }).fill(own);
	await page.getByLabel('Nome', { exact: true }).fill(`Prova nova ${own}`);
	await press(page, 'Novo grupo repetido');
	await expect(judge(page).getByRole('heading', { name: 'Tentativa 1' })).toBeVisible();
	await see(page, 'Fórmulas');
	await press(page, 'Fórmulas prontas');
	await dialog(page).getByRole('checkbox', { name: /^T_1/ }).check();
	await dialog(page).getByRole('checkbox', { name: /^T_2/ }).check();
	await dialog(page).getByRole('button', { name: 'Usar esta fórmula' }).click();
	await expect(formula(page)).toHaveValue('MENOR([$T_1, $T_2])');
	await press(page, 'Fórmulas prontas');
	await dialog(page).getByRole('radio', { name: 'Proporcional ao melhor' }).check();
	await dialog(page).getByLabel('Valor comparado').selectOption('MELHOR');
	await dialog(page).getByLabel('Pontos do melhor').fill('100');
	await dialog(page).getByRole('button', { name: 'Usar esta fórmula' }).click();
	await expect(formulaStatus(page)).toHaveText('Sem erros');
	await page.getByRole('button', { name: 'Conferir e criar' }).click();
	await dialog(page).getByRole('button', { name: 'Criar' }).click();
	await expect(page.getByRole('heading', { name: `Prova ${own}` })).toBeVisible();
	expect(await codes(page)).toEqual(['Grupo', 'T']);
});

test('the keyboard alone: choose a field, move it, and change it', async ({ page }, info) => {
	await openProva(page, info, 8);
	const focused = page.locator(':focus');
	const goTo = async (name: string, key: 'Tab' | 'Shift+Tab' = 'Tab') => {
		for (let pressed = 0; pressed < 40; pressed++) {
			await page.keyboard.press(key);
			const at = (await focused.count()) > 0 && (await focused.evaluate((element) => element.getAttribute('aria-label') ?? (element as HTMLInputElement).labels?.[0]?.textContent ?? element.textContent?.trim()));
			if (at === name) return;
		}
		throw new Error(`${key} never reached ${name}`);
	};
	await goTo('Novo campo');
	await page.keyboard.press('Enter');
	await goTo('Subir');
	await page.keyboard.press('Enter');
	await expect.poll(() => codes(page)).toEqual(['CAMPO', 'T']);
	await goTo('T');
	await page.keyboard.press('Enter');
	await goTo('Nome do campo');
	await page.keyboard.press('Control+A');
	await page.keyboard.type('Pelo teclado');
	await expect(judge(page).getByLabel('Pelo teclado')).toHaveValue('10');
	expect(await textNow(page)).toContain('"name": "Pelo teclado"');
});
