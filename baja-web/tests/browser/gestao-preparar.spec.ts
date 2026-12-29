/*
 * HR sets up an event on screen, without a file, in a real browser against the
 * real API and database.
 *
 * WHO IS WHO (seed-volunteers.php). "gerente" prepares; "rh" also opens,
 * closes and changes what is already open.
 *
 * WHERE. Each device has an event of its own (seed-setup.php): "Preparo de
 * celular 2026", with two sign-ups, for graduates and for students.
 */
import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, slowAnswers } from './volunteers';

const eventPicker = (page: Page) => page.getByRole('combobox', { name: 'Evento', exact: true });

test.beforeEach(({ page }) => slowAnswers(page));

test('a new event from the one before, without a file', async ({ page }, info) => {
	const device = info.project.name;
	await openAs(page, accountOf('gerente', info), '/gestao/voluntarios?prog=BAJA');
	await page.getByRole('link', { name: 'Preparar', exact: true }).click();
	await eventPicker(page).selectOption({ label: `Preparo de ${device} 2026` });
	// Both sign-ups of the event are together.
	await expect(page.getByRole('heading', { level: 2 })).toHaveText([`Preparo de ${device} 2026, graduados`, `Preparo de ${device} 2026, comissários`]);

	await page.getByRole('link', { name: 'Novo evento a partir deste' }).click();
	const first = page.getByLabel('Primeiro dia da competição');
	const before = await first.inputValue();
	// Everything is filled in already. HR moves the competition by a week, and the deadlines follow.
	const deadline = page.getByLabel('Prazo: Confirmar presença').first();
	const was = await deadline.inputValue();
	const week = (day: string) => new Date(Date.parse(`${day}T12:00:00Z`) + 7 * 86_400_000).toISOString().slice(0, 10);
	await first.fill(week(before));
	await expect(deadline).toHaveValue(week(was));

	await page.getByLabel('Nome do evento novo').fill(`Copiado de ${device} 2099`);
	await expect(page.getByText('3 linhas, 6 lugares')).toBeVisible();
	await expect(page.getByText('Nada sobre pessoas vem:')).toBeVisible();

	// A mistake is said before anything is sent, and nothing that was typed is lost.
	const last = page.getByLabel('Último dia').first();
	const right = await last.inputValue();
	await last.fill('2020-01-01');
	await page.getByRole('button', { name: 'Criar em rascunho' }).click();
	await expect(page.getByRole('alert')).toContainText('o último dia é antes do primeiro');
	await last.fill(right);
	await page.getByRole('button', { name: 'Criar em rascunho' }).click();

	await expect(page.getByRole('heading', { level: 1, name: 'Preparar' })).toBeVisible();
	await expect(eventPicker(page).locator('option:checked')).toHaveText(`Copiado de ${device} 2099`);
	await expect(page.getByText('Em preparação. Ninguém vê ainda')).toHaveCount(2);

	// The other pages still open on an event that is real.
	await page.getByRole('link', { name: 'Prazos e convites' }).click();
	await expect(eventPicker(page).locator('option:checked')).not.toContainText('Copiado');
});
