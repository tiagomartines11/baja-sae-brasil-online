/*
 * The registry of permanent teams (Equipes permanentes), on a phone and on a
 * computer.
 *
 * A "permanent team" brings one or more cars to an event, year after year. Who
 * manages a program says here which team each car of each event is of.
 *
 * Which change is allowed is tested in PHP (tests/Equipes). Here the question
 * is what the person sees and can press. The invented event 13EP and its
 * schools are made anew before each run (baja-php/tests/Support/
 * teams-screens-world.php). The phone and the computer have cars and teams of
 * their own, because the tests run side by side.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, logIn, slowServer, test } from './fixtures';

const EVENT = '13EP';
const isPhone = (info: TestInfo) => info.project.name === 'celular';
/** "Baja Uma" has one team for each device, and so on. */
const mine = (info: TestInfo, name: string) => `${name} ${info.project.name}`;
/** Car 1 to 6 of this device. */
const car = (info: TestInfo, number: number) => (isPhone(info) ? number : number + 10);
/** Two people who manage the program. Each device has its own two: a login may only ask so much a minute. */
const person = (info: TestInfo, number: 1 | 2) => `equipes${isPhone(info) ? number : number + 2}`;

const TEAMS = '/gestao/equipes?prog=BAJA';
const table = (page: Page, name: string) => page.getByRole('region', { name, exact: true });
const row = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text });
const save = (page: Page, form: string) => page.getByRole('form', { name: form, exact: true }).getByRole('button', { name: 'Salvar', exact: true }).click();

/** Types letter by letter: rows that move are then an answer to the person, and not the page moving by itself. */
async function search(page: Page, text: string) {
	await page.getByLabel('Buscar', { exact: true }).fill('');
	await page.getByLabel('Buscar', { exact: true }).pressSequentially(text);
}
/** On a phone a table slides inside its frame, and the page itself never does. */
const expectNoWiderThanTheScreen = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

async function openTeam(page: Page, name: string) {
	await page.goto(TEAMS);
	await search(page, name);
	await page.getByRole('link', { name, exact: true }).click();
	await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible();
	await expectNoWiderThanTheScreen(page);
}

test('from Início to a new school, its team and the team\'s first car', async ({ page }, info) => {
	const [school, team] = [mine(info, 'Escola Teste Nova'), mine(info, 'Baja Nova')];
	await logIn(page, person(info, 1));
	await page.goto(`/?evt=${EVENT}`);
	await page.getByRole('link', { name: 'Equipes permanentes e escolas' }).click();

	// A school and its first campus, in one form.
	await page.getByRole('link', { name: 'Escolas', exact: true }).click();
	await page.getByRole('link', { name: 'Nova escola' }).click();
	await page.getByLabel('Nome da escola').fill(school);
	await page.getByLabel('Cidade').fill('Cidade Inventada');
	await page.getByLabel('Estado').selectOption('MG');
	await save(page, 'Escola');
	await expect(page.getByRole('heading', { name: school })).toBeVisible();
	await expect(page.getByText('Cidade Inventada, MG · 0 equipes')).toBeVisible();

	// Its team.
	await page.goto(TEAMS);
	await page.getByRole('link', { name: 'Nova equipe' }).click();
	await page.getByLabel('Nome da equipe').fill(team);
	await page.getByLabel('Escola', { exact: true }).selectOption(school);
	await page.getByLabel('Instagram').fill('https://example.com/nova');
	await save(page, 'Equipe');
	await expect(page.getByRole('heading', { name: team, level: 1 })).toBeVisible();
	await expect(page.getByText('Esta equipe ainda não tem carros.')).toBeVisible();

	// A car, from the ones that have no team.
	const number = car(info, 2);
	await page.getByRole('link', { name: 'Ver os carros sem equipe' }).click();
	await search(page, `${EVENT} Carro ${number}`);
	await page.getByRole('button', { name: `Escolher a equipe do carro ${number} de ${EVENT}` }).click();
	await page.getByLabel('Buscar equipe').fill(team);
	await page.getByRole('dialog').getByRole('button', { name: team }).click();
	await expect(page.getByRole('dialog')).toBeHidden();
	// The row stays, and leads to the team.
	await page.getByRole('link', { name: team }).click();
	await expect(row(page, `Carro ${number}`)).toContainText('ESCOLA COMO ERA NO EVENTO');
	await expect(page.getByRole('listitem').filter({ hasText: `ligou o carro ${number} de ${EVENT}` })).toContainText(person(info, 1));
});

test('a car is moved to another team, and then left without one', async ({ page }, info) => {
	const number = car(info, 1);
	const choose = page.getByRole('button', { name: `Escolher a equipe do carro ${number} de ${EVENT}` });
	await logIn(page, person(info, 1));
	await slowServer(page);
	await openTeam(page, mine(info, 'Baja Uma'));

	await choose.click();
	await page.getByLabel('Buscar equipe').fill(mine(info, 'Baja Outra'));
	await page.getByRole('dialog').getByRole('button', { name: mine(info, 'Baja Outra') }).click();
	await expect(row(page, `Carro ${number}`).getByRole('link', { name: mine(info, 'Baja Outra') })).toBeVisible();
	await expect(page.getByRole('listitem').filter({ hasText: `tirou o carro ${number} de ${EVENT}` })).toBeVisible();

	await choose.click();
	await page.getByRole('button', { name: 'Deixar o carro sem equipe' }).click();
	await expect(row(page, `Carro ${number}`)).toContainText('sem equipe');
	await page.reload();
	await expect(page.getByText('Esta equipe ainda não tem carros.')).toBeVisible();
});

