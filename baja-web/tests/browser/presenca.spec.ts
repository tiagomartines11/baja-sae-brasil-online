/*
 * Who came to work, day by day: the leader on a phone with a bad signal, HR on
 * any activity, and what goes into people's history. In a real browser,
 * against the real API.
 *
 * WHO IS WHO (seed-attendance.php). Aline, Breno and Célia work in Projeto,
 * and Dário in Final, on all three days. Each test has an event of its own,
 * and a leader who leads Projeto in it. "rh" is of HR.
 *
 * THE SIGNAL. `noSignal` makes the address that saves marks fail as it does
 * when a phone has no internet. The rest goes on working, so the test can still
 * open pages.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, expectLoggedInAs, fillLogin, test } from './fixtures';
import { accountOf, openAs, openMenus, roundPicker, slowAnswers, STEPS } from './volunteers';

const LEADING = '/voluntarios/lideranca';
const MARK = '**/attendance/mark';
const button = (within: Page | ReturnType<Page['getByRole']>, name: string | RegExp) => within.getByRole('button', { name, exact: true });
const row = (page: Page, name: string) => page.getByRole('main').getByRole('listitem').filter({ hasText: `${name} Presente` });
const bar = (page: Page) => page.getByRole('main').getByRole('status').filter({ hasText: /salv|Salv|só neste aparelho|Cada marca/ });
const isChosen = (page: Page, name: string, mark: string) => expect(button(row(page, name), mark)).toHaveAttribute('aria-pressed', 'true');
const noSignal = (page: Page) => page.route(MARK, (route) => route.abort('internetdisconnected'));
/** What this browser keeps about marks. */
const kept = (page: Page) => page.evaluate(() => Object.entries(localStorage).filter(([key]) => key.includes('presenca')).map((entry) => entry.join(' ')));

async function openAsHr(page: Page, info: TestInfo, event: string, link: string) {
	await openAs(page, accountOf('rh', info), STEPS);
	await roundPicker(page).selectOption({ label: `${event} de ${info.project.name}: Etapa presencial` });
	await expect(page).toHaveURL(/rodada=\d+/);
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await openMenus(page); // During the event the step opens on "Dia".
	await page.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name: link }).click();
}

test.beforeEach(({ page }) => slowAnswers(page));

test('a leader marks everybody at once, and then the exceptions', async ({ page }, info) => {
	await openAs(page, accountOf('lidermarca', info), LEADING);
	// During the event the page opens on who came, today. Dário is not in Projeto.
	await expect(button(page, 'Presença')).toHaveAttribute('aria-pressed', 'true');
	await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(3);
	await expect(row(page, 'Dário')).toHaveCount(0);
	await expect(row(page, 'Aline')).toContainText('08:00 às 18:00');
	await expect(row(page, 'Aline')).toContainText('Não conferido');
	await expect(page.getByRole('main')).not.toContainText(/faltou|rodada/i);

	// Célia is marked first. "Everybody" is who nobody marked yet.
	await button(row(page, 'Célia'), 'Não veio').click();
	await button(page, 'Marcar os 2 que faltam como Veio').click();
	await isChosen(page, 'Aline', 'Veio');
	await isChosen(page, 'Célia', 'Não veio');
	await button(page, 'Desfazer').click();
	await expect(row(page, 'Aline')).toContainText('Não conferido');
	await button(page, 'Marcar os 2 que faltam como Veio').click();
	await button(row(page, 'Breno'), 'Parte do dia').click();
	await expect(button(page, 'Todos conferidos')).toBeDisabled();
	await expect(bar(page)).toContainText('Tudo salvo às');
	await expect(row(page, 'Aline')).toContainText(`Salvo por ${accountOf('lidermarca', info)}`);
	expect(await kept(page)).toEqual([]);

	// It is on the server, and not only here.
	await page.reload();
	await isChosen(page, 'Breno', 'Parte do dia');
	await isChosen(page, 'Célia', 'Não veio');
	await button(page, 'Tirar a marca de Breno Presente ' + info.project.name).click();
	await expect(row(page, 'Breno')).toContainText('Não conferido');
	await expect(button(page, 'Marcar o que falta como Veio')).toBeEnabled();

	// Tomorrow nobody came yet.
	await page.getByRole('group', { name: 'Dia' }).getByRole('button').last().click();
	await expect(page.getByText('A presença é marcada no próprio dia, ou depois.')).toBeVisible();
	await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(3);
	await expect(button(page, 'Veio')).toHaveCount(0);
});

