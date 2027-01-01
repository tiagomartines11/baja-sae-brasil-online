/**
 * What the tests of the score screens share (notas-*.spec.ts).
 *
 * They use the invented event 13SE, made anew before each run by
 * baja-php/tests/Support/score-screens-world.php: cars 1 to 45, car 9 absent,
 * and the invented logins notas1 to notas16 may enter the scores of its provas:
 *
 *   NOR  a normal prova with a field of each kind
 *   TEN  three attempts, each with time OR distance, and cones
 *   ROL  a rolling prova (penalties)
 *   LAP  a lap counting prova
 *   OR1 to OR3  for ordenar-tabelas.spec.ts only, with a few scores already in
 *
 * Tests run at the same time, so each uses cars no other test uses.
 */
import { type BrowserContext, type Locator, type Page, type TestInfo } from '@playwright/test';
import { expect } from './fixtures';

const EVENT = '13SE';

/** The phone's run of a test and the computer's use different cars: say one from 1 to 22. */
export function carFor(info: TestInfo, car: number): number {
	const own = info.project.name === 'celular' ? car : car + 22;
	if (car < 1 || car > 22 || own === 9) throw new Error(`choose another car than ${car}`);
	return own;
}

/** Two judges for this test. Each file has its own, on each device: one login may only ask so much a minute. */
export function judges(info: TestInfo): { me: string; other: string } {
	const file = ['notas-lancamentos', 'notas-carro', 'notas-sem-sinal', 'ordenar-tabelas'].findIndex((name) => info.file.includes(name));
	const first = 1 + 4 * file + (info.project.name === 'celular' ? 0 : 2);
	return { me: `notas${first}`, other: `notas${first + 1}` };
}

export function address(prova: string, car?: number): string {
	return `/notas?evt=${EVENT}&p=${prova}${car === undefined ? '' : `&carro=${car}`}`;
}

export const statusBar = (page: Page) => page.locator('.status');

/** Where something is in the page. Not on the screen: a browser may scroll to the field it goes to, and that moves nothing. */
export function placeOf(thing: Locator) {
	return thing.evaluate((element) => {
		const { left, top, width, height } = element.getBoundingClientRect();
		return { left: left + scrollX, top: top + scrollY, width, height };
	});
}

/** The sheet as the server has it now, asked with the page's own login. */
export async function onServer(page: Page, prova: string, car: number) {
	const session = await (await page.request.get('/api/app/session')).json();
	const answer = await page.request.get(`/api/app/scores?evt=${EVENT}&p=${prova}`, { headers: { 'X-CSRF-Token': session.csrf_token } });
	expect(answer.status()).toBe(200);
	const { sheet } = await answer.json();
	return { ...sheet.cars.find((one: { number: number }) => one.number === car), form: sheet.form };
}

/** Another judge saves the car, or one `entry` of it, straight at the server. `context` is logged in as them. */
export async function saveAs(context: BrowserContext, prova: string, car: number, action: string, values: Record<string, unknown>, entry: string | null = null) {
	const session = await (await context.request.get('/api/app/session')).json();
	const page = context.pages()[0];
	const { version, form } = await onServer(page, prova, car);
	const answer = await context.request.post(`/api/app/scores?evt=${EVENT}&p=${prova}`, {
		headers: { 'X-CSRF-Token': session.csrf_token, Origin: 'http://app.baja.local' },
		data: { id: crypto.randomUUID(), action, car, form, version: action === 'add' ? null : version, entry, values }
	});
	expect((await answer.json()).result).toBe('saved');
}

/**
 * The phone locks and unlocks, or the judge looks at another app and comes
 * back. The page then reads again what waits on the device, and asks the server.
 */
export async function hideAndShow(page: Page) {
	const answer = page.waitForResponse('**/api/app/scores?*');
	await page.evaluate(() => {
		for (const isHidden of [true, false]) {
			Object.defineProperty(document, 'hidden', { configurable: true, get: () => isHidden });
			document.dispatchEvent(new Event('visibilitychange'));
		}
	});
	await answer;
	await page.waitForTimeout(500); // whatever that changes on the page has happened
}

/** The server refuses every save of this car, until told otherwise. */
export async function refuseSaves(page: Page, car: number) {
	let isRefusing = true;
	await page.route('**/api/app/scores?*', (route) =>
		route.request().method() === 'POST' && route.request().postDataJSON().car === car && isRefusing
			? route.fulfill({ status: 400, json: { error: 'Recusada para o teste.', code: 'invalid_fields' } })
			: route.fallback()
	);
	return () => (isRefusing = false);
}

/** The saves of this car reach the server only after the returned function is called. */
export async function holdSaves(page: Page, car: number) {
	let release = () => {};
	const isReleased = new Promise<void>((done) => (release = done));
	await page.route('**/api/app/scores?*', async (route) => {
		if (route.request().method() === 'POST' && route.request().postDataJSON().car === car) await isReleased;
		await route.fallback();
	});
	return () => release();
}

/** "Abrir" of the refused score, in the list behind the status bar. */
export async function openRefused(page: Page) {
	await statusBar(page).getByRole('button').click();
	await page.getByRole('dialog').getByRole('link', { name: 'Abrir' }).click();
	await expect(page.getByRole('dialog', { name: 'Notas neste aparelho' })).toHaveCount(0);
}

/** Fills in the normal prova NOR. A test names only what matters to it. */
export async function fillNormal(page: Page, values: { time?: string; penalty?: string; hour?: string; present?: string } = {}) {
	await page.getByLabel('Presente').selectOption(values.present ?? 'SIM');
	await page.getByLabel('Tempo [s]').fill(values.time ?? '12,5');
	await page.getByLabel('Penalidade', { exact: true }).fill(values.penalty ?? '0');
	await page.getByLabel('Hora').fill(values.hour ?? '10:30');
}