test('the lists sort by their headers and are searched without accents', async ({ page }, info) => {
	await logIn(page, person(info, 1));
	await page.goto(TEAMS);
	await search(page, 'SAO INVENTADO ' + info.project.name);
	const names = () => table(page, 'Equipes').getByRole('row').getByRole('link').allTextContents();
	// The new school of the first test is in another city.
	const [one, other] = [mine(info, 'Baja Uma'), mine(info, 'Baja Outra')];
	await expect.poll(names).toEqual([other, one]);
	await page.getByRole('button', { name: 'Equipe', exact: true }).click();
	await expect.poll(names).toEqual([other, one]);
	await page.getByRole('button', { name: 'Equipe', exact: true }).click();
	await expect.poll(names).toEqual([one, other]);
	await expect(row(page, one)).not.toContainText('campus');

	// The campus is only said where there are two to tell apart.
	await search(page, 'escola teste baja duas');
	await expect(row(page, 'Baja Duas')).toContainText('Escola Teste Duas, campus Sul');
	await expectNoWiderThanTheScreen(page);
});

test('what is wrong is said beside its field, and nothing typed is lost', async ({ page }, info) => {
	await logIn(page, person(info, 2));
	await openTeam(page, mine(info, 'Baja Outra'));
	await page.getByLabel('Site').fill('javascript:alert(1)');
	await page.getByLabel('Nome curto').fill('Curto');
	await save(page, 'Equipe');
	await expect(page.getByText('O endereço precisa começar com https:// ou http://.')).toBeVisible();
	await expect(page.getByLabel('Nome curto')).toHaveValue('Curto');

	// Leaving without saving asks first.
	page.once('dialog', (question) => question.dismiss());
	await page.getByRole('link', { name: '← Equipes permanentes' }).click();
	await expect(page.getByLabel('Nome curto')).toHaveValue('Curto');

	await page.getByLabel('Site').fill('https://example.com/');
	await save(page, 'Equipe');
	await expect(page.getByText('Equipe salva.')).toBeVisible();
	await page.getByRole('link', { name: '← Equipes permanentes' }).click();
	await expect(page).toHaveURL(TEAMS);
});

/**
 * Two people have the same team open. The second to save is told what the first
 * one stored, keeps what they typed, and decides.
 */
test('two people change the same team', async ({ page, browser }, info) => {
	await logIn(page, person(info, 1));
	await openTeam(page, mine(info, 'Baja Uma'));
	const context = await browser.newContext({ ...info.project.use });
	const other = await context.newPage();
	await logIn(other, person(info, 2));
	await openTeam(other, mine(info, 'Baja Uma'));

	await other.getByLabel('Ano de fundação').fill('1995');
	await save(other, 'Equipe');
	await expect(other.getByText('Equipe salva.')).toBeVisible();
	await context.close();

	await slowServer(page);
	await page.getByLabel('Nome curto').fill('Uma');
	await save(page, 'Equipe');
	const conflict = page.getByRole('dialog', { name: 'Outra pessoa salvou antes' });
	await expect(conflict).toContainText(`${person(info, 2)} salvou enquanto você editava`);
	await expect(conflict.getByRole('listitem').filter({ hasText: 'Ano de fundação: 1995' })).toBeVisible();
	await conflict.getByRole('button', { name: 'Voltar' }).click();
	await expect(page.getByLabel('Nome curto')).toHaveValue('Uma');
	await page.getByLabel('Ano de fundação').fill('1995');
	await save(page, 'Equipe');
	await expect(page.getByText('Equipe salva.')).toBeVisible();
});

/** The school also has a team of AeroDesign, which this person does not manage. */
test('a school shared with another program is read, not changed', async ({ page }, info) => {
	await logIn(page, person(info, 2));
	await page.goto(`${TEAMS}&ver=escolas`);
	await search(page, 'escola teste comum');
	await page.getByRole('link', { name: 'Escola Teste Comum' }).click();
	await expect(page.getByText('Há equipes de AERO, BAJA aqui.')).toBeVisible();
	await expect(page.getByLabel('Nome da escola')).toBeDisabled();
	await expect(page.getByRole('button', { name: 'Salvar' })).toBeDisabled();

	// One more campus hurts nobody.
	const city = mine(info, 'Cidade');
	await page.getByRole('button', { name: 'Acrescentar um campus' }).click();
	await page.getByRole('textbox', { name: 'Cidade' }).fill(city);
	await save(page, 'Novo campus');
	await expect(page.getByText('Campus salvo.')).toBeVisible();
	await expect(page.getByRole('button', { name: `Mudar o campus ${city}` })).toBeVisible();
});

test('nobody else gets in', async ({ page }) => {
	await page.goto(TEAMS);
	await expect(page.getByText('Entre para continuar')).toBeVisible();
	await logIn(page, 'juiz2');
	await page.goto(TEAMS);
	await expect(page.getByText('Você não cuida das equipes deste programa')).toBeVisible();
	await page.goto('/gestao/equipe');
	await expect(page.getByText('Falta dizer qual é a equipe')).toBeVisible();
});
