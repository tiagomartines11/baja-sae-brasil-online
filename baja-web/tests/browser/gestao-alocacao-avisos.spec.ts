/*
 * The other pages of the allocation: "Avisos", where people are told, "Pessoas",
 * "Preencher lugares" and "Grupos de WhatsApp". Who is who: gestao-alocacao.spec.ts.
 */
import type { Locator, Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

/** Opens one of the allocation's pages by the links HR has. */
async function open(page: Page, info: TestInfo, event: string, link: string) {
	await openAs(page, accountOf('rh', info), STEPS);
	await roundPicker(page).selectOption({ label: `${event} de ${info.project.name}: Etapa presencial` });
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await page.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name: link }).click();
	await expect(page.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name: link })).toHaveAttribute('aria-current', 'page');
}
/** The next answers of the page say that the e-mail service is in this state. Everything else in them is real. */
async function serviceIs(page: Page, state: string) {
	await page.route('**/round/allocation/messages*', async (route) => {
		const response = await route.fetch();
		await route.fulfill({ response, json: { ...(await response.json()), email_service: { state, since: '2099-03-10T14:32:00-03:00' } } });
	});
}
const row = (page: Page, name: string): Locator => page.getByRole('main').getByRole('listitem').filter({ hasText: name });

test.beforeEach(({ page }) => slowAnswers(page));

/*
 * The first sending of an event. Jonas is in Projeto, Kátia in Final, and Leila
 * has no place yet, so there is nothing to tell her.
 *
 *   1. HR ticks everybody who can be told, and writes one message for them all
 *   2. they stay where they were in the list, marked, and nobody is left to be told
 *   3. the page says that their e-mails are in the queue, and that the service
 *      that sends them is not running: in this stack it is off
 *   4. Kátia says by phone that she cannot come. HR writes it down, in a box
 *      that says "Só o RH lê"
 */
test('everybody is told for the first time, and one answers by phone', async ({ page }, info) => {
	await open(page, info, 'Avisos', 'Avisos');
	await expect(page.getByText('Ninguém foi avisado ainda')).toBeVisible();
	await expect(row(page, 'Jonas Avisado')).toContainText('Ainda não sabe de nada. Vai ler:');
	await expect(row(page, 'Jonas Avisado')).toContainText('Projeto, das 08:00 às 18:00');
	await expect(row(page, 'Leila Avisada')).toHaveCount(0);

	await page.getByRole('checkbox', { name: 'Marcar todas (2)' }).check();
	await page.getByRole('button', { name: 'Avisar 2 pessoas' }).click();
	const dialog = page.getByRole('dialog', { name: 'Avisar Jonas e Kátia?' });
	await dialog.getByLabel(/^Mensagem que todas as 2 pessoas vão ler/).fill('Tragam o crachá.');
	await dialog.getByRole('button', { name: 'Enviar aviso' }).click();
	await expect(dialog.getByText(/^Aviso enviado para 2 pessoas/)).toBeVisible();
	await dialog.getByRole('button', { name: 'Pronto' }).click();
	await expect(row(page, 'Jonas Avisado')).toContainText('Sem resposta');
	await expect(row(page, 'Jonas Avisado')).toContainText('Leu, no aviso de');
	await expect(page.getByRole('button', { name: 'Avisar 0 pessoas' })).toBeDisabled();

	await expect(row(page, 'Jonas Avisado')).toContainText('E-mail na fila');
	await expect(page.getByText(/^Os e-mails estão parados/)).toBeVisible();
	await page.getByRole('button', { name: 'Atualizar' }).click();
	await expect(page.getByText(/^Lista das \d\d:\d\d$/)).toBeVisible();
	await expect(row(page, 'Jonas Avisado')).toContainText('E-mail na fila'); // still in the list, though nothing is left to tell him

	await row(page, 'Kátia Avisada').getByRole('button', { name: /^Anotar resposta/ }).click();
	const answer = page.getByRole('dialog', { name: 'O que Kátia respondeu?' });
	await answer.getByRole('button', { name: 'Anotar' }).click();
	await expect(answer.getByRole('alert')).not.toBeEmpty(); // nothing chosen yet
	await answer.getByRole('radio', { name: 'Não pode' }).check();
	await answer.getByRole('group', { name: 'Em que dias não pode?' }).getByRole('checkbox').first().check();
	await answer.getByLabel(/^Só o RH lê/).fill('Ligou para a Bia: tem prova.');
	await answer.getByRole('button', { name: 'Anotar' }).click();
	await expect(answer.getByText('Resposta anotada.')).toBeVisible();
	await answer.getByRole('button', { name: 'Pronto' }).click();
	await expect(row(page, 'Kátia Avisada')).toContainText('Ligou para a Bia: tem prova.');
	await page.getByRole('combobox', { name: 'Mostrar' }).selectOption('cannot');
	await expect(row(page, 'Jonas Avisado')).toHaveCount(0);

	// From here HR goes straight to her days, to find somebody else.
	await row(page, 'Kátia Avisada').getByRole('link', { name: /^Mudar os lugares/ }).click();
	await expect(page.getByRole('dialog', { name: /^Kátia Avisada/ })).toBeVisible();
	expect(page.url()).not.toMatch(/tia|vista/); // only a number in the address
});

/*
 * Projeto needs one more person. The system suggests somebody, HR ticks and
 * accepts. Whoever is still without anything goes to Segurança in one step.
 */
