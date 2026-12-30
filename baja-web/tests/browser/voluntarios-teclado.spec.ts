/*
 * Every type of question, answered with the keyboard only: no mouse, no touch.
 * Somebody who cannot use a mouse, or uses a screen reader, fills in the form
 * this way. If a field could only be touched, this test would get stuck.
 */
import { type Locator, type Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, expectPhoto, openAs, picture, SIGNUP, slowAnswers, TEAM_QUESTION } from './volunteers';

/** Presses Tab until the field or button with this name has the keyboard. */
async function tabTo(page: Page, role: Parameters<Page['getByRole']>[0], name: string | RegExp, within?: string) {
	const scope = within === undefined ? page.locator('main') : page.getByRole('group', { name: within }).first();
	const target = scope.getByRole(role, { name }).first();
	// With a slow server, the page may still be on its way.
	await expect(target).toBeVisible();
	await pressUntil(page, 'Tab', target);
}

async function pressUntil(page: Page, key: 'Tab' | 'Shift+Tab' | 'ArrowRight', target: Locator) {
	for (let i = 0; i < 80; i++) {
		if ((await target.count()) > 0 && (await target.evaluate((element) => element === document.activeElement))) return;
		await page.keyboard.press(key);
	}
	throw new Error(`${key} never reached ${target}`);
}

/**
 * Types a time in the field that has the keyboard. The test's browser has an
 * American clock, whatever the page's language: hours, minutes and AM or PM.
 */
async function typeTime(page: Page, target: Locator, typed: string, value: string) {
	await page.keyboard.type(typed);
	await expect(target).toHaveValue(value);
}

