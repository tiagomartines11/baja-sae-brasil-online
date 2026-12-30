/*
 * HR of a regional, "sul" in seed-volunteers.php, in a real browser.
 *
 * Baja keeps one registration for each person. HR of Baja Sul works on the ones
 * of the people who signed up to an event of Baja Sul, or worked at one. Here
 * they are three, all called Sulista:
 *
 *     Selma   worked at the regional and at the national event of 2025
 *     Sofia   has no education on file
 *     Sara    an old spreadsheet suggests a rank for her
 */
import { expect, test } from './fixtures';
import { accountOf, openAs, slowAnswers } from './volunteers';

const LIST = '/gestao/voluntarios?prog=BAJA_SU';
/** What each confirmation says, because the decision does not stay in the regional. */
const FOR_ALL = 'Esta decisão vale para toda a Baja SAE BRASIL.';

test.beforeEach(({ page }) => slowAnswers(page));

test('HR of a regional finds its people, and approves one for all of Baja', async ({ page }, info) => {
	const device = info.project.name;
	await openAs(page, accountOf('sul', info), LIST);
	await expect(page.getByText('O cadastro é um só para toda a Baja SAE BRASIL.')).toBeVisible();
	await expect(page.getByRole('link', { name: 'Repetidos' })).toBeVisible();
	// Heitor waits too, and has nothing to do with this regional.
	const search = async (text: string) => {
		await page.getByLabel('Nome, apelido ou e-mail').fill(text);
		await page.getByRole('button', { name: 'Buscar' }).click();
	};
	await search(`Heitor Historiado de ${device}`);
	await expect(page.getByText('Ninguém está esperando, com esses filtros.')).toBeVisible();
	await search(`Sulista de ${device}`);
	await expect(page.locator('tbody tr')).toHaveCount(3);

	await page.getByRole('link', { name: `Selma Sulista de ${device}` }).click();
	// Only what is of an event of the regional has the button to correct it.
	const history = page.getByRole('region', { name: 'Já trabalhou em' });
	await expect(history.getByRole('listitem')).toHaveCount(2);
	await expect(history.getByRole('button', { name: /^Corrigir/ })).toHaveCount(1);
	await history.getByRole('button', { name: /^Corrigir/ }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByLabel('Evento').getByRole('option', { name: /Sul 2024/ })).toHaveCount(1);
	await expect(dialog.getByLabel('Evento').getByRole('option', { name: 'Outro evento' })).toHaveCount(0);
	await dialog.getByRole('button', { name: 'Cancelar' }).click();

	const decision = page.getByRole('region', { name: 'Decisão' });
	await decision.getByRole('button', { name: 'Aprovar', exact: true }).click();
	await expect(dialog.getByText(FOR_ALL)).toBeVisible();
	await expect(dialog.getByText('Assessor Técnico, pela formação')).toBeVisible();
	await expect(dialog.getByRole('combobox')).toHaveCount(0);
	await dialog.getByRole('button', { name: 'Aprovar' }).click();
	await expect(decision.getByText('Aprovado')).toBeVisible();
	await expect(decision.getByText('Quem pode reabrir este cadastro é o RH da Baja SAE BRASIL.')).toBeVisible();
	await expect(decision.getByRole('button')).toHaveCount(0);
});

test('without an education, the regional asks for it with the text ready', async ({ page }, info) => {
	await openAs(page, accountOf('sul', info), LIST);
	await page.getByRole('link', { name: `Sofia Sulista de ${info.project.name}` }).click();
	const decision = page.getByRole('region', { name: 'Decisão' });
	await expect(decision.getByRole('button', { name: 'Aprovar', exact: true })).toHaveCount(0);
	await decision.getByRole('button', { name: 'Pedir a formação' }).click();
	const dialog = page.getByRole('dialog');
	await expect(dialog.getByLabel(/a pessoa vai ler/)).toHaveValue(/falta a sua formação/);
	await expect(dialog.getByText(FOR_ALL)).toBeVisible();
	await dialog.getByRole('button', { name: 'Enviar para a pessoa' }).click();
	await expect(decision.getByText('Falta informação')).toBeVisible();
});

test('a rank from an old spreadsheet is for HR of Baja, who finds the person with the reason', async ({ page, browser }, info) => {
	const name = `Sara Sulista de ${info.project.name}`;
	await openAs(page, accountOf('sul', info), LIST);
	await page.getByRole('link', { name }).click();
	const decision = page.getByRole('region', { name: 'Decisão' });
	await expect(decision.getByText(/Quem decide o cargo, e aprova o cadastro, é o RH do programa principal/)).toBeVisible();
	await expect(decision.getByRole('button', { name: 'Aprovar', exact: true })).toHaveCount(0);

	const national = await (await browser.newContext()).newPage();
	await openAs(national, accountOf('rh2', info), '/gestao/voluntarios?prog=BAJA');
	await national.getByLabel('Precisa de atenção').selectOption('Espera o cargo, e um regional não pode decidir');
	await expect(national.getByRole('row', { name })).toContainText('Decida o cargo');
	await national.getByRole('link', { name }).click();
	await expect(national.getByText(/^Um regional espera por esta pessoa/)).toBeVisible();
	await expect(national.getByRole('region', { name: 'Decisão' }).getByRole('button', { name: 'Aprovar', exact: true })).toBeVisible();
	await national.context().close();
});
