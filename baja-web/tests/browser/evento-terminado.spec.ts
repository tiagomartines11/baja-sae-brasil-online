/*
 * An event after its end, and an event made to try things out (BAJAAPP-160).
 *
 * WHAT MATTERS MOST: a counter without signal does not know that the event
 * ended. The passes on that phone must stay on it, the page must say so, and
 * they must go up by themselves once somebody opens the event again.
 *
 * These are pages of the judge area (baja-php/juiz), not of the app; they are
 * tested here because it takes two people in two real browsers. 15RD (phone)
 * and 15RE (computer) are made anew before each run by
 * baja-php/tests/Support/lap-counting-world.php; the test event is made, and
 * deleted, by its own test. With REVIEW_SCREENSHOTS=1 they also leave
 * pictures in test-results/evento-terminado/.
 */
import type { Browser, Page, TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';

const JUDGE_AREA = 'http://juiz.baja.local';
const isPhone = (info: TestInfo) => info.project.name === 'celular';

async function picture(page: Page, info: TestInfo, name: string, fullPage = false) {
	if (process.env.REVIEW_SCREENSHOTS) await page.screenshot({ path: `test-results/evento-terminado/${info.project.name}-${name}.png`, fullPage });
}

/** Somebody else, in a browser of their own. */
async function admin(browser: Browser, info: TestInfo): Promise<Page> {
	const { viewport, userAgent, baseURL } = info.project.use;
	const page = await (await browser.newContext({ viewport, userAgent, baseURL })).newPage();
	await logIn(page, 'superadmin');
	return page;
}

test('passes typed without signal stay on the phone when the event ends, and go up when it is reopened', async ({ page, browser }, info) => {
	const event = isPhone(info) ? '15RD' : '15RE';
	const waiting = page.locator('#st-pendentes');
	const connection = page.locator('#st-conexao');
	const notice = page.locator('#aviso-fixo-textos');

	await logIn(page, isPhone(info) ? 'revisao13' : 'revisao14');
	await page.goto(`${JUDGE_AREA}/${event}/contagem.php?p=LAP`);
	const address = await page.locator('a[href*="contagem_contar.php"]').first().getAttribute('href');
	await page.goto(`${JUDGE_AREA}/${event}/${address}`);
	await expect(connection).toHaveText('Conectado');
	await expect(waiting).toHaveText('0');

	// No signal; two cars pass.
	const noSignal = (route: { abort: () => Promise<void> }) => route.abort();
	await page.route('**/contagem_sync.php', noSignal);
	await page.locator('[data-modo="teclado"]').click();
	for (const car of ['3', '5']) {
		await page.getByLabel('Número do carro').fill(car);
		await page.getByRole('button', { name: 'Registrar', exact: true }).click();
	}
	await expect(waiting).toHaveText('2');

	// Meanwhile the event ends.
	const boss = await admin(browser, info);
	await boss.goto(`${JUDGE_AREA}/evento.php?id=${event}`);
	await boss.getByRole('link', { name: 'Finalizar evento' }).click();
	// The three of the race, and this test's own.
	await expect(boss.getByText('4 celulares da contagem de Enduro ainda estão com o turno aberto.')).toBeVisible();
	await boss.getByRole('button', { name: 'Finalizar evento' }).click();
	await boss.getByRole('dialog').getByRole('button', { name: 'Finalizar evento' }).click();
	await boss.getByRole('button', { name: 'Pronto' }).click();
	await expect(boss.getByRole('heading', { name: 'Evento finalizado' })).toBeVisible();
	await expect(boss.getByText(/^Resultado guardado: .*1 corrida/)).toBeVisible();
	await boss.goto(`${JUDGE_AREA}/evento.php?id=${event}`);
	await expect(boss.locator('#evento-terminado')).toBeVisible();
	await expect(boss.locator('[name=titulo]')).toBeDisabled();
	for (const open of ['presidente', 'mandato', 'carga_horaria']) await expect(boss.locator(`[name=${open}]`)).toBeEnabled();
	await picture(boss, info, 'evento-finalizado');

	// Signal again: nothing was taken, nothing was lost, and the page says so.
	await page.unroute('**/contagem_sync.php', noSignal);
	await expect(connection).toHaveText('Evento terminou', { timeout: 30000 });
	await expect(notice).toContainText('O evento terminou. 2 registros deste aparelho NÃO foram enviados.');
	await expect(notice).toContainText('vão sozinhos se o evento for reaberto');
	await expect(waiting).toHaveText('2');
	await picture(page, info, 'contagem-fechado');
	await page.reload();
	await expect(notice).toContainText('2 registros deste aparelho NÃO foram enviados.');
	await expect(waiting).toHaveText('2');
	const more = page.locator('#btn-aviso-fixo');
	if (await more.isVisible()) await more.click();
	await picture(page, info, 'contagem-guardados');

	// Reopened, which asks why. Nobody touches the counter's phone.
	await boss.getByRole('link', { name: 'Ver o resultado guardado, ou reabrir o evento' }).click();
	await boss.getByLabel('Por que reabrir?').fill('Faltam passagens de um celular da contagem.');
	await boss.getByRole('button', { name: 'Reabrir o evento' }).click();
	await boss.getByRole('dialog').getByRole('button', { name: 'Reabrir o evento' }).click();
	await boss.getByRole('button', { name: 'Pronto' }).click();
	await expect(boss.getByText('Reaberto em')).toBeVisible();
	await boss.goto(`${JUDGE_AREA}/evento.php?id=${event}`);
	await expect(boss.locator('#ultima-reabertura')).toContainText('Faltam passagens de um celular da contagem.');
	await expect(waiting).toHaveText('0', { timeout: 30000 });
	await expect(connection).toHaveText('Conectado');
	await expect(notice).not.toContainText('O evento terminou');
	await picture(page, info, 'contagem-enviados');
	await boss.context().close();
});

test('a test event: a copy with cars and scores, marked, in no list, and deleted on its page', async ({ page, browser }, info) => {
	const event = isPhone(info) ? '99T1' : '99T2';
	const boss = await admin(browser, info);
	await boss.goto(`${JUDGE_AREA}/clonar_evento.php`);
	await boss.locator('[name=ref_evento_id]').selectOption('26BR');
	await boss.locator('[name=novo_evento_id]').fill(event);
	await expect(boss.locator('#copia_notas'), 'only in a test event').toBeDisabled();
	await boss.locator('#teste').check();
	await boss.locator('#copia_notas').check();
	await picture(boss, info, 'clonar', true);
	await boss.locator('input[type=submit], button[type=submit]').first().click();

	await boss.goto(`${JUDGE_AREA}/evento.php?id=${event}`);
	await expect(boss.getByText('Evento de teste: nada aqui vale.')).toBeVisible();
	await expect(boss.locator('#evento-de-teste')).toBeChecked();
	await expect(boss.locator('#evento-de-teste')).toBeDisabled();

	// The public: at its address, with the mark; in no list.
	await page.goto(`/evento?evt=${event}`);
	await expect(page.getByText('Evento de teste', { exact: true }).first()).toBeVisible();
	await picture(page, info, 'teste-publico');
	const listed = await page.request.get('/api/resultados/eventos.php');
	expect(listed.ok()).toBe(true);
	expect(await listed.text()).not.toContain(event);

	await boss.locator('#deleteBtn').click();
	await boss.locator('#deleteConfirmBtn').scrollIntoViewIfNeeded();
	await picture(boss, info, 'teste-apagar');
	await boss.locator('#deleteConfirmBtn input[type=submit]').click();
	await expect(boss).toHaveURL(/admin_eventos\.php/);
	expect((await page.request.get(`/api/resultados/evento.php?evt=${event}`)).status()).toBe(404);
	await boss.context().close();
});
