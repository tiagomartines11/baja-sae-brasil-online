/*
 * The roles of the judge area that come with an activity, and writing what
 * people did into their history. In a real browser, against the real API.
 *
 * WHO IS WHO (seed-judges.php). Yara and Zeca work in "Suspensão", in "Papéis
 * de celular". "chefe" is of HR and manages the event too. "rh" only is of HR.
 * Vera worked in "Evento Passado de celular", which ended yesterday.
 *
 * NOTHING IS GIVEN BY ITSELF: each test looks at what is there before the
 * button, and after it.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, test } from './fixtures';
import { accountOf, openAs, roundPicker, slowAnswers, STEPS } from './volunteers';

async function open(page: Page, info: TestInfo, who: string, event: string, link: string) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `${event} de ${info.project.name}: Etapa presencial` });
	await expect(page).toHaveURL(/rodada=\d+/);
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await page.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name: link }).click();
}
const section = (page: Page, name: string) => page.getByRole('region', { name });
const dialog = (page: Page) => page.getByRole('dialog');

test.beforeEach(({ page }) => slowAnswers(page));

test('from what an activity needs to the role, and away again', async ({ page }, info) => {
	await open(page, info, 'chefe', 'Papéis', 'Acesso à área dos juízes');
	const [need, noMore, activities] = [section(page, 'Quem precisa de acesso'), section(page, 'Quem não precisa mais'), section(page, 'O acesso de cada atividade')];
	await expect(need).toContainText('Ninguém agora.');
	const change = activities.getByRole('button', { name: /^Mudar o acesso de Suspensão/ });

	// Saying what an activity needs makes the list, and gives nothing.
	await change.click();
	await dialog(page).getByLabel('Acesso de que precisa quem trabalha aqui').selectOption({ label: 'Juiz' });
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog(page).getByRole('status')).toContainText('Ninguém ganhou nem perdeu acesso');
	await dialog(page).getByRole('button', { name: 'Pronto' }).click();
	await expect(activities).toContainText('Juiz em Suspensão e tração');
	await expect(need.getByRole('listitem')).toHaveCount(2);

	// Only Yara. Zeca stays on the list.
	const giving = need.getByRole('button', { name: /^Dar/ });
	await expect(giving).toBeDisabled();
	await need.getByRole('checkbox', { name: /^Marcar Yara Ypê/ }).check();
	await giving.click();
	await expect(dialog(page)).toContainText(`Yara Ypê ${info.project.name}: Juiz em Suspensão e tração`);
	await dialog(page).getByRole('button', { name: 'Dar', exact: true }).click();
	await expect(dialog(page).getByRole('status')).toHaveText('1 acesso dado.');
	await dialog(page).getByRole('button', { name: 'Pronto' }).click();
	await expect(need.getByRole('listitem')).toHaveCount(1);
	await expect(need).toContainText('Zeca Zebra');
	await expect(noMore).toContainText('Ninguém agora.');

	// The activity needs no role after all. Yara keeps hers until somebody takes it away.
	await change.click();
	await dialog(page).getByLabel('Acesso de que precisa quem trabalha aqui').selectOption({ label: 'Nenhum' });
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await dialog(page).getByRole('button', { name: 'Pronto' }).click();
	await expect(noMore.getByRole('listitem')).toContainText('Yara Ypê');
	await noMore.getByRole('checkbox', { name: /^Marcar todos/ }).check();
	await noMore.getByRole('button', { name: 'Tirar 1 acesso' }).click();
	await dialog(page).getByRole('button', { name: 'Tirar', exact: true }).click();
	await expect(dialog(page).getByRole('status')).toHaveText('1 acesso tirado.');
	await dialog(page).getByRole('button', { name: 'Pronto' }).click();
	await expect(noMore).toContainText('Ninguém agora.');
});

test('after the event, HR writes what people did, once', async ({ page }, info) => {
	await open(page, info, 'rh', 'Evento Passado', 'Depois do evento');
	const main = page.getByRole('main');
	const count = (name: string) => main.locator('dl > div').filter({ hasText: name }).getByRole('definition');
	const write = main.getByRole('button', { name: 'Gravar no histórico' });
	await expect(count('Para gravar')).toHaveText('1');
	await write.click();
	await dialog(page).getByRole('button', { name: 'Gravar', exact: true }).click();
	await expect(dialog(page).getByRole('status')).toHaveText('1 registro gravado.');
	await dialog(page).getByRole('button', { name: 'Pronto' }).click();
	await expect(count('Para gravar')).toHaveText('0');
	await expect(count('Já gravados')).toHaveText('1');
	await expect(write).toBeDisabled();
});

test('before the end of the event nothing can be written', async ({ page }, info) => {
	await open(page, info, 'rh', 'Papéis', 'Depois do evento');
	await expect(page.getByText('Ainda não dá para gravar')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Gravar no histórico' })).toBeDisabled();
});
