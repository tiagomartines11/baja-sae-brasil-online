/*
 * The kitchen: what the caterer reads, and who gives names to what people
 * wrote. In a real browser, against the real API and database.
 *
 * WHO IS WHO (seed-kitchen.php). In "Cozinha de celular", Nara is vegan and
 * wrote "amendoim", Otto wrote "Amendoim", Pilar wrote "não gosto de amendoim",
 * and Quico said nothing and has no day yet. "bufe" is the caterer, with the
 * kitchen's role and none of HR's. "rh" may read who wrote what. "rh2" is of HR
 * too, and may not.
 *
 * Who may read what is checked by the server (KitchenTest). Here: that the
 * pages work for a person, and that nothing they say is false.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, slowAnswers, told } from './volunteers';

const KITCHEN = '/gestao/cozinha';
const eventPicker = (page: Page) => page.getByRole('combobox', { name: 'Evento', exact: true });
const labelOf = (info: TestInfo) => ({ label: `Cozinha de ${info.project.name}: Etapa presencial` });
/** The numbers of one line of the caterer's table: all, each day, no day yet. */
const line = (page: Page, name: string) => page.getByRole('row').filter({ has: page.getByRole('rowheader', { name, exact: true }) }).getByRole('cell');

/** The list of this device's event, as whoever may read it finds it. */
async function openList(page: Page, who: string, info: TestInfo) {
	await openAs(page, accountOf(who, info), KITCHEN);
	await eventPicker(page).selectOption(labelOf(info));
	await expect(page.getByText(`Cozinha de ${info.project.name}: Etapa presencial`, { exact: true }).last()).toBeVisible();
	await expect(page.getByRole('table')).toBeVisible();
}

test.beforeEach(({ page }) => slowAnswers(page));

test('the caterer reads how many, never who, and has nothing of HR', async ({ page }, info) => {
	await openList(page, 'bufe', info);
	// Four people. Three work on the first day, and Quico has no day yet.
	await expect(line(page, 'Todas as pessoas')).toHaveText(['4', '3', '0', '0', '1']);
	await expect(line(page, 'Vegana')).toHaveText(['1', '1', '0', '0', '0']);
	await expect(line(page, 'Não respondeu')).toHaveText(['1', '0', '0', '0', '1']);
	const main = page.getByRole('main');
	for (const secret of ['Nara', 'Otto', 'Pilar', 'Quico']) await expect(main).not.toContainText(secret);
	await expect(main.getByRole('link', { name: 'Dar nome ao que escreveram' })).toHaveCount(0);
	// The other page is not theirs, also by its address.
	await page.goto(`${KITCHEN}/nomes`);
	await expect(page.getByText('Não há lista para você aqui')).toBeVisible();
	// The menu has the way here, and none to HR's pages.
	await page.getByRole('button', { name: 'Menu' }).click();
	await expect(page.getByRole('link', { name: 'Lista da cozinha' })).toBeVisible();
	await expect(page.getByRole('link', { name: 'Gestão de voluntários' })).toHaveCount(0);
});

test('a header sorts the list: up, down, and back, with the total always last', async ({ page }, info) => {
	await openList(page, 'bufe', info);
	const header = page.getByRole('columnheader', { name: 'Pessoas' });
	const names = () => page.locator('tbody th[scope=row]').allTextContents();
	const usual = await names();
	expect(usual.at(-1)).toBe('Todas as pessoas');
	const widths = () => page.locator('thead th').evaluateAll((cells) => cells.map((cell) => cell.getBoundingClientRect().width));
	const before = await widths();

	const orders: string[][] = [];
	for (const sorted of ['ascending', 'descending', 'none']) {
		await header.getByRole('button').click();
		await expect(header).toHaveAttribute('aria-sort', sorted);
		// The arrow has its room from the start: no column changes its width.
		expect(await widths()).toEqual(before);
		orders.push(await names());
	}
	// Only one restriction here (Vegana), so what moves is the group below it: 3 wrote something, nobody ticked without writing, 1 said nothing.
	expect(orders[0]).toEqual(['Vegana', 'Marcou “Outra” e não escreveu qual', 'Não respondeu', 'Escreveu algo que a organização ainda vai conferir', 'Todas as pessoas']);
	expect(orders[1]).toEqual(['Vegana', 'Escreveu algo que a organização ainda vai conferir', 'Não respondeu', 'Marcou “Outra” e não escreveu qual', 'Todas as pessoas']);
	expect(orders[2]).toEqual(usual);
});

