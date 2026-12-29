/*
 * An organiser edits the links of an event's page: what they see and do.
 *
 * The invented events 14L1 to 14L8 are made anew before each run by
 * baja-php/tests/Support/config-screens-world.php. The phone's run uses the
 * first four and the computer's the others, so that they do not get in each
 * other's way:
 *
 *   1st  no links yet
 *   2nd  regulation, two bulletins, a hidden map, and a name with HTML in it
 *   3rd  a copy of the 2nd, as a cloned event is
 *   4th  the same as the 2nd
 *
 * What is stored and who may do it is tested with the database
 * (baja-php/tests/Prova/Db/EventLinksTest.php).
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';

const isPhone = (info: TestInfo) => info.project.name === 'celular';
const eventFor = (info: TestInfo, number: 1 | 2 | 3 | 4) => `14L${isPhone(info) ? number : number + 4}`;
const admin = (info: TestInfo, number: 1 | 2 | 3) => `config${isPhone(info) ? number : number + 3}`;

const screenOf = (event: string) => `/configurar?evt=${event}&tipo=links`;
const status = (page: Page) => page.locator('.save p[role=status]');
const dialog = (page: Page) => page.getByRole('dialog');
const section = (page: Page, title: string) => page.getByRole('region', { name: title });
const names = (page: Page, title: string) => section(page, title).getByLabel('Nome', { exact: true }).evaluateAll((fields) => fields.map((field) => (field as HTMLInputElement).value));

async function reviewAndSave(page: Page) {
	await page.getByRole('button', { name: 'Conferir e salvar' }).click();
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(status(page)).toContainText('Salvo às');
}

/** Goes to a button with Tab, as somebody without a mouse does. */
async function tabTo(page: Page, name: string) {
	const button = page.getByRole('button', { name, exact: true });
	for (let presses = 0; presses < 60; presses++) {
		if (await button.evaluate((element) => element === document.activeElement)) return;
		await page.keyboard.press('Tab');
	}
	throw new Error(`the keyboard never got to "${name}"`);
}

test('the first link of an event, from the list of what can be configured to the public page', async ({ page }, info) => {
	const event = eventFor(info, 1);
	await logIn(page, admin(info, 1));
	await page.goto(`/configurar?evt=${event}`);
	await page.getByRole('link', { name: 'Links do evento' }).click();
	await page.getByRole('button', { name: 'Adicionar link em Regulamento' }).click();
	const name = section(page, 'Regulamento').getByLabel('Nome', { exact: true });
	await expect(name).toBeFocused();
	await name.fill('Regulamento 2027');
	const address = section(page, 'Regulamento').getByLabel('Endereço', { exact: true });

	// A wrong address: said beside the field, and nothing is saved.
	for (const wrong of ['http://example.org/r.pdf', 'javascript:alert(1)']) {
		await address.fill(wrong);
		await page.getByRole('button', { name: 'Conferir e salvar' }).click();
		await expect(status(page)).toHaveText('Nada foi salvo: há um link para corrigir.');
		await expect(address).toBeFocused();
		await expect(section(page, 'Regulamento')).toContainText('O endereço precisa começar com https://.');
	}
	await address.fill('https://www.example.org/r.pdf');

	// The preview is the public page's own drawing.
	await page.getByRole('button', { name: 'Conferir e salvar' }).click();
	await expect(dialog(page)).toContainText('Entrou em Regulamento: “Regulamento 2027”');
	await expect(dialog(page).getByRole('link', { name: /Regulamento 2027/ })).toContainText('example.org');
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(status(page)).toContainText('Salvo às');

	await page.getByRole('link', { name: 'Ver a página do evento' }).click();
	await expect(page.getByRole('link', { name: /Regulamento 2027/ })).toHaveAttribute('href', 'https://www.example.org/r.pdf');
	await page.goto(screenOf(event));
	await page.getByRole('button', { name: 'Histórico' }).click();
	await expect(dialog(page)).toContainText(admin(info, 1));
	await dialog(page).getByRole('button', { name: 'O que mudou' }).click();
	await expect(dialog(page)).toContainText('Entrou em Regulamento');
});

