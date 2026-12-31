/*
 * The resultado editor: "Colunas" and "Classificação", above the page as the
 * site will show it ("Como fica no site").
 *
 * A resultado is a page of the results site: a table with a line for each
 * car. The invented event 14NE is made anew before each run by
 * baja-php/tests/Support/config-screens-world.php, with many equal
 * resultados, R01 to R40. Each test takes its own. Their columns are Pos,
 * Equipe, Pontos ($PTS_RES) and Dobro (2 * $Pontos), and "Pontos" ranks. Cars
 * 1 to 4 have 100, 50, 25 and 20 points: the best of two times each, 10, 20,
 * 40 and 50 seconds. Car 4 did not finish its second run, which is 9999.
 *
 * What each press does to the text is tested, with every resultado there is,
 * in src/lib/screens/configurar/resultado*.spec.ts. fixtures.ts makes every
 * test here fail when something on the page moves by itself.
 */
import { type Page, type TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { placeOf } from './notas';

const EVENT = '14NE';
const idFor = (info: TestInfo, number: number) => `R${String(number + (info.project.name === 'celular' ? 0 : 20)).padStart(2, '0')}`;
const admin = (info: TestInfo) => (info.project.name === 'celular' ? 'config7' : 'config9');

const list = (page: Page) => page.getByRole('region', { name: 'Lista de colunas' });
const titles = (page: Page) => list(page).locator('tbody button').allTextContents();
const settings = (page: Page) => page.getByRole('region', { name: 'Ajustes da coluna' });
const site = (page: Page) => page.getByRole('group', { name: 'Como fica no site' });
/** The line of a car, by the number of its place in the table. */
const line = (page: Page, number: number) => site(page).locator('tbody tr').nth(number - 1);
const title = (page: Page) => page.getByLabel('Título da coluna');
const formula = (page: Page) => page.getByLabel('Fórmula', { exact: true });
const text = (page: Page) => page.getByLabel('Texto da configuração (JSON)');
const dialog = (page: Page) => page.getByRole('dialog');
const press = (page: Page, name: string) => page.getByRole('button', { name, exact: true }).click();
const choose = (page: Page, name: string) => list(page).getByRole('button', { name, exact: true }).click();

async function openResultado(page: Page, info: TestInfo, number: number) {
	await logIn(page, admin(info));
	await page.goto(`/configurar?evt=${EVENT}&tipo=resultado&id=${EVENT}_${idFor(info, number)}`);
	await expect(list(page)).toBeVisible();
	await expect(line(page, 1)).toContainText('200');
}
async function textNow(page: Page): Promise<string> {
	await press(page, 'JSON');
	return text(page).inputValue();
}

test('columns: a new one, its place, and "Desfazer"', async ({ page }, info) => {
	await openResultado(page, info, 2);
	const before = await textNow(page);
	await press(page, 'Colunas');
	expect(await titles(page)).toEqual(['Pos', 'Equipe', 'Pontos', 'Dobro']);
	await choose(page, 'Dobro');
	await press(page, 'Nova coluna');
	await expect(title(page)).toBeFocused();
	await page.keyboard.type('Metade');
	await page.keyboard.press('Enter');
	await formula(page).fill('$Pontos / 2');
	await expect(site(page).getByRole('columnheader', { name: 'Metade' })).toBeVisible();
	await expect(line(page, 1)).toContainText('50');

	const up = await placeOf(page.getByRole('button', { name: 'Subir', exact: true }));
	await press(page, 'Subir');
	expect(await titles(page)).toEqual(['Pos', 'Equipe', 'Pontos', 'Metade', 'Dobro']);
	expect(await placeOf(page.getByRole('button', { name: 'Subir', exact: true }))).toEqual(up);
	await expect(title(page)).toHaveValue('Metade');

	for (let times = 0; times < 4; times++) await press(page, 'Desfazer');
	expect(await textNow(page)).toBe(before);
	await expect(page.locator('.save p[role=status]')).toHaveText('');
});

/*
 * An award shows columns of a page by their titles. With another title it
 * would show empty cells. The editor says so, twice, and changes no award.
 */
test('another title for a column that is used: here it can follow, in an award somebody has to correct it', async ({ page }, info) => {
	await openResultado(page, info, 1);
	await choose(page, 'Pontos');
	await expect(settings(page)).toContainText('Usada em 1 fórmula, na classificação e em 1 premiação.');
	await title(page).fill('Total');
	await title(page).press('Enter');
	await expect(dialog(page)).toContainText('Neste resultado: 2 lugares');
	await expect(dialog(page)).toContainText('Coluna "Dobro"');
	await expect(dialog(page)).toContainText('Troféus: 1 categoria');
	await expect(dialog(page).getByRole('button', { name: 'Manter "Pontos"' })).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(dialog(page)).toHaveCount(0);
	await expect(title(page)).toHaveValue('Pontos');

	await title(page).fill('Total');
	await title(page).press('Enter');
	await press(page, 'Trocar também nos 2 lugares');
	expect(await titles(page)).toEqual(['Pos', 'Equipe', 'Total', 'Dobro']);
	await choose(page, 'Dobro');
	await expect(formula(page)).toHaveValue('2 * $Total');
	await expect(line(page, 1)).toContainText('200');

	await press(page, 'Conferir e salvar');
	await expect(dialog(page)).toContainText('Troféus: 1 categoria usa a coluna "Pontos", que não existe mais com este título.');
	await expect(dialog(page)).toContainText('Salvar aqui não muda nenhuma premiação.');
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(page.locator('.save p[role=status]')).toContainText('Salvo às');
	// The award still asks for the old title: it gets its column when somebody puts it back.
	await choose(page, 'Total');
	await expect(settings(page)).toContainText('Usada em 1 fórmula e na classificação.');
	await title(page).fill('Pontos');
	await title(page).press('Enter');
	await press(page, 'Trocar também nos 2 lugares');
	await expect(settings(page)).toContainText('e em 1 premiação.');
});

test('a title that is taken is refused next to the box, and removing asks when somebody uses the column', async ({ page }, info) => {
	await openResultado(page, info, 3);
	await choose(page, 'Dobro');
	await title(page).fill('Pontos');
	await title(page).press('Enter');
	await expect(settings(page)).toContainText('Outra coluna já tem este título.');
	await press(page, 'Remover');
	expect(await titles(page), 'nobody used it').toEqual(['Pos', 'Equipe', 'Pontos']);
	await press(page, 'Remover');
	await expect(dialog(page)).toContainText('Classificação: a tabela é ordenada por ela');
	await dialog(page).getByRole('button', { name: 'Manter "Pontos"' }).click();
	expect(await titles(page)).toEqual(['Pos', 'Equipe', 'Pontos']);
});

test('a formula: the mistake, the right name, bold, and a box that never grows', async ({ page }, info) => {
	await openResultado(page, info, 4);
	await choose(page, 'Dobro');
	const status = settings(page).getByRole('status').first();
	const height = (await formula(page).boundingBox())!.height;
	await formula(page).fill('2 * $PTS_REZ');
	await expect(status).toHaveText('$PTS_REZ não existe. Você quis dizer $PTS_RES?');
	await expect(settings(page).locator('.behind mark').first()).toHaveText('$PTS_REZ');
	await press(page, 'Trocar por $PTS_RES');
	await expect(formula(page)).toHaveValue('2 * $PTS_RES');
	await expect(status).toHaveText('');

	await press(page, 'Negrito');
	await expect(formula(page)).toHaveValue("'<b>' . (2 * $PTS_RES) . '</b>'");
	await expect(formula(page)).toBeFocused();
	await expect(line(page, 1).locator('.strong').filter({ hasText: '200' })).toBeVisible();

	await formula(page).fill(Array.from({ length: 30 }, (_, index) => `$PTS_RES * ${index}`).join(' + '));
	expect((await formula(page).boundingBox())!.height, 'a longer formula scrolls inside').toBe(height);
	expect(await formula(page).evaluate((box) => box.scrollHeight > box.clientHeight)).toBe(true);
});

/* On a small phone the window is taller than the screen: its buttons must be in sight anyway. */
test('a ready-made column: the attempts, with the best one in bold', async ({ page }, info) => {
	await openResultado(page, info, 5);
	const before = await textNow(page);
	await press(page, 'Colunas');
	await press(page, 'Colunas prontas');
	if (info.project.name === 'celular') await page.setViewportSize({ width: 360, height: 560 });
	const use = dialog(page).getByRole('button', { name: 'Usar', exact: true });
	await expect(use).toBeInViewport({ ratio: 1 });
	const place = await placeOf(use);
	await dialog(page).getByRole('radio', { name: 'Tentativas, com a melhor em negrito' }).check();
	await use.click();
	await expect(dialog(page), 'nothing without an answer').toBeVisible();
	await dialog(page).getByLabel('Tentativas', { exact: true }).selectOption('T_');
	await expect(use).toBeInViewport({ ratio: 1 });
	expect((await placeOf(use)).x).toBe(place.x);
	await use.click();

	await expect(title(page)).toHaveValue('Tentativas');
	await expect(line(page, 2)).toContainText('25');
	await expect(line(page, 2).locator('.strong').filter({ hasText: /^20$/ })).toBeVisible();
	await expect(line(page, 4)).toContainText('---');
	await press(page, 'Desfazer');
	expect(await textNow(page)).toBe(before);
});

test('the ranking: the other way round, a tie-breaker, and only some cars', async ({ page }, info) => {
	await openResultado(page, info, 6);
	await press(page, 'Classificação');
	await page.getByLabel('Quem vem primeiro').selectOption('O menor valor');
	await expect(line(page, 1)).toContainText('40');
	await page.getByLabel('Desempate', { exact: true }).fill('0 - ');
	await page.getByRole('region', { name: 'O que o desempate pode usar' }).getByText('Duas tentativas').click();
	await page.getByRole('button', { name: /^\$MELHOR/ }).click();
	await expect(page.getByLabel('Desempate', { exact: true })).toHaveValue('0 - $MELHOR');
	// A typed time cannot be offered: the site's filter does not look at it, and would hide every car.
	const only = page.getByLabel('Só mostrar os carros que têm');
	await expect(only.locator('option')).toHaveText(['Mostrar todos', /^MELHOR ·/, /^PTS_RES ·/, /^M ·/]);
	await only.selectOption('MELHOR');
	await expect(site(page).locator('tbody tr')).toHaveCount(4);
	const now = JSON.parse(await textNow(page));
	expect([now.pos, now.pos_order, now.tiebreak, now.filter]).toEqual(['Pontos', 'asc', '0 - $MELHOR', 'MELHOR']);

	await press(page, 'Conferir e salvar');
	await expect(dialog(page)).toContainText('O que muda nos resultados');
	await dialog(page).getByRole('button', { name: 'Voltar ao texto' }).click();
});

test('the provas are one line, as tall as before with others ticked, and open only when pressed', async ({ page }, info) => {
	await openResultado(page, info, 7);
	const summary = page.getByText(/^Provas que ele lê:/);
	await expect(summary).toHaveText('Provas que ele lê: RES');
	await expect(page.getByRole('checkbox', { name: /^RES/ })).toBeHidden();
	const height = (await summary.boundingBox())!.height;
	await summary.click();
	for (const prova of ['A01', 'A02', 'A03', 'A04']) await page.getByRole('checkbox', { name: new RegExp(`^${prova}`) }).check();
	await expect(summary).toHaveText('Provas que ele lê: RES, A01 e mais 3');
	expect((await summary.boundingBox())!.height).toBe(height);
	await page.getByRole('checkbox', { name: /^RES/ }).uncheck();
	await expect(line(page, 1)).not.toContainText('200');
	for (let times = 0; times < 5; times++) await press(page, 'Desfazer');
	await expect(summary).toHaveText('Provas que ele lê: RES');
	await expect(line(page, 1)).toContainText('200');
});

test('a mistake in the JSON locks the other views, and a bracket is only for the JSON', async ({ page }, info) => {
	await openResultado(page, info, 8);
	const before = await textNow(page);
	await text(page).fill(before.replace('"colunas": [', '"colunas": [,'));
	await expect(page.getByText(/O JSON tem um erro na linha \d+/)).toBeVisible();
	await expect(page.getByRole('button', { name: 'Classificação', exact: true })).toBeDisabled();
	await text(page).fill('{"type": "tournament"}');
	await expect(page.getByText('Este resultado é um chaveamento').first()).toBeVisible();
	await press(page, 'Desfazer');
	await press(page, 'Colunas');
	expect(await titles(page)).toEqual(['Pos', 'Equipe', 'Pontos', 'Dobro']);
});

test('what the screen does not show stays, with a way to it', async ({ page }, info) => {
	await openResultado(page, info, 9);
	const before = await textNow(page);
	await text(page).fill(before.replace('"header": "Dobro"', '"sort": "menor", "header": "Dobro"'));
	await press(page, 'Colunas');
	await choose(page, 'Dobro');
	await formula(page).fill('3 * $Pontos');
	await settings(page).getByText('"sort" (como ordenar) só aparece no JSON.').getByRole('button', { name: 'Ver no JSON' }).click();
	await expect(text(page)).toBeFocused();
	expect(JSON.parse(await text(page).inputValue()).colunas[3]).toEqual({ sort: 'menor', header: 'Dobro', val: '3 * $Pontos' });
});

// On the phone too: some people use a keyboard with a tablet.
test('the keyboard alone: choose a column, move it, and change it', async ({ page }, info) => {
	await openResultado(page, info, 10);
	const focused = page.locator(':focus');
	const goTo = async (name: string, key: 'Tab' | 'Shift+Tab' = 'Tab') => {
		for (let pressed = 0; pressed < 60; pressed++) {
			await page.keyboard.press(key);
			const at = (await focused.count()) > 0 && (await focused.evaluate((element) => element.getAttribute('aria-label') ?? (element as HTMLInputElement).labels?.[0]?.textContent ?? element.textContent?.trim()));
			if (at === name) return;
		}
		throw new Error(`${key} never reached ${name}`);
	};
	await goTo('Dobro');
	await page.keyboard.press('Enter');
	await goTo('Subir', 'Shift+Tab');
	await page.keyboard.press('Enter');
	await expect.poll(() => titles(page)).toEqual(['Pos', 'Equipe', 'Dobro', 'Pontos']);
	await goTo('Descer');
	await page.keyboard.press('Enter');
	await expect.poll(() => titles(page)).toEqual(['Pos', 'Equipe', 'Pontos', 'Dobro']);
	await goTo('Título da coluna');
	await page.keyboard.press('Control+A');
	await page.keyboard.type('Vezes dois');
	await page.keyboard.press('Enter');
	await expect.poll(() => titles(page)).toEqual(['Pos', 'Equipe', 'Pontos', 'Vezes dois']);
	await expect(site(page).getByRole('columnheader', { name: 'Vezes dois' })).toBeVisible();
});

test('a new resultado, without writing any JSON', async ({ page }, info) => {
	const own = info.project.name === 'celular' ? 'N1' : 'N2';
	await logIn(page, admin(info));
	await page.goto(`/configurar?evt=${EVENT}&tipo=resultado&novo=1`);
	await page.getByLabel('Código').fill(own);
	await page.getByLabel('Nome', { exact: true }).fill(`Página nova ${own}`);
	await page.getByText('Provas que ele lê: nenhuma').click();
	await page.getByRole('checkbox', { name: /^RES/ }).check();
	await press(page, 'Colunas prontas');
	await press(page, 'Usar');
	expect(await titles(page)).toEqual(['Pos', '#', 'Equipe']);
	await choose(page, 'Equipe');
	await press(page, 'Colunas prontas');
	await dialog(page).getByRole('radio', { name: 'Pontos, com duas casas' }).check();
	await dialog(page).getByLabel('Valor').selectOption('PTS_RES');
	await press(page, 'Usar');
	await press(page, 'Classificação');
	await page.getByLabel('Classificar pela coluna').selectOption('Pontos');
	await expect(line(page, 1)).toContainText('100');
	await press(page, 'Conferir e criar');
	await dialog(page).getByRole('button', { name: 'Criar' }).click();
	await expect(page.getByRole('heading', { name: `Resultado ${EVENT}_${own}` })).toBeVisible();
	expect(await titles(page)).toEqual(['Pos', '#', 'Equipe', 'Pontos']);
});

/* On a slow connection the answer comes when the person has stopped, and may be about to press something. */
test('a late answer of the server moves nothing', async ({ page, context }, info) => {
	await context.route('**/api/app/config/**', async (route) => {
		await new Promise((resolve) => setTimeout(resolve, 700));
		await route.continue();
	});
	await openResultado(page, info, 11);
	await choose(page, 'Dobro');
	const problems = await placeOf(page.getByRole('button', { name: /^Problemas/ }));
	await formula(page).fill('$NADA + 1');
	await expect(settings(page).getByRole('status').first()).toContainText('$NADA não existe');
	expect(await placeOf(page.getByRole('button', { name: /^Problemas/ }))).toEqual(problems);
	await formula(page).fill("$Pontos . '<br>' . $Pontos . '<br>' . $Pontos");
	await expect(line(page, 1)).toContainText('100');
	await expect(settings(page).getByRole('status').first()).toHaveText('');
	expect(await placeOf(page.getByRole('button', { name: /^Problemas/ }))).toEqual(problems);
});

test('somebody who configures one event opens no resultado of another', async ({ page }, info) => {
	await logIn(page, admin(info));
	await page.goto('/configurar?evt=26BR&tipo=resultado&id=26BR_GER');
	await expect(page.locator('.notice')).toContainText('Não há nada aqui para você');
	await expect(text(page)).toHaveCount(0);
});

/* After the event ends nothing in it changes any more (BAJAAPP-160). 14SU is the invented event that ended. */
test('in a finished event the resultado is its text, only to read', async ({ page }, info) => {
	await logIn(page, admin(info));
	await page.goto('/configurar?evt=14SU&tipo=resultado&id=14SU_A01');
	await expect(text(page)).toHaveValue(/PTS_A01/);
	await expect(text(page)).not.toBeEditable();
	await expect(list(page), 'the forms that change it are not there').toHaveCount(0);
	await page.getByText('Provas que ele lê: A01').click();
	await expect(page.getByRole('checkbox', { name: 'A01 · Prova A01' })).toBeChecked();
	await expect(page.getByRole('checkbox', { name: 'A01 · Prova A01' })).toBeDisabled();
	await expect(page.getByRole('button', { name: 'Conferir e salvar' })).toHaveCount(0);
});