test('on paper there is only the list', async ({ page }, info) => {
	await openList(page, 'bufe', info);
	const menu = page.getByRole('button', { name: 'Menu' });
	await expect(menu).toBeVisible();
	// The button asks the browser to print. A test has no printer, so the paper's look is switched on by hand.
	await page.evaluate(() => { window.print = () => { document.title = 'Pediu para imprimir'; }; });
	await page.getByRole('button', { name: 'Imprimir' }).click();
	await page.emulateMedia({ media: 'print' });
	await expect(page).toHaveTitle('Pediu para imprimir');
	await expect(page.getByRole('table')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Imprimir' })).toBeHidden();
	await expect(menu).toBeHidden();
	// Black: in the dark theme the letters are almost white, and so is paper.
	await expect(line(page, 'Vegana').first()).toHaveCSS('color', 'rgb(0, 0, 0)');
});

test('the list as a text for WhatsApp, for whoever cooks and does not log in', async ({ page }, info) => {
	await openList(page, 'bufe', info);
	await page.getByRole('button', { name: 'Copiar para o WhatsApp' }).click();
	const dialog = page.getByRole('dialog', { name: 'Copiar para o WhatsApp' });
	const text = dialog.getByRole('textbox', { name: 'Texto para o WhatsApp' });
	await expect(text).toHaveValue(/^Restrições alimentares\nCozinha de /);
	await dialog.getByRole('button', { name: 'Copiar', exact: true }).click();
	await expect(dialog).toHaveCount(0);
	await expect(page.getByText('Copiado. Agora cole na conversa do WhatsApp.')).toBeVisible();

	// Pasted for real, as in a conversation: that the page says "Copiado" proves nothing.
	await page.evaluate(() => {
		const chat = document.createElement('textarea');
		chat.id = 'chat';
		document.querySelector('main')!.append(chat);
	});
	const chat = page.locator('#chat');
	await chat.focus();
	await page.keyboard.press('Control+V');
	// The made-up event is always as many days ahead of today: its date is another one tomorrow.
	const [, month, day] = told.firstDay.split('-');
	await expect(chat).toHaveValue(new RegExp(`Copiado em \\d\\d/\\d\\d às \\d\\d:\\d\\d\\n\\n\\S+, ${day}/${month}: 3 pessoas\\n- Vegana: 1\\n`));
	await expect(chat).toHaveValue(/Ainda sem dia definido: 1 pessoa\n- Não respondeu: 1\n/);
	await expect(chat).not.toHaveValue(/Nara|Otto|Pilar|Quico/);
});

test('without a connection, or when the browser refuses, nothing says that it was copied', async ({ page }, info) => {
	await openList(page, 'bufe', info);
	const dialog = page.getByRole('dialog', { name: 'Copiar para o WhatsApp' });
	const copy = dialog.getByRole('button', { name: 'Copiar', exact: true });

	// The connection drops after the page opened. The numbers on the page are not good enough to send.
	await page.route('**/kitchen/list*', (route) => route.abort());
	await page.getByRole('button', { name: 'Copiar para o WhatsApp' }).click();
	await expect(dialog.getByText('Não foi possível abrir esta página')).toBeVisible();
	await copy.click();
	await expect(dialog.getByText('Os números ainda não chegaram.')).toBeVisible();
	await page.unroute('**/kitchen/list*');
	await dialog.getByRole('button', { name: 'Tentar de novo' }).click();
	await expect(dialog.getByRole('textbox')).toHaveValue(/Vegana: 1/);

	// A browser that lets nobody copy, neither the new way nor the old one:
	// the text is selected, to be copied by hand.
	await page.evaluate(() => {
		navigator.clipboard.writeText = () => Promise.reject(new Error('refused'));
		document.execCommand = () => false;
	});
	await copy.click();
	await expect(dialog.getByRole('alert')).toHaveText('O navegador não deixou copiar. O texto está selecionado: copie por ele.');
	expect(await dialog.getByRole('textbox').evaluate((box: HTMLTextAreaElement) => box.selectionEnd - box.selectionStart)).toBeGreaterThan(100);
});

test('giving names: a new one, the suggestion of the same text, and another opinion', async ({ page }, info) => {
	await openList(page, 'rh', info);
	await page.getByRole('link', { name: 'Dar nome ao que escreveram' }).click();
	const message = page.getByRole('main').locator('p.message');
	const person = (name: string) => page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: `${name} ${info.project.name}` }) });

	// Nobody reads an answer without saying what for.
	await page.getByRole('button', { name: 'Ver respostas' }).click();
	await expect(message).toHaveText('Escreva para que você precisa ver isto.');
	await page.getByLabel('Para que você precisa ver isto?').fill('Preparar a lista do bufê');
	await page.getByRole('button', { name: 'Ver respostas' }).click();
	await expect(page.getByText('3 textos ainda sem nome.')).toBeVisible();
	await expect(person('Quico Quieto')).toHaveCount(0);

	// A new name. What Nara wrote is still there, as she wrote it.
	await person('Nara Nozes').getByRole('button', { name: /^Dar nome/ }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('checkbox', { name: 'Outra' })).toHaveCount(0);
	await dialog.getByLabel('Outro nome').fill('Alergia a amendoim');
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(dialog).toHaveCount(0);
	await expect(person('Nara Nozes')).toContainText('Para a cozinha: Alergia a amendoim');
	await expect(person('Nara Nozes').getByRole('blockquote')).toHaveText('amendoim');

	// Otto wrote the same: it is suggested, and still counts as waiting. Pilar did not.
	await expect(person('Otto Omelete')).toContainText('Ainda sem nome. Outro texto igual é Alergia a amendoim.');
	await expect(person('Pilar Pimenta')).not.toContainText('Outro texto igual');
	await expect(page.getByText('2 textos ainda sem nome.')).toBeVisible();
	await person('Otto Omelete').getByRole('button', { name: /^Confirmar/ }).click();
	await expect(message).toContainText('Otto Omelete');
	await expect(person('Otto Omelete')).toContainText('Para a cozinha: Alergia a amendoim');
	// "Confirmar" is gone, and the keyboard is still at Otto.
	await expect(person('Otto Omelete').getByRole('button', { name: /^Mudar nome/ })).toBeFocused();

	// Pilar only dislikes it. An option that says nothing to a cook is refused, in the dialog.
	await person('Pilar Pimenta').getByRole('button', { name: /^Dar nome/ }).click();
	await dialog.getByLabel('Outro nome').fill('Outra');
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(dialog.getByRole('alert')).toContainText('não diz à cozinha o que é');
	await dialog.getByLabel('Outro nome').fill('Sem amendoim no prato');
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(page.getByText('Nenhum texto sem nome nesta lista.')).toBeVisible();

	// The caterer reads the three at once.
	await page.getByRole('link', { name: 'Voltar para a lista da cozinha' }).click();
	await expect(line(page, 'Alergia a amendoim').first()).toHaveText('2');
	await expect(line(page, 'Sem amendoim no prato').first()).toHaveText('1');
	await expect(line(page, 'Escreveu algo que a organização ainda vai conferir').first()).toHaveText('0');
});

test('HR without the permission is told so', async ({ page }, info) => {
	await openAs(page, accountOf('rh2', info), KITCHEN);
	await expect(page.getByText('Não há lista para você aqui')).toBeVisible();
	await expect(page.getByRole('table')).toHaveCount(0);
});