test('order, hide and remove with the keyboard alone', async ({ page }, info) => {
	const event = eventFor(info, 2);
	await logIn(page, admin(info, 2));
	await page.goto(screenOf(event));
	await expect(page.getByRole('heading', { name: 'Links do evento' })).toBeVisible();

	await tabTo(page, 'Descer Informativo 1');
	await page.keyboard.press('Enter');
	expect(await names(page, 'Informativos')).toEqual(['Informativo 2', 'Informativo 1']);
	// The keyboard stays on the button, and at the end of the list it does nothing.
	const down = page.getByRole('button', { name: 'Descer Informativo 1' });
	await expect(down).toBeFocused();
	await expect(down).toHaveAttribute('aria-disabled', 'true');
	await page.keyboard.press('Enter');
	expect(await names(page, 'Informativos')).toEqual(['Informativo 2', 'Informativo 1']);

	// Removed, and put back with "Desfazer".
	await tabTo(page, 'Remover Informativo 1');
	await page.keyboard.press('Enter');
	await expect(status(page)).toHaveText('Informativo 1 saiu da lista. Nada foi salvo ainda.');
	await expect(page.getByRole('button', { name: 'Desfazer' })).toBeFocused();
	await page.keyboard.press('Enter');
	expect(await names(page, 'Informativos')).toEqual(['Informativo 2', 'Informativo 1']);

	const isShown = section(page, 'Regulamento').getByRole('switch', { name: 'Mostrar na página' });
	await isShown.focus();
	await page.keyboard.press('Space');
	await expect(isShown).not.toBeChecked();
	await tabTo(page, 'Conferir e salvar');
	await page.keyboard.press('Enter');
	await expect(dialog(page)).toContainText('“Regulamento” deixa de aparecer na página');
	await expect(dialog(page)).toContainText('Nova ordem em Informativos: “Informativo 2”, “Informativo 1”');
	await tabTo(page, 'Salvar');
	await page.keyboard.press('Enter');
	await expect(status(page)).toContainText('Salvo às');

	await page.goto(`/evento?evt=${event}`);
	await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Informativos', 'Outros']);
	await expect(page.locator('section .name')).toHaveText(['Informativo 2', 'Informativo 1', '<b>Hotéis</b> & "camping"']);
});

test('links copied from another event are not public before somebody checks them', async ({ page }, info) => {
	const event = eventFor(info, 3);
	await page.goto(`/evento?evt=${event}`);
	await expect(page.getByRole('link', { name: 'Ver os resultados' })).toBeVisible();
	await expect(page.locator('section')).toHaveCount(0);

	await logIn(page, admin(info, 3));
	await page.goto(screenOf(event));
	await expect(page.getByText(`Estes links vieram do evento ${eventFor(info, 2)}`)).toBeVisible();
	await page.getByRole('button', { name: 'Já conferi' }).click();
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(status(page)).toContainText('Salvo às');
	await expect(page.getByRole('button', { name: 'Já conferi' })).toHaveCount(0);

	// The browser may keep the public answer for a few seconds.
	await expect(async () => {
		await page.goto(`/evento?evt=${event}`);
		await expect(page.locator('section')).toHaveCount(3, { timeout: 1000 });
	}).toPass({ timeout: 20_000 });
	await expect(page.getByText('Mapa que ainda muda')).toHaveCount(0);
});

test('two people at once: the second one sees what the first one did, and loses nothing', async ({ page, browser }, info) => {
	const event = eventFor(info, 4);
	await logIn(page, admin(info, 1));
	await page.goto(screenOf(event));
	await section(page, 'Regulamento').getByLabel('Nome', { exact: true }).fill('Regulamento, minha versão');

	const other = await browser.newContext({ baseURL: 'http://app.baja.local' });
	const theirs = await other.newPage();
	await logIn(theirs, admin(info, 2));
	await theirs.goto(screenOf(event));
	await section(theirs, 'Informativos').getByLabel('Nome', { exact: true }).first().fill('Informativo da outra pessoa');
	await reviewAndSave(theirs);
	await other.close();

	await page.getByRole('button', { name: 'Conferir e salvar' }).click();
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog(page)).toContainText('Outra pessoa salvou antes');
	await expect(dialog(page)).toContainText(admin(info, 2));
	await expect(dialog(page)).toContainText('Mudou o nome: “Informativo 1” → “Informativo da outra pessoa”');
	await dialog(page).getByRole('button', { name: 'Continuar com a minha lista' }).click();
	// What was typed is still there, and saving it says what it would undo.
	expect(await names(page, 'Regulamento')).toEqual(['Regulamento, minha versão']);
	await page.getByRole('button', { name: 'Conferir e salvar' }).click();
	await expect(dialog(page)).toContainText('Mudou o nome: “Informativo da outra pessoa” → “Informativo 1”');
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(status(page)).toContainText('Salvo às');
});
