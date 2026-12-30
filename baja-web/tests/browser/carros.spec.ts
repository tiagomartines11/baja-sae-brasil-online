/*
 * The cars of an event (Carros do evento), on a phone and on a computer.
 *
 * A "car" is one appearance in one event: number 25 of 26BR. A "permanent
 * team" is who brings a car, year after year.
 *
 * Which change is allowed is tested in PHP (tests/Equipes/Db/CarsTest.php).
 * Here the question is what the person sees and can press. The invented events
 * are made anew before each run (baja-php/tests/Support/
 * teams-screens-world.php). The phone and the computer have events of their
 * own, because the tests run side by side.
 */
import type { Page, TestInfo } from '@playwright/test';
import { expect, logIn, slowServer, test } from './fixtures';

const device = (info: TestInfo) => (info.project.name === 'celular' ? 1 : 2);
/** 13C1 on the phone and 13C2 on the computer, and so on. */
const event = (info: TestInfo, kind: 'C' | 'M' | 'F') => `13${kind}${device(info)}`;
/** Manages the program, and so its events and its teams. */
const manager = (info: TestInfo) => `carros${device(info)}`;
/** Manages only the event 13C1 (or 13C2). */
const ofTheEvent = (info: TestInfo) => `carros${device(info) + 2}`;

const row = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text });
const save = (page: Page) => page.getByRole('form', { name: 'Carro', exact: true }).getByRole('button', { name: 'Salvar', exact: true }).click();
/** On a phone a table slides inside its frame, and the page itself never does. */
const expectNoWiderThanTheScreen = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);

