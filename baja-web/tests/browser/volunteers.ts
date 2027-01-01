/**
 * The made-up volunteers of these tests, and what several tests do with them.
 *
 * stack.sh creates them anew before each run (baja-infra/tests/app-stack/
 * seed-volunteers.php), and writes the secrets of their links to
 * .volunteers.json. Each exists twice, one for the phone and one for the
 * computer, because both run at the same time.
 */
import { readFileSync } from 'node:fs';
import { crc32, deflateSync } from 'node:zlib';
import { type Locator, type Page, type TestInfo } from '@playwright/test';
import { expect, expectLoggedInAs, fillLogin } from './fixtures';

export const EVENT = 'teste-aberto';
export const EVENT_NAME = 'Nacional de Teste';
export const CLOSED_EVENT = 'teste-encerrado';
/** The same event, for people without a finished degree. The first one is for people with one. */
export const COMISSARIOS_EVENT_NAME = 'Nacional para Comissários';
export const COMISSARIOS_SIGNUP = '/voluntarios/inscricao?evento=teste-comissarios';
export const TEAM_QUESTION = /^Você tem ligação ativa com alguma equipe\?/;
/** What is written after "Sim". */
export const TEAM_TEXT = 'Descreva a sua ligação';
export const SIGNUP = `/voluntarios/inscricao?evento=${EVENT}`;

interface Links {
	invitation: string;
	forwarded: string;
	stop: string;
	/** To the old address of somebody who has another record: it shows that both are theirs. */
	joins: string;
	/** Links to confirm another e-mail address. */
	emaillink: string;
	emailoutra: string;
	/** The made-up CPF of each person HR's tests look for. */
	cpf: Record<string, string>;
	/** The registration of Fabi, whose record has a bit of everything. */
	record: number;
}
type Told = { firstDay: string; lastDay: string; celular: Links; computador: Links };

export const told = JSON.parse(readFileSync(new URL('./.volunteers.json', import.meta.url), 'utf8')) as Told;
export const linksOf = (info: TestInfo): Links => told[info.project.name as 'celular' | 'computador'];

/** "novo" is vol-novo-celular on the phone and vol-novo-computador on the computer. */
export const accountOf = (who: string, info: TestInfo): string => `vol-${who}-${info.project.name}`;

/** Opens a page that needs a login, and logs in the way a person does. */
export async function openAs(page: Page, username: string, address = '/voluntarios') {
	await page.goto(`/entrar?para=${encodeURIComponent(address)}`);
	await fillLogin(page, username);
	await expectLoggedInAs(page, username);
	await expect(page).toHaveURL(new RegExp(`${address.replace(/[?/]/g, '\\$&')}`));
}

// ---- The selection of a round, which HR prepares ----------------------------

export const STEPS = '/gestao/voluntarios/selecao?prog=BAJA';
export const roundPicker = (page: Page) => page.getByRole('combobox', { name: 'Rodada', exact: true });

/** Opens one step of a round the way HR does: the tab, the round, the step. */
export async function openStep(page: Page, who: string, info: TestInfo, round: string, step?: string) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `Nacional da Seleção de ${info.project.name}: ${round}` });
	await expect(page).toHaveURL(/rodada=\d+/);
	if (step === undefined) return;
	await page.getByRole('listitem').getByRole('link', { name: step, exact: true }).click();
	await expect(page.getByRole('heading', { level: 1, name: step })).toBeVisible();
}

/** Opens "Dia" of an event the way HR does: the tab, the round, the step, the link. During the event the step is on "Dia" already. */
export async function openDay(page: Page, who: string, info: TestInfo, event: string) {
	await openAs(page, accountOf(who, info), STEPS);
	await roundPicker(page).selectOption({ label: `${event} de ${info.project.name}: Etapa presencial` });
	await page.getByRole('listitem').getByRole('link', { name: 'Alocação', exact: true }).click();
	await expect(page.getByRole('heading', { level: 1, name: 'Alocação' })).toBeVisible();
	await allocationLink(page, 'Dia').click();
	await expect(allocationLink(page, 'Dia')).toHaveAttribute('aria-current', 'page');
	await expect(placeOn(page, 'Projeto')).toBeVisible();
}
/** One of the links between the pages of the allocation. */
export const allocationLink = (page: Page, name: string): Locator => page.getByRole('navigation', { name: 'Alocação' }).getByRole('link', { name, exact: true });
/**
 * On a phone "Dia" begins with the day, and the way to most other pages is in two
 * menus: "Rodada e menu" and "Mais". Opens them. Where there is none, all the links
 * are on the page already.
 */
export async function openMenus(page: Page) {
	await expect(allocationLink(page, 'Mapa')).toBeVisible();
	for (const menu of [page.getByText('Rodada e menu'), page.getByRole('button', { name: 'Mais', exact: true })]) if (await menu.isVisible()) await menu.click();
}
/** One activity of the day on the screen, with its people. */
export const placeOn = (page: Page, name: string): Locator => page.getByRole('main').locator('section').filter({ has: page.getByRole('heading', { level: 2, name: new RegExp(`^${name}`) }) });
/** Everything HR can do with somebody on "Dia": touch the name, and "Mais opções" at the bottom of the page. */
export async function openOptions(page: Page, name: RegExp) {
	await page.getByRole('button', { name }).click();
	await page.getByRole('button', { name: /^Mais opções/ }).click();
}