test('without a signal nothing is lost, and nobody else sees or sends it', async ({ page }, info) => {
	// Three logins on one phone.
	test.slow();
	const leader = accountOf('lidersemsinal', info);
	await openAs(page, leader, LEADING);
	await noSignal(page);
	await button(row(page, 'Aline'), 'Veio').click();
	await button(row(page, 'Breno'), 'Não veio').click();
	await expect(bar(page)).toContainText('Sem conexão: 2 marcas só neste aparelho.');
	await expect(row(page, 'Aline')).toContainText('Só neste aparelho');
	// Codes and no names.
	const stored = (await kept(page)).join();
	expect(stored).toContain('"mark":"came"');
	expect(stored).not.toMatch(/Aline|Breno|Presente|vol-/);

	// Closing the page and opening it again.
	await page.reload();
	await isChosen(page, 'Breno', 'Não veio');
	await expect(bar(page)).toContainText('2 marcas só neste aparelho');

	// Logging out warns first.
	const logOut = async () => {
		if (info.project.name === 'celular') await button(page, 'Menu').click();
		await page.getByRole('button', { name: 'Sair', exact: true }).filter({ visible: true }).click();
	};
	await logOut();
	const warning = page.getByRole('dialog', { name: '2 marcas de presença não foram enviadas' });
	await button(warning, 'Ficar').click();
	await expect(warning).toHaveCount(0);
	await expectLoggedInAs(page, leader);
	if (info.project.name === 'celular') await page.reload(); // The menu is open.
	await logOut();
	await button(warning, 'Sair mesmo assim').click();
	await expect(page.getByRole('link', { name: 'Entrar' }).first()).toBeVisible();

	// Somebody else on this phone, with a signal: nothing is sent, and nothing is seen.
	await page.unroute(MARK);
	const sent: string[] = [];
	page.on('request', (request) => request.url().includes('/attendance/mark') && sent.push(request.url()));
	await openAs(page, accountOf('lidermarca', info), LEADING);
	await expect(button(page, 'Presença')).toBeVisible();
	await expect(bar(page)).toHaveText('Cada marca é salva na hora.');
	await expect(page.getByText('só neste aparelho')).toHaveCount(0);
	await logOut();
	await expect(page.getByRole('link', { name: 'Entrar' }).first()).toBeVisible();
	expect(sent).toEqual([]);
	expect(await kept(page)).toHaveLength(1);

	// The leader is back, on another page. The marks go by themselves.
	await page.goto('/entrar');
	const arrives = page.waitForResponse(MARK);
	await fillLogin(page, leader);
	expect((await arrives).ok()).toBe(true);
	await expect.poll(() => kept(page)).toEqual([]);
	await page.goto(LEADING);
	await isChosen(page, 'Aline', 'Veio');
	await expect(row(page, 'Aline')).toContainText('Salvo por');
});

test('a day that was open can be opened again without a signal', async ({ page }, info) => {
	await openAs(page, accountOf('lidersemsinal', info), LEADING);
	const days = page.getByRole('group', { name: 'Dia' }).getByRole('button');
	await expect(row(page, 'Aline')).toBeVisible();
	await days.first().click();
	await expect(days.first()).toHaveAttribute('aria-pressed', 'true');
	await expect(row(page, 'Aline')).toBeVisible();
	await page.route('**/attendance/day?**', (route) => route.abort('internetdisconnected'));
	await days.nth(1).click();
	await expect(page.getByText(/^Sem conexão: esta é a lista das \d\d:\d\d\. Você pode marcar\.$/)).toBeVisible();
	await expect(row(page, 'Aline')).toBeVisible();
	// The third was never open.
	await days.last().click();
	await expect(page.getByRole('alert')).toContainText('Não foi possível abrir este dia');
	await page.unroute('**/attendance/day?**');
	await button(page, 'Tentar de novo').click();
	await expect(row(page, 'Aline')).toBeVisible();
});

test('two people marked the same person: both are shown, and the leader chooses', async ({ page, browser }, info) => {
	test.slow();
	await openAs(page, accountOf('liderduas', info), LEADING);
	await expect(row(page, 'Aline')).toContainText('Não conferido');

	// Meanwhile HR marks two of them, on its own page.
	const hr = await (await browser.newContext()).newPage();
	await openAsHr(hr, info, 'Presença a Dois', 'Presença');
	await button(hr, 'Projeto').click();
	for (const name of ['Aline', 'Breno']) await button(row(hr, name), 'Não veio').click();
	await expect(bar(hr)).toContainText('Tudo salvo às');

	// The leader's page does not know. Nothing is written over.
	for (const name of ['Aline', 'Breno']) await button(row(page, name), 'Veio').click();
	await expect(row(page, 'Aline')).toContainText('Já havia outra marca. Qual fica?');
	await expect(bar(page)).toContainText('2 marcas não foram salvas e precisam de você.');
	await row(page, 'Aline').getByRole('button', { name: `Não veio de ${accountOf('rh', info)}` }).click();
	await isChosen(page, 'Aline', 'Não veio');
	// The other one in the window, which has them all.
	await button(page, 'Ver').click();
	const dialog = page.getByRole('dialog', { name: 'Marcas que não foram salvas' });
	await expect(dialog).toContainText(`Breno Presente ${info.project.name}, Projeto`);
	await button(dialog, 'Veio, a sua').click();
	await expect(dialog).toContainText('Não falta nenhuma.');
	await button(dialog, 'Fechar').click();
	await isChosen(page, 'Breno', 'Veio');
	await expect(bar(page)).toContainText('Tudo salvo às');

	await hr.reload();
	await expect(hr.getByRole('region', { name: 'Quem não veio' })).toContainText('Aline Presente');
	await expect(hr.getByRole('region', { name: 'Quem não veio' })).not.toContainText('Breno');
	await hr.context().close();
});