test('from Início to a new car, filled in with the team\'s last event', async ({ page }, info) => {
	const evt = event(info, 'C');
	await logIn(page, manager(info));
	await page.goto(`/?evt=${evt}`);
	await page.getByRole('link', { name: 'Carros do evento' }).click();
	await expect(row(page, 'Da Casa')).toContainText('sem equipe');
	await expectNoWiderThanTheScreen(page);

	await page.getByRole('link', { name: 'Novo carro' }).click();
	await page.getByRole('button', { name: 'Escolher a equipe' }).click();
	await page.getByLabel('Buscar equipe').fill('volta');
	await page.getByRole('dialog').getByRole('button', { name: 'Baja Volta' }).click();
	// It brought cars 1 and 2. Number 1 is taken here, so this is the other one.
	await expect(page.getByText('Preenchido com o carro da equipe em 13B0.')).toBeVisible();
	await expect(page.getByLabel('Número')).toHaveValue('2');
	await expect(page.getByLabel('Nome no evento')).toHaveValue('Volta Dois');
	// The event had "S", a region. The team's campus knows the state.
	await expect(page.getByLabel('Estado')).toHaveValue('SP');
	await expectNoWiderThanTheScreen(page);

	// A number that somebody has is said while it is typed.
	await page.getByLabel('Número').fill('1');
	await expect(page.getByText('Já é de Da Casa. Escolha outro.')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Salvar', exact: true })).toBeDisabled();
	await page.getByLabel('Número').fill('2');
	await save(page);
	await expect(row(page, 'Volta Dois')).toContainText('Baja Volta');
});

test('cars are marked as present in the list, and no row moves', async ({ page }, info) => {
	await logIn(page, manager(info));
	await page.goto(`/gestao/carros?evt=${event(info, 'C')}`);
	const box = page.getByLabel('Carro 14 presente');
	await expect(box).toBeChecked();
	await page.getByRole('button', { name: 'Presente', exact: true }).click();
	const order = () => page.getByRole('row').getByRole('link').allTextContents();
	const before = await order();
	await box.uncheck();
	await expect(box).toBeEnabled();
	expect(await order()).toEqual(before);
	await page.reload();
	await expect(box).not.toBeChecked();
	// And again, twice in a row from the same screen.
	await box.check();
	await expect(box).toBeEnabled();
	await box.uncheck();
	await expect(box).toBeEnabled();
	await box.check();
	await expect(box).toBeEnabled();
	await page.reload();
	await expect(box).toBeChecked();
});

test('a car with scores is not deleted, and one added by mistake is', async ({ page }, info) => {
	const evt = event(info, 'C');
	await logIn(page, manager(info));
	await page.goto(`/gestao/carros?evt=${evt}&carro=1`);
	await expect(page.getByRole('heading', { name: 'Este carro não pode ser apagado' })).toBeVisible();
	await expect(page.getByRole('listitem').filter({ hasText: 'notas em Prova Inventada' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Apagar o carro' })).toHaveCount(0);
	await expect(page.getByRole('button', { name: 'Marcar ausente' })).toBeVisible();
	await expectNoWiderThanTheScreen(page);

	await page.goto(`/gestao/carros?evt=${evt}&carro=12`);
	await page.getByRole('button', { name: 'Apagar o carro' }).click();
	await page.getByRole('button', { name: 'Apagar mesmo' }).click();
	await expect(row(page, 'Da Casa')).toBeVisible();
	await expect(row(page, 'Enganado')).toHaveCount(0);
});

test('many cars are added from another event', async ({ page }, info) => {
	const evt = event(info, 'M');
	await logIn(page, manager(info));
	await page.goto(`/gestao/carros?evt=${evt}`);
	await page.getByRole('link', { name: 'Adicionar vários' }).click();
	await page.getByLabel('Evento anterior').selectOption('13B0');
	const add = page.getByRole('button', { name: /^Adicionar \d+ carro/ });
	/** With the keyboard, as a person does. fill() presses no key, so the digits, aligned to the right, would count as something that moved by itself (fixtures.ts). */
	const typeNumber = async (number: string) => {
		await page.getByLabel('Número de Volta Um').press('ControlOrMeta+a');
		await page.keyboard.type(number);
	};

	// The team that is here already starts out of it. Number 1 is somebody's.
	await expect(page.getByLabel('Adicionar Sozinha')).not.toBeChecked();
	await expect(row(page, 'Sozinha')).toContainText('A equipe já tem o carro 30');
	await expect(row(page, 'Volta Um')).toContainText('Já é de Da Casa');
	await expect(add).toHaveText('Adicionar 3 carros');
	await expect(add).toBeDisabled();
	await expectNoWiderThanTheScreen(page);

	await typeNumber('2');
	await expect(row(page, 'Volta Dois')).toContainText('Repetido nesta lista');
	await typeNumber('31');
	await add.click();
	await expect(page.getByText('3 carros adicionados')).toBeVisible();
	await page.getByRole('link', { name: 'Ver os carros do evento' }).click();
	await expect(row(page, 'Volta Um')).toContainText('31');
	await expect(row(page, 'Volta Dois')).toContainText('Baja Volta');
	await expect(row(page, 'Avulso')).toContainText('sem equipe');
});

/** The second to save is told what the first one stored, keeps what they typed, and decides. */
test('two people change the same car', async ({ page, browser }, info) => {
	const address = `/gestao/carros?evt=${event(info, 'C')}&carro=13`;
	await logIn(page, manager(info));
	await page.goto(address);
	await expect(page.getByLabel('Cidade')).toHaveValue('Cidade');
	const context = await browser.newContext({ ...info.project.use });
	const other = await context.newPage();
	await logIn(other, ofTheEvent(info));
	await other.goto(address);
	await other.getByLabel('Cidade').fill('Outra Cidade');
	await save(other);
	await expect(other.getByText('Carro salvo.')).toBeVisible();
	await context.close();

	await slowServer(page);
	await page.getByLabel('Desclassificado').check();
	await save(page);
	const conflict = page.getByRole('dialog', { name: 'Outra pessoa salvou antes' });
	await expect(conflict).toContainText(`${ofTheEvent(info)} salvou este carro`);
	await expect(conflict.getByRole('listitem').filter({ hasText: 'Cidade: Outra Cidade' })).toBeVisible();
	await conflict.getByRole('button', { name: 'Voltar' }).click();
	await expect(page.getByLabel('Desclassificado')).toBeChecked();
	// It can be read again, to copy from it.
	await page.getByRole('button', { name: 'Ver o que mudou' }).click();
	await expect(conflict).toBeVisible();
	await page.keyboard.press('Escape');
	await page.getByLabel('Cidade').fill('Outra Cidade');
	await save(page);
	await expect(page.getByText('Carro salvo.')).toBeVisible();
	await expect(page.getByRole('listitem').filter({ hasText: 'Desclassificado: não → sim' })).toContainText(manager(info));
});

/** Who manages the program makes the team right there. Who manages only the event is told what to do. */
test('a team that is not in the registry yet', async ({ page }, info) => {
	const evt = event(info, 'C');
	const team = `Baja Inventada Agora ${info.project.name}`;
	await logIn(page, ofTheEvent(info));
	await page.goto(`/gestao/carros?evt=${evt}&carro=novo`);
	await page.getByRole('button', { name: 'Escolher a equipe' }).click();
	await expect(page.getByText('Deixe o carro sem equipe.')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Criar uma equipe nova' })).toHaveCount(0);

	await page.context().clearCookies();
	await logIn(page, manager(info));
	await page.goto(`/gestao/carros?evt=${evt}&carro=novo`);
	await page.getByLabel('Número').fill('50');
	await page.getByLabel('Nome no evento').fill(team);
	await page.getByRole('button', { name: 'Escolher a equipe' }).click();
	await page.getByRole('button', { name: 'Criar uma equipe nova' }).click();
	await expect(page.getByLabel('Nome da equipe')).toHaveValue(team);
	await page.getByLabel('Escola da equipe').selectOption('Escola Teste Carros');
	await page.getByRole('button', { name: 'Criar a equipe' }).click();
	// Chosen at once. What was typed stays, and the school comes with the team.
	await expect(page.getByRole('button', { name: 'Mudar a equipe' })).toBeVisible();
	await expect(page.getByLabel('Número')).toHaveValue('50');
	await expect(page.getByLabel('Escola', { exact: true })).toHaveValue('Escola Teste Carros');
	await save(page);
	await expect(row(page, team)).toContainText('50');
});

test('in a finished event only the team can change', async ({ page }, info) => {
	const evt = event(info, 'F');
	await logIn(page, manager(info));
	await page.goto(`/gestao/carros?evt=${evt}`);
	await expect(page.getByText('Este evento terminou: nada mais pode ser alterado nele')).toBeVisible();
	await expect(page.getByRole('checkbox')).toHaveCount(0);
	await page.getByRole('link', { name: 'Do Passado' }).click();
	await expect(page.getByText('Só a equipe permanente do carro ainda pode mudar.')).toBeVisible();
	await expect(page.getByLabel('Nome no evento')).not.toBeEditable();
	await expect(page.getByLabel('Presente')).toBeDisabled();
	await expect(page.getByRole('button', { name: 'Escolher a equipe' })).toBeEnabled();
});

test('nobody else gets in', async ({ page }, info) => {
	const address = `/gestao/carros?evt=${event(info, 'M')}`;
	await page.goto(address);
	await expect(page.getByText('Entre para continuar')).toBeVisible();
	// This person manages another event of the same program.
	await logIn(page, ofTheEvent(info));
	await page.goto(address);
	await expect(page.getByText('Você não cuida dos carros deste evento')).toBeVisible();
	await page.goto('/gestao/carros');
	await expect(page.getByText('Falta dizer qual é o evento')).toBeVisible();
});