test('empty places are filled with a suggestion, and whoever is left gets the default place', async ({ page }, info) => {
	await open(page, info, 'Lugares Vazios', 'Preencher lugares');
	const suggestion = page.getByRole('checkbox', { name: /Projeto/ });
	await expect(suggestion).toHaveCount(1);
	await suggestion.check();
	await page.getByRole('button', { name: 'Colocar 1 pessoa' }).click();
	await expect(page.getByText('1 pessoa colocada. Ela ainda não foi avisada.')).toBeVisible();

	await expect(suggestion).toBeDisabled(); // it stays in the list, where it was

	await page.getByRole('button', { name: 'Quem está sem nada' }).click();
	const days = page.getByRole('button', { name: /^(seg|ter|qua|qui|sex|sáb|dom)\., / });
	await days.first().click();
	await expect(page.getByRole('heading', { name: 'Segurança' })).toBeVisible();
	await page.getByRole('checkbox', { name: /^Marcar todas \(1\)/ }).check();
	await page.getByRole('button', { name: 'Ver o que muda' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByRole('heading', { name: /^O que (Quim|Rosa) vai ler$/ })).toBeVisible();
	await dialog.getByRole('button', { name: 'Salvar sem avisar' }).click();
	await dialog.getByRole('button', { name: 'Pronto' }).click();
	await expect(page.getByText(/^Mudança salva: (Quim|Rosa)\. Ninguém foi avisado\./)).toBeVisible();

	// The second day has no default activity: the page says where it is chosen.
	await days.nth(1).click();
	await expect(page.getByText('Este dia não tem atividade padrão.')).toBeVisible();
	await expect(page.getByRole('main').getByRole('link', { name: 'Ajustes' })).toBeVisible();

	// And on "Pessoas", the whole event of each person at once.
	await page.getByRole('link', { name: 'Pessoas', exact: true }).click();
	const quim = page.getByRole('row', { name: /Quim Livre/ });
	await expect(quim.getByRole('button').first()).toContainText(/Projeto|Segurança/);
	await expect(quim.getByRole('button').nth(1)).toContainText('Livre');
	// By name is the usual order. The other way round, and back.
	const names = () => page.locator('tbody th span:has(small)').evaluateAll((cells) => cells.map((cell) => cell.firstChild?.textContent ?? ''));
	const usual = await names();
	const header = page.getByRole('columnheader').first();
	for (const [sorted, expected] of [['ascending', usual], ['descending', [...usual].reverse()], ['none', usual]] as const) {
		await header.getByRole('button').click();
		await expect(header).toHaveAttribute('aria-sort', sorted);
		expect(await names()).toEqual(expected);
	}
	await page.getByRole('searchbox', { name: 'Buscar pessoa' }).pressSequentially('rosa');
	await expect(quim).toHaveCount(0);
});

/* Whoever has the link of a group can enter it: the page says so. An address that is not a WhatsApp group is refused. */
test('the group and the recado of an activity', async ({ page }, info) => {
	await open(page, info, 'Lugares Vazios', 'Grupos de WhatsApp');
	// The explanation uses two activities of this event.
	await expect(page.getByText('o de Segurança vale para Tenda 1')).toBeVisible();
	await row(page, 'Projeto').first().getByRole('button', { name: /^Mudar/ }).click();
	const dialog = page.getByRole('dialog', { name: 'Projeto' });
	await expect(dialog.getByText(/^Quem tem este link consegue entrar no grupo/)).toBeVisible();
	await dialog.getByLabel('Link do grupo de WhatsApp').fill('https://exemplo.invalid/grupo');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog.getByRole('alert')).not.toBeEmpty();
	await dialog.getByLabel('Link do grupo de WhatsApp').fill('https://chat.whatsapp.com/ExemploInventado0000000');
	await dialog.getByLabel('Recado para quem trabalha lá').fill('Tenda 3, às 8h.');
	await dialog.getByRole('button', { name: 'Salvar' }).click();
	await dialog.getByRole('button', { name: 'Pronto' }).click();
	await expect(row(page, 'Projeto').first()).toContainText('Grupo de WhatsApp próprio');
	await expect(row(page, 'Projeto').first()).toContainText('Tenda 3, às 8h.');
	// What was written above is worth for what is below it.
	await expect(row(page, 'Suspensão')).toContainText('usa o de Projeto');
});

/*
 * As many e-mails left today as the mail server accepts. HR reads that they go
 * later by themselves, and does not send them again. When that is only near,
 * HR reads that what it sends on this page still goes at once.
 */
test('the limit of e-mails of the day', async ({ page }, info) => {
	await open(page, info, 'Avisos', 'Avisos');
	await serviceIs(page, 'day_limit');
	await page.getByRole('button', { name: 'Atualizar' }).click();
	await expect(page.getByText('O limite de e-mails do dia foi atingido')).toBeVisible();
	await expect(page.getByText(/^Eles esperam na fila desde 10\/03.*, e saem sozinhos depois/)).toBeVisible();
	await expect(page.getByText(/^Os e-mails estão parados/)).toHaveCount(0);

	await serviceIs(page, 'only_urgent');
	await page.getByRole('button', { name: 'Atualizar' }).click();
	await expect(page.getByText('Por enquanto, só saem os e-mails urgentes')).toBeVisible();
	await expect(page.getByText(/Avisos de atividades .* continuam saindo na hora/)).toBeVisible();
});

test('the server was not told who may receive e-mails', async ({ page }, info) => {
	await open(page, info, 'Avisos', 'Avisos');
	await serviceIs(page, 'nobody_allowed');
	await page.getByRole('button', { name: 'Atualizar' }).click();
	await expect(page.getByText('Este site ainda não pode mandar e-mails para ninguém')).toBeVisible();
	await expect(page.getByText(/Avise quem cuida do sistema\. Nenhum se perde/)).toBeVisible();
	await expect(page.getByText(/^Os e-mails estão parados/)).toHaveCount(0);
});
