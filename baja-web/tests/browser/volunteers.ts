/**
 * The made-up volunteers of these tests, and what several tests do with them.
 *
 * stack.sh creates them anew before each run (baja-infra/tests/app-stack/
 * seed-volunteers.php), and writes the secrets of their links to
 * .volunteers.json. Each exists twice, one for the phone and one for the
 * computer, because both run at the same time.
 */
import { readFileSync } from 'node:fs';
import { type Page, type TestInfo } from '@playwright/test';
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

/** What every sign-up needs: a part, one afternoon, the commitment. */
export async function fillSignup(page: Page) {
	await page.getByLabel('Competição').check();
	const when = page.getByRole('group', { name: 'Quando você pode trabalhar?' });
	await when.getByRole('checkbox').first().check();
	await when.getByLabel('Tarde').check();
	await page.getByLabel('Li e concordo').check();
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

/** What is asked of somebody who wants to be a volunteer, up to "Recebemos". The phone may be on file already. */
export async function askToVolunteer(page: Page, { hasPhone = false } = {}) {
	await expect(page.getByRole('heading', { name: 'Quero ser voluntário' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Enviar meu cadastro' })).toBeVisible();
	if (hasPhone) await expect(page.getByLabel('Celular, com DDD')).toHaveCount(0);
	else await page.getByLabel('Celular, com DDD').fill('11 91234-5678');
	await page.getByLabel('Sou estrangeiro e não tenho CPF').check();
	await addCourse(page);
	await answerTeams(page, 'Não');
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