/** What every sign-up needs: a part, one afternoon, the commitment. */
export async function fillSignup(page: Page) {
	await page.getByLabel('Competição').check();
	const when = page.getByRole('group', { name: 'Quando você pode trabalhar?' });
	await when.getByRole('checkbox').first().check();
	await when.getByLabel('Tarde').check();
	await page.getByLabel('Li e concordo', { exact: true }).check();
}

/** "Nunca participei", and waits until it is saved. */
export async function neverTookPart(page: Page) {
	await page.getByRole('button', { name: 'Nunca participei' }).click();
	await expect(page.getByText('Você disse que nunca participou')).toBeVisible();
}

export async function sendSignup(page: Page) {
	await page.getByRole('button', { name: 'Enviar minha inscrição' }).click();
	await expect(page.getByRole('heading', { name: /^Recebemos a sua inscrição/ })).toBeVisible();
}

/** Waits until what was typed is on the server. */
export async function draftSaved(page: Page) {
	await expect(page.getByText(/^Rascunho salvo às/)).toBeVisible();
}

/** One course that is finished. A course needs no name: the level, the school and the year say what HR needs. */
export async function addCourse(page: Page) {
	await page.getByRole('button', { name: 'Adicionar curso' }).click();
	await page.getByLabel('Graduação', { exact: true }).check();
	await page.getByLabel('Escola ou universidade').fill('Escola Inventada');
	await page.getByRole('group', { name: 'Já concluiu?' }).getByLabel('Sim').check();
	// Its name follows the "Sim" just above.
	await page.getByLabel('Ano em que concluiu').fill('2019');
}

/** "Você tem ligação ativa com alguma equipe?" */
export const teamAnswer = (page: Page, answer: 'Não' | 'Sim') => page.getByRole('group', { name: TEAM_QUESTION }).getByRole('radio', { name: answer, exact: true });
export const answerTeams = (page: Page, answer: 'Não' | 'Sim') => teamAnswer(page, answer).check();

/** Asked once for each version: when they register, or at a sign-up of somebody who never did. */
export const RULES_TICK = 'Li e concordo com as regras para voluntários';
export const agreeWithRules = (page: Page) => page.getByLabel(RULES_TICK).check();

/** A made-up picture, as a PNG file: one colour, and never a photo of somebody. */
export function picture(width = 600, height = 800, colour = [40, 110, 160]) {
	const part = (name: string, data: Buffer) => {
		const [size, sum] = [Buffer.alloc(4), Buffer.alloc(4)];
		const named = Buffer.concat([Buffer.from(name), data]);
		size.writeUInt32BE(data.length);
		sum.writeUInt32BE(crc32(named));
		return Buffer.concat([size, named, sum]);
	};
	const header = Buffer.alloc(13);
	header.writeUInt32BE(width, 0);
	header.writeUInt32BE(height, 4);
	header.set([8, 2], 8); // 8 bits for each of red, green and blue
	const row = Buffer.concat([Buffer.from([0]), Buffer.alloc(width * 3, Buffer.from(colour))]);
	const rows = deflateSync(Buffer.concat(Array<Buffer>(height).fill(row)));
	const buffer = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), part('IHDR', header), part('IDAT', rows), part('IEND', Buffer.alloc(0))]);
	return { name: 'foto.png', mimeType: 'image/png', buffer };
}

/** The photo itself, once it is on the page and not only its frame. */
export async function expectPhoto(page: Page, name: string) {
	const photo = page.getByRole('img', { name });
	await expect(photo).toBeVisible();
	await expect.poll(() => photo.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
}

/** Chooses a photo and keeps the square that is offered. */
export async function sendPhoto(page: Page) {
	await page.getByLabel('Escolher foto').or(page.getByLabel('Trocar a foto')).setInputFiles(picture());
	await page.getByRole('dialog', { name: 'Ajuste a sua foto' }).getByRole('button', { name: 'Usar esta foto' }).click();
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expectPhoto(page, 'A sua foto');
}

/** What is asked of somebody who wants to be a volunteer, up to "Recebemos". The phone may be on file already. */
export async function askToVolunteer(page: Page, { hasPhone = false } = {}) {
	await expect(page.getByRole('heading', { name: 'Quero ser voluntário' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Enviar meu cadastro' })).toBeVisible();
	if (hasPhone) await expect(page.getByLabel('Celular, com DDD')).toHaveCount(0);
	else await page.getByLabel('Celular, com DDD').fill('11 91234-5678');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await sendPhoto(page);
	await addCourse(page);
	await answerTeams(page, 'Não');
	await agreeWithRules(page);
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
}

/** One card of "Meu perfil". */
export const cardOf = (page: Page, title: string) => page.getByRole('region', { name: title });

/**
 * Every answer about volunteers takes 0.6 s. The check for things
 * that move by themselves forgives half a second after a press, so with quick
 * answers it would miss what jumps for somebody with a slow connection.
 */
export async function slowAnswers(page: Page) {
	await page.route(/\/api\/app\/(manage|volunteer|profile)/, async (route) => {
		await new Promise((done) => setTimeout(done, 600));
		await route.continue();
	});
}