test('becoming a volunteer and signing up, with the keyboard only', async ({ page }, info) => {
	test.skip(info.project.name === 'celular', 'a phone has no Tab key');
	test.slow();
	await openAs(page, accountOf('teclado', info));
	await tabTo(page, 'button', 'É minha primeira vez');
	await page.keyboard.press('Enter');
	await tabTo(page, 'textbox', 'Seu nome completo');
	await page.keyboard.type('Tecla de Teste');
	await page.keyboard.press('Enter');

	// ---- What is missing from the profile: texts, a tick, one of a few, a year
	await expect(page.getByRole('button', { name: 'Enviar meu cadastro' })).toBeVisible();
	await tabTo(page, 'textbox', 'Celular, com DDD');
	await page.keyboard.type('11 91111-0000');
	await tabTo(page, 'checkbox', 'Sou estrangeiro e não tenho CPF');
	await page.keyboard.press('Space');
	// The photo: its square moves with the arrows.
	await pressUntil(page, 'Tab', page.getByLabel('Escolher foto'));
	const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.keyboard.press('Enter')]);
	await chooser.setFiles(picture());
	const cut = page.getByRole('dialog', { name: 'Ajuste a sua foto' });
	// It opens once the picture is read. A Tab before that would go to the next button of the page, and the focus would come back to that one.
	await expect(cut).toBeVisible();
	await pressUntil(page, 'Tab', cut.getByRole('application'));
	await page.keyboard.press('ArrowDown');
	await pressUntil(page, 'Tab', cut.getByRole('slider', { name: 'Aproximar' }));
	await page.keyboard.press('ArrowRight');
	await pressUntil(page, 'Tab', cut.getByRole('button', { name: 'Usar esta foto' }));
	await page.keyboard.press('Enter');
	await expectPhoto(page, 'A sua foto');
	await expect(page.getByLabel('Trocar a foto')).toBeFocused();
	await tabTo(page, 'button', 'Adicionar curso');
	await page.keyboard.press('Enter');
	await tabTo(page, 'radio', /./, 'Nível');
	await page.keyboard.press('Space');
	// Between radio buttons the arrows move, as everywhere. The sign-up below is
	// for people with a finished degree: "Técnico", the first one, is not.
	const degree = page.getByRole('group', { name: 'Nível' }).getByLabel('Graduação');
	await pressUntil(page, 'ArrowRight', degree);
	await expect(degree).toBeChecked();
	// The names to choose from come while she types. The arrows go through them.
	await tabTo(page, 'combobox', 'Nome do curso');
	await page.keyboard.type('mecatronica');
	await expect(page.getByRole('listbox').getByRole('option')).toHaveText(['Engenharia Mecatrônica']);
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('Enter');
	await expect(page.getByLabel('Nome do curso')).toHaveValue('Engenharia Mecatrônica');
	await expect(page.getByRole('listbox')).toHaveCount(0);
	// Or a name that is in no list.
	await tabTo(page, 'combobox', 'Escola ou universidade');
	await page.keyboard.type('Escola Inventada');
	await tabTo(page, 'radio', 'Sim', 'Já concluiu?');
	await page.keyboard.press('ArrowRight');
	await expect(page.getByRole('group', { name: 'Já concluiu?' }).getByLabel('Ainda não')).toBeChecked();
	await page.keyboard.press('ArrowLeft');
	await tabTo(page, 'textbox', 'Ano em que concluiu');
	await page.keyboard.type('2018');
	await tabTo(page, 'radio', 'Não', TEAM_QUESTION);
	await page.keyboard.press('Space');
	await tabTo(page, 'checkbox', 'Li e concordo com as regras para voluntários');
	await page.keyboard.press('Space');
	await tabTo(page, 'button', 'Enviar meu cadastro');
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();

	// ---- The sign-up: when, an order, a long text, days, a date, consent
	await page.goto(SIGNUP);
	await expect(page.getByRole('heading', { name: 'Quando e onde' })).toBeVisible();
	await tabTo(page, 'button', 'Nunca participei');
	await page.keyboard.press('Enter');
	await expect(page.getByText('Você disse que nunca participou')).toBeVisible();
	await tabTo(page, 'checkbox', 'Competição');
	await page.keyboard.press('Space');
	const when = 'Quando você pode trabalhar?';
	await tabTo(page, 'checkbox', /./, when);
	await page.keyboard.press('Space');
	await tabTo(page, 'radio', 'Dia todo', when);
	for (let i = 0; i < 3; i++) await page.keyboard.press('ArrowRight');
	await expect(page.getByLabel('Outro horário')).toBeChecked();
	const times = page.getByRole('group', { name: when }).locator('input[type="time"]');
	await pressUntil(page, 'Tab', times.nth(0));
	await typeTime(page, times.nth(0), '0900AM', '09:00');
	await pressUntil(page, 'Tab', times.nth(1));
	await typeTime(page, times.nth(1), '0500PM', '17:00');
	await tabTo(page, 'button', 'Menos um horário em que não posso', when);
	await page.keyboard.press('Enter');
	// The new hours open above the button. Back past them, then forward: going
	// back into a time lands on its last part, "AM".
	await pressUntil(page, 'Shift+Tab', times.nth(1));
	await pressUntil(page, 'Tab', times.nth(2));
	await typeTime(page, times.nth(2), '1200PM', '12:00');
	await pressUntil(page, 'Tab', times.nth(3));
	await typeTime(page, times.nth(3), '0100PM', '13:00');
	await tabTo(page, 'textbox', 'Observação', when);
	await page.keyboard.type('Almoço');

	const preference = 'Onde prefere trabalhar?';
	await tabTo(page, 'button', 'Final', preference);
	await page.keyboard.press('Enter');
	await page.keyboard.press('Shift+Tab');
	await page.keyboard.press('Space');
	await tabTo(page, 'textbox', 'Algo mais que devemos saber?');
	await page.keyboard.type('Primeira linha');
	await page.keyboard.press('Enter'); // a new line, not "Enviar"
	await page.keyboard.type('Segunda linha');

	await tabTo(page, 'radio', 'P', 'Tamanho da camiseta');
	await page.keyboard.press('ArrowRight');
	await tabTo(page, 'checkbox', /./, 'Em que noites precisa de hotel?');
	await page.keyboard.press('Space');
	await pressUntil(page, 'Tab', page.getByLabel('Que dia você chega?'));
	await page.keyboard.type('03172030'); // month first, as in the test's browser
	await tabTo(page, 'textbox', 'Quantas pessoas cabem no seu carro?');
	await page.keyboard.type('4');
	await tabTo(page, 'checkbox', 'Vegana');
	await page.keyboard.press('Space');
	await tabTo(page, 'checkbox', 'Concordo com este uso das minhas respostas');
	// Keeping it for the next event is not offered here, so nothing speaks of it.
	await expect(page.locator('main')).not.toContainText('próximo evento');
	await page.keyboard.press('Space');
	await tabTo(page, 'radio', 'Continua igual');
	await page.keyboard.press('Space');
	await tabTo(page, 'checkbox', 'Li e concordo');
	await page.keyboard.press('Space');
	await tabTo(page, 'button', 'Enviar minha inscrição');
	await page.keyboard.press('Enter');
	// The keyboard starts from what the page now says.
	await expect(page.getByRole('heading', { name: /^Recebemos a sua inscrição/ })).toBeFocused();
	const main = page.locator('main');
	await expect(main).toContainText('das 09:00 às 17:00, menos das 12:00 às 13:00 (Almoço)');
	await expect(main).toContainText('1. Final');
	await expect(main).toContainText('17/03/2030');

	// The diet is never sent back to the page, not even to who wrote it.
	await expect(main).not.toContainText('Vegana');
	await page.goto(`${SIGNUP}&mudar`);
	await expect(page.getByRole('group', { name: 'Você tem alguma restrição alimentar?' })).toContainText('Já informado');
});

test('"Meu perfil", with the keyboard only', async ({ page }, info) => {
	test.skip(info.project.name === 'celular', 'a phone has no Tab key');
	await slowAnswers(page);
	await openAs(page, accountOf('perfilteclas', info), '/perfil');
	await tabTo(page, 'button', 'Editar Identificação');
	await page.keyboard.press('Enter');
	// The card opens with the keyboard in its first field.
	await expect(page.getByLabel('Nome completo')).toBeFocused();
	await tabTo(page, 'textbox', 'Como prefere ser chamado');
	await page.keyboard.type('Tê');
	await page.keyboard.press('Enter');
	// Saved, and the keyboard is where it was before.
	const edit = page.getByRole('button', { name: 'Editar Identificação' });
	await expect(edit).toBeFocused();
	await expect(page.getByText('Prefere ser chamado de Tê')).toBeVisible();

	await tabTo(page, 'button', 'Adicionar ao histórico');
	await page.keyboard.press('Enter');
	await expect(page.getByLabel('Evento', { exact: true })).toBeFocused();
	await page.keyboard.type('Outro evento');
	await tabTo(page, 'textbox', 'Nome do evento');
	await page.keyboard.type('Regional de Antes');
	await tabTo(page, 'textbox', 'Ano');
	await page.keyboard.type('2015');
	await tabTo(page, 'checkbox', 'Projeto');
	await page.keyboard.press('Space');
	await tabTo(page, 'button', 'Salvar');
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: 'Regional de Antes 2015' })).toBeVisible();
});
