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
export const TEAM_QUESTION = 'Você tem algum vínculo com alguma equipe de baja';
export const SIGNUP = `/voluntarios/inscricao?evento=${EVENT}`;

interface Links {
	invitation: string;
	forwarded: string;
	stop: string;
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

/** "Continuar", and waits for the next section. */
export async function goOn(page: Page, nextTitle: string) {
	await page.getByRole('button', { name: 'Continuar' }).click();
	await expect(page.getByRole('heading', { level: 2, name: nextTitle })).toBeVisible();
}

/** Waits until what was typed is on the server. */
export async function draftSaved(page: Page) {
	await expect(page.getByText(/^Rascunho salvo às/)).toBeVisible();
}

/** The registration form, from its first section to "Enviar". */
export async function fillRegistration(page: Page) {
	await expect(page.getByText('1 de 3')).toBeVisible();
	await page.getByLabel('Celular, com DDD').fill('11 91234-5678');
	await page.getByRole('group', { name: 'Você tem CPF?' }).getByLabel('Não').check();
	await goOn(page, 'Formação');
	await page.getByLabel('Graduação').check();
	await page.getByRole('group', { name: 'Já concluiu?' }).getByLabel('Sim').check();
	// This one appeared because of the "Sim" just above.
	await page.getByLabel('Em que ano?').fill('2019');
	await goOn(page, 'Equipes');
	await page.getByLabel(TEAM_QUESTION).fill('Não');
	await goOn(page, 'Suas respostas');
	await page.getByRole('button', { name: 'Enviar meu cadastro' }).click();
	await expect(page.getByRole('heading', { name: 'Recebemos o seu cadastro' })).toBeVisible();
}

/**
 * Every answer about volunteers takes 0.6 s. The check for things
 * that move by themselves forgives half a second after a press, so with quick
 * answers it would miss what jumps for somebody with a slow connection.
 */
export async function slowAnswers(page: Page) {
	await page.route(/\/api\/app\/(manage|volunteer|my-data)/, async (route) => {
		await new Promise((done) => setTimeout(done, 600));
		await route.continue();
	});
}
