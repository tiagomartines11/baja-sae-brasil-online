/*
 * After the result is out: Alba does what was asked of her on her own page,
 * and HR sees what is missing and writes down what came back. In a real
 * browser, against the real API and database.
 *
 * WHO IS WHO (seed-volunteers.php). Alba has the only place in "Relatório de
 * projeto", an event for each device. It asks her to confirm, what she eats,
 * her shirt (its deadline was yesterday) and to sign a document. She said that
 * she is vegan when she signed up. HR ticks when she gets the shirt.
 */
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

const alba = (page: Page): Locator => page.getByRole('main').getByRole('listitem').filter({ hasText: 'Alba Aceita' });
const part = (page: Page): Locator => page.getByRole('listitem').filter({ hasText: 'Relatório de projeto' });

test.beforeEach(({ page }) => slowAnswers(page));

test('what is asked of who has a place, on both sides', async ({ page, browser }, info) => {
	test.slow(); // One path from end to end, for three people.
	const hr = page;
	await openAs(hr, accountOf('rh', info), STEPS);
	await roundPicker(hr).selectOption({ label: `Nacional da Espera de ${info.project.name}: Relatório de projeto` });
	await hr.getByRole('listitem').getByRole('link', { name: 'Pendências', exact: true }).click();
	const going = hr.getByRole('main').getByRole('listitem').filter({ hasText: 'Camiseta e hotel' }).first();
	await expect(going).toContainText('0 de 1 já fizeram. Falta 1, 1 com atraso.');
	await expect(alba(hr)).toContainText('Falta confirmar.');
	await expect(alba(hr).getByRole('link', { name: /WhatsApp/ })).toBeVisible();

	// This one may read the answers about food. The kitchen counts her already, as not confirmed. One vegan person would be easy to find, so it does not say what she eats.
	const totals = (reader: Page) => reader.getByRole('dialog', { name: 'Totais: Restrições alimentares' });
	await hr.getByRole('button', { name: 'Ver totais: Restrições alimentares' }).click();
	await expect(totals(hr)).toContainText('1 pessoa disse na inscrição e ainda não confirmou.');
	await expect(totals(hr)).toContainText('Já inclui 1 ainda não confirmada.');
	await expect(totals(hr).getByRole('row', { name: 'Outras, de poucas pessoas 1' })).toBeVisible();
	await totals(hr).getByRole('button', { name: 'Fechar' }).click();

	// She has a place to confirm, and another event is open. The big button is about her place, and the open event has its own.
	const her = await (await browser.newContext()).newPage();
	await openAs(her, accountOf('espera1', info));
	await expect(her.getByRole('link', { name: 'Fazer minha inscrição' }).first()).toBeVisible();
	await her.getByRole('link', { name: `Confirmar minha vaga: Nacional da Espera de ${info.project.name}` }).click();
	// She confirms what she said about food when she signed up.
	await expect(part(her)).toContainText('O prazo para responder era');
	await expect(part(her)).toContainText('Vamos enviar o documento para você assinar.');
	await expect(part(her)).not.toContainText('Camiseta entregue');
	await part(her).getByRole('link', { name: /^Responder.*Restrições alimentares/ }).click();
	await expect(her.getByRole('heading', { name: 'Restrições alimentares' })).toBeVisible();
	await expect(her.getByText('Preenchemos com o que você disse na inscrição')).toBeVisible();
	await expect(her.getByLabel('Vegana')).toBeChecked();
	// "Outra" opens "Qual?" right under the options. The text about the use, its box and its error are there once, for both.
	await her.getByLabel('Outra').check();
	await her.getByLabel('Qual?').fill('Pimenta');
	const consent = her.getByLabel('Concordo com este uso das minhas respostas');
	await expect(her.getByText('Uso das suas restrições alimentares')).toHaveCount(1);
	await expect(consent).toHaveCount(1);
	await her.getByRole('button', { name: 'Enviar' }).click();
	await expect(her.getByText('Para guardar o que você respondeu, marque que concorda.')).toHaveCount(1);
	expect((await her.getByLabel('Qual?').boundingBox())!.y).toBeLessThan((await her.getByText('Uso das suas restrições alimentares').boundingBox())!.y);
	await consent.check();
	await expect(her.getByText('Para guardar o que você respondeu, marque que concorda.')).toHaveCount(0);
	await her.getByLabel('Outra').uncheck();
	await expect(consent).toBeChecked();
	// What it means to keep it is said beside the choice.
	await expect(her.getByText('Fica uma cópia em sigilo, que só você vê')).toBeVisible();
	await her.getByLabel('Guardar para o próximo evento').check();
	await her.getByRole('button', { name: 'Enviar' }).click();
	await expect(part(her)).toContainText('Respondido.');

	// She sees her own answer again. The consent and "Guardar" start blank each time.
	await part(her).getByRole('link', { name: /^Mudar.*Restrições alimentares/ }).click();
	await expect(her.getByLabel('Vegana')).toBeChecked();
	await expect(consent).not.toBeChecked();
	await expect(her.getByLabel('Guardar para o próximo evento')).not.toBeChecked();
	await expect(her.getByText('Se não marcar, apagamos a cópia que está guardada.')).toBeVisible();
	await her.getByRole('link', { name: 'Voltar para a minha inscrição' }).click();

	// HR sends the document out, and gives her more time for the shirt.
	const dialog = hr.getByRole('dialog');
	await alba(hr).getByRole('button', { name: /^Anotar Termo/ }).click();
	await dialog.getByRole('radio', { name: /^Enviado/ }).check();
	await dialog.getByLabel(/^Link para a pessoa assinar/).fill('https://assinaturas.invalid/abc');
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(alba(hr)).toContainText('Enviado, falta assinar.');
	await alba(hr).getByRole('button', { name: /^Mudar prazo de Camiseta e hotel/ }).click();
	await dialog.getByRole('button', { name: 'Mudar o prazo' }).click();
	await expect(dialog.getByRole('alert')).toHaveText('Escolha um dia.');
	await dialog.getByLabel(/^Novo prazo/).fill('2099-02-20');
	await dialog.getByRole('button', { name: 'Mudar o prazo' }).click();
	await expect(alba(hr)).toContainText('Prazo: 20/02 às 23:59');
	await expect(going).toContainText('Falta 1. Prazo');

	await her.reload();
	await expect(part(her).getByRole('link', { name: /^Assinar.*Termo/ })).toHaveAttribute('href', 'https://assinaturas.invalid/abc');
	await expect(part(her)).toContainText('Falta responder, até 20/02 às 23:59.');
	// The first page says what is next, once she confirmed.
	await part(her).getByRole('button', { name: 'Confirmar que vou' }).click();
	await expect(part(her)).toContainText('Você confirmou a sua participação.');
	await her.context().close();

	// The document came back, and she gets her shirt. A colleague has the old list.
	const colleague = await (await browser.newContext()).newPage();
	await openAs(colleague, accountOf('rh2', info), new URL(hr.url()).pathname + new URL(hr.url()).search);
	await expect(alba(colleague)).toBeVisible();
	// The colleague also works in HR, but may not read the answers about food: only how many people answered.
	await colleague.getByRole('button', { name: 'Ver totais: Restrições alimentares' }).click();
	await expect(totals(colleague)).toContainText('1 pessoa respondeu.');
	await expect(totals(colleague)).toContainText('só aparece para quem tem o papel “Lista da cozinha”');
	await expect(totals(colleague).getByRole('row')).toHaveCount(0);
	await totals(colleague).getByRole('button', { name: 'Fechar' }).click();
	await alba(hr).getByRole('button', { name: /^Anotar Termo/ }).click();
	await dialog.getByRole('radio', { name: /^Assinado/ }).check();
	await dialog.getByRole('button', { name: 'Guardar' }).click();
	await expect(alba(hr)).toContainText('Assinado, voltou');
	const shirt = (on: Page) => alba(on).getByRole('checkbox', { name: /^Camiseta entregue/ });
	await shirt(hr).focus();
	await hr.keyboard.press('Space');
	// Saved: the count above says so.
	await expect(hr.getByRole('main').getByRole('listitem').filter({ hasText: 'Camiseta entregue' }).first()).toContainText('1 de 1 já fez.');
	await expect(shirt(hr)).toBeChecked();
	await expect(shirt(hr)).toBeFocused();
	await shirt(colleague).click();
	await expect(colleague.getByRole('dialog')).toContainText('Nada foi salvo');
	await colleague.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();
	await expect(shirt(colleague)).not.toBeChecked();
	await colleague.context().close();

	// Asked for again, only what is still missing is there. HR sees that she answered, and not what.
	await hr.getByRole('button', { name: 'Atualizar a lista' }).click();
	await expect(alba(hr)).toContainText('Camiseta e hotel');
	await expect(alba(hr)).not.toContainText('Termo de voluntariado');
	await hr.getByLabel('O que falta').selectOption({ label: 'Restrições alimentares' });
	await expect(hr.getByText('Não falta nada a ninguém, com esses filtros.')).toBeVisible();
	await hr.getByRole('link', { name: 'Todos os passos' }).click();
	await hr.getByRole('listitem').getByRole('link', { name: 'Pessoas da rodada', exact: true }).click();
	await alba(hr).getByRole('button', { name: /^Pendências/ }).click();
	await expect(dialog.getByRole('checkbox', { name: /^Camiseta entregue/ })).toBeChecked();
	await expect(dialog).toContainText('Respondeu');
	await expect(hr.getByText(/vegana/i)).toHaveCount(0);
	// Ticked by mistake.
	await dialog.getByRole('checkbox', { name: /^Camiseta entregue/ }).click();
	await expect(dialog.getByRole('checkbox', { name: /^Camiseta entregue/ })).not.toBeChecked();
});
