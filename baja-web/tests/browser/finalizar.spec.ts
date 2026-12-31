/*
 * The screen "Finalizar evento": what stops the end, the choice between the
 * published points and those of now, the end itself, and opening it again.
 *
 * The invented events 14F1 to 14F4 are made anew before each run by
 * baja-php/tests/Support/config-screens-world.php, two for each device. What
 * is a problem, what only warns, and that nothing a judge saves meanwhile is
 * left out is tested with the database (baja-php/tests/ResultadoOficial/Db).
 * fixtures.ts makes every test here fail when something moves by itself. With
 * REVIEW_SCREENSHOTS=1 they also leave pictures in test-results/finalizar/.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, logIn, slowServer, test } from './fixtures';
import { placeOf } from './notas';

const isPhone = (info: TestInfo) => info.project.name === 'celular';
const admin = (info: TestInfo) => (isPhone(info) ? 'config10' : 'config11');
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const inDialog = (page: Page, name: string) => page.getByRole('dialog').getByRole('button', { name, exact: true });

async function picture(page: Page, info: TestInfo, name: string) {
	if (process.env.REVIEW_SCREENSHOTS) await page.screenshot({ path: `test-results/finalizar/${info.project.name}-${name}.png`, fullPage: true });
}

test('the published points stay with a reason, and once reopened those of now take their place', async ({ page, browser }, info) => {
	test.slow(); // the whole life of an event, with a slow server
	const event = isPhone(info) ? '14F1' : '14F3';
	const everyCar = `carros ${Array.from({ length: 44 }, (_, index) => index + 1).join(', ')} e 45`;
	await logIn(page, admin(info));
	await page.goto(`/configurar?evt=${event}`);
	await page.getByRole('link', { name: 'Finalizar evento' }).click();

	await expect(page.getByRole('heading', { name: 'Ainda não dá para finalizar' })).toBeVisible();
	await expect(page.getByText('O cálculo de agora dá outro resultado em 45 carros. Escolha qual vale.')).toBeVisible();
	await expect(page.getByRole('row', { name: 'Carro 45, pontos 2,22 2' })).toBeVisible();
	await expect(button(page, 'Finalizar evento')).toHaveCount(0);
	// Whose phone, and how long ago it was last heard from.
	const phones = page.getByRole('listitem').filter({ hasText: '2 notas de Aceleração ainda estão nos celulares dos juízes.' });
	await expect(phones).toContainText('ana: 2 notas');
	await expect(phones).toContainText(/Último sinal há/);
	await expect(phones.getByRole('link', { name: 'Ver os celulares' })).toHaveAttribute('href', `/notas?evt=${event}&p=NOR`);
	await picture(page, info, 'escolha');

	// Somebody else changes the event. It is only shown when this person asks.
	const unlisted = page.getByText('Este resultado não está no menu');
	await expect(unlisted).toBeVisible();
	const other = await (await browser.newContext({ baseURL: info.project.use.baseURL })).newPage();
	await logIn(other, admin(info));
	await other.goto(`/configurar?evt=${event}&tipo=menu`);
	await other.getByLabel('Texto da configuração (JSON)').fill(`["${event}_NOR"]`);
	await button(other, 'Conferir e salvar').click();
	await inDialog(other, 'Salvar').click();
	await expect(other.locator('.save p[role=status]')).toContainText('Salvo às');
	await other.context().close();

	await slowServer(page);
	const again = button(page, 'Conferir de novo');
	const place = await placeOf(again);
	await again.click();
	await expect(page.getByText('Há novidades: aperte para ver.')).toBeVisible();
	await expect(unlisted).toBeVisible();
	expect(await placeOf(button(page, 'Ver o que mudou'))).toEqual({ ...place, width: expect.any(Number) });
	await button(page, 'Ver o que mudou').click();
	await expect(unlisted).toHaveCount(0);
	await again.click();
	await expect(page.getByText('Nada mudou.')).toBeVisible();

	// Every prova and car that the choice covers is listed.
	const keep = page.getByRole('region', { name: 'Ficar com os pontos publicados' });
	await expect(keep).toContainText(`Aceleração, pontos: ${everyCar}`);
	await button(page, 'Ficar com os publicados').click();
	await expect(page.getByText('Escreva por que os pontos publicados ficam.')).toBeVisible();
	await page.getByLabel('Por quê?').fill('A fórmula mudou depois da prova.');
	await button(page, 'Ficar com os publicados').click();
	await expect(page.getByRole('heading', { name: /^Pode finalizar, com \d avisos?$/ })).toBeVisible();
	await picture(page, info, 'pode-finalizar');
	await button(page, 'Finalizar evento').click();
	await expect(page.getByRole('dialog')).toContainText(everyCar);
	await picture(page, info, 'confirmar');
	await inDialog(page, 'Finalizar evento').click();
	await inDialog(page, 'Pronto').click();

	await expect(page.getByRole('heading', { name: 'Evento finalizado' })).toBeVisible();
	await expect(page.getByText('Versão 1 ·')).toBeVisible();
	await expect(page.getByText('Motivo: A fórmula mudou depois da prova.')).toBeVisible();
	await picture(page, info, 'finalizado');

	await button(page, 'Reabrir o evento').click();
	await expect(page.getByText('Escreva por quê.')).toBeVisible();
	await page.getByLabel('Por que reabrir?').fill('Os pontos certos são os de agora.');
	await button(page, 'Reabrir o evento').click();
	await inDialog(page, 'Reabrir o evento').click();
	await inDialog(page, 'Pronto').click();
	await expect(page.getByText('A versão 1 do resultado continua guardada.')).toBeVisible();
	await expect(page.getByText('Os pontos certos são os de agora.')).toBeVisible();

	await button(page, 'Recalcular Aceleração').click();
	await inDialog(page, 'Recalcular').click();
	await inDialog(page, 'Pronto').click();
	await expect(page.getByRole('heading', { name: /^Pode finalizar/ })).toBeVisible();
	await button(page, 'Finalizar evento').click();
	await inDialog(page, 'Finalizar evento').click();
	await inDialog(page, 'Pronto').click();
	await expect(page.getByText('Versão 2 ·')).toBeVisible();
	await expect(page.getByText('Os pontos publicados ficaram.')).toHaveCount(0);
});

test('a formula that cannot be read stops it, and is one press away', async ({ page }, info) => {
	const event = isPhone(info) ? '14F2' : '14F4';
	await logIn(page, admin(info));
	await page.goto(`/configurar?evt=${event}&tipo=finalizar`);
	await expect(page.getByRole('heading', { name: 'Ainda não dá para finalizar: 1 problema' })).toBeVisible();
	const problem = page.getByRole('region', { name: 'Problemas' });
	await expect(problem).toContainText('A fórmula NORPTS da prova Aceleração não pode ser lida.');
	await expect(page.getByRole('table'), 'the points that the broken formula empties').toHaveCount(0);
	await expect(button(page, 'Finalizar evento')).toHaveCount(0);
	await picture(page, info, 'problema');
	await problem.getByRole('link', { name: 'Abrir a configuração' }).click();
	await expect(page).toHaveURL(new RegExp(`evt=${event}&tipo=prova&id=NOR`));
});

test('a judge does not end an event', async ({ page }, info) => {
	await logIn(page, isPhone(info) ? 'notas1' : 'notas2');
	await page.goto(`/configurar?evt=${isPhone(info) ? '14F2' : '14F4'}&tipo=finalizar`);
	await expect(page.getByText(/não pode|permissão|acesso/i).first()).toBeVisible();
	await expect(button(page, 'Finalizar evento')).toHaveCount(0);
});