test('after the event: two more days for the leader, and then the history', async ({ page, browser }, info) => {
	test.slow();
	// It ended yesterday. The leader has only this left: no phones and no demand.
	const leader = await (await browser.newContext()).newPage();
	await slowAnswers(leader);
	await openAs(leader, accountOf('lideracabou', info));
	await button(leader, 'Menu').click();
	await leader.getByRole('link', { name: 'Atividades que lidero' }).click();
	await expect(leader.getByText(/^Você pode marcar e corrigir até /)).toBeVisible();
	await expect(button(leader, 'Demanda')).toHaveCount(0);
	await expect(button(leader, 'Quem vai trabalhar')).toHaveCount(0);
	await button(row(leader, 'Aline'), 'Veio').click();
	await button(row(leader, 'Breno'), 'Parte do dia').click();
	await button(row(leader, 'Célia'), 'Não veio').click();
	await expect(bar(leader)).toContainText('Tudo salvo às');

	// HR reads the last day: Projeto is done, and nobody marked Final.
	await openAsHr(page, info, 'Presença Encerrada', 'Presença');
	const cells = (name: string) => page.getByRole('row').filter({ has: page.getByRole('rowheader', { name }) }).getByRole('cell');
	await expect(page.getByText('1 de 2 atividades conferidas.')).toBeVisible();
	await expect(cells('Projeto')).toHaveText(['0', '1', '1', '1', '3']);
	await expect(cells('Final')).toHaveText(['1', '0', '0', '0', '1']);
	await expect(cells('Todas as atividades')).toHaveText(['1', '1', '1', '1', '4']);
	await expect(page.getByRole('region', { name: 'Quem veio só parte do dia' })).toContainText('Na alocação: 08:00 às 18:00');
	const names = page.getByRole('rowheader');
	const before = await names.allTextContents();
	await page.getByRole('columnheader', { name: 'Pessoas' }).getByRole('button').click();
	await expect(names).toHaveText(['Final', 'Projeto', 'Todas as atividades']);
	await page.getByRole('columnheader', { name: 'Pessoas' }).getByRole('button').click();
	await expect(names).toHaveText(['Projeto', 'Final', 'Todas as atividades']);
	await page.getByRole('columnheader', { name: 'Pessoas' }).getByRole('button').click();
	await expect(names).toHaveText(before);

	// The browser's "back" goes from the list to the summary.
	await button(page, 'Projeto').click();
	await expect(row(page, 'Breno')).toBeVisible();
	await page.goBack();
	await expect(cells('Projeto')).toHaveText(['0', '1', '1', '1', '3']);

	// Three days of four people. Of the last one three are marked: two came, one did not. Nobody marked the other nine.
	await page.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name: 'Depois do evento' }).click();
	const count = (name: string) => page.getByRole('main').locator('dl > div').filter({ hasText: name }).getByRole('definition');
	await expect(page.getByText('A presença ainda pode mudar')).toBeVisible();
	await expect(count('Veio, o dia todo ou parte')).toHaveText('2');
	await expect(count('Não veio')).toHaveText('1');
	await expect(count('Não conferido')).toHaveText('9');
	await button(page, 'Gravar no histórico').click();
	const dialog = page.getByRole('dialog', { name: 'Gravar 11 registros?' });
	await expect(dialog).toContainText('9 registros não foram conferidos e ficam como “alocado”.');
	await button(dialog, 'Gravar').click();
	await expect(dialog.getByRole('status')).toHaveText('11 registros gravados.');
	await button(dialog, 'Pronto').click();
	await expect(button(page, 'Gravar no histórico')).toBeDisabled();

	// Aline did not come after all. Written again, the history is corrected.
	await button(row(leader, 'Aline'), 'Não veio').click();
	await expect(row(leader, 'Aline')).toContainText('Salvo por');
	await expect(bar(leader)).toContainText('Tudo salvo às');
	await page.reload();
	await expect(count('Para corrigir')).toHaveText('1');
	await button(page, 'Gravar no histórico').click();
	const again = page.getByRole('dialog', { name: 'Corrigir 1 registro?' });
	await button(again, 'Gravar').click();
	await expect(again.getByRole('status')).toHaveText('1 registro corrigido.');
	await leader.context().close();
});
