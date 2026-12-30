/*
 * The config editor: what an admin sees and does.
 *
 * The invented events 14NE (under way) and 14SU (finished) are made anew
 * before each run by baja-php/tests/Support/config-screens-world.php. Each
 * test changes provas no other test touches. In every prova cars 1 to 4 have
 * 100, 50, 33.33 and 25 points.
 *
 * What is the same for the three kinds of config is here, with the text itself:
 * that is the view "JSON". A prova's "Campos" and "Fórmulas" are tested in
 * configurar-prova.spec.ts, a resultado's columns in configurar-resultado.spec.ts.
 *
 * What is an error, and what a save does to the points, is tested with the
 * database (baja-php/tests/Prova/Db/Config*Test.php). fixtures.ts makes
 * every test here fail when something on the page moves by itself.
 */
import { type Page, type TestInfo } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { placeOf } from './notas';

const EVENT = '14NE';
/** A prova of this test's own. The phone's run and the computer's use different ones: say 1 to 10. */
const provaFor = (info: TestInfo, number: number) => `A${String(info.project.name === 'celular' ? number : number + 10).padStart(2, '0')}`;
/** Three logins for each device: one may only ask so much a minute. */
const admin = (info: TestInfo, number: 1 | 2 | 3) => `config${info.project.name === 'celular' ? number : number + 3}`;
const address = (kind: string, id: string, event = EVENT) => `/configurar?evt=${event}&tipo=${kind}&id=${id}`;

const text = (page: Page) => page.getByLabel('Texto da configuração (JSON)');
const status = (page: Page) => page.locator('.save p[role=status]');
const check = (page: Page) => page.getByRole('button', { name: 'Conferir e salvar' });
const dialog = (page: Page) => page.getByRole('dialog');

/** Opens a prova at its text. */
async function openText(page: Page, where: string) {
	await page.goto(where);
	await showText(page);
}
const showText = (page: Page) => page.getByRole('button', { name: 'JSON', exact: true }).click();

/** Changes a part of the text as somebody who types would. */
async function replaceInText(page: Page, from: string, to: string) {
	const before = await text(page).inputValue();
	expect(before).toContain(from);
	await text(page).fill(before.replace(from, to));
}

async function saveInReview(page: Page) {
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(status(page)).toContainText('Salvo às');
}

test('from Início to a saved formula, seeing first what it changes', async ({ page }, info) => {
	const prova = provaFor(info, 1);
	await logIn(page, admin(info, 1));
	await page.goto(`/?evt=${EVENT}`);
	await page.getByRole('link', { name: 'Configurar provas, resultados e menu' }).click();
	await page.getByRole('link', { name: `Prova ${prova}` }).click();
	await expect(page.getByRole('heading', { name: `Prova ${prova}` })).toBeVisible();
	await showText(page);
	await expect(page.getByRole('heading', { name: 'Nenhum problema' })).toBeVisible();
	const place = await placeOf(check(page));

	await replaceInText(page, 'ROUND(100 * $Tmin / $T, 2)"', '$T",\n    "ZZZ": "$NADA"');
	await expect(status(page)).toHaveText('Há mudanças que ainda não foram salvas.');
	await check(page).click();
	await expect(dialog(page)).toContainText('Entrou:');
	await expect(dialog(page)).toContainText(`Resultado Resultado ${prova}: 4 carros mudam`);
	const best = dialog(page).getByRole('row', { name: /EQUIPE 4/ }).first();
	await expect(best).toContainText('4º → 1º');
	await expect(best).toContainText('Pontos: 25 → 40');
	await saveInReview(page);
	await expect(status(page)).toContainText('com os pontos já recalculados');
	expect(await placeOf(check(page))).toEqual(place);
	// The warning stays on its line, now and after opening again.
	const marked = async () => {
		const line = await page.getByRole('button', { name: /^Linha \d+$/ }).textContent();
		return (await text(page).inputValue()).split('\n')[Number(line?.replace('Linha ', '')) - 1];
	};
	expect(await marked()).toContain('$NADA');

	await page.getByRole('button', { name: 'Histórico' }).click();
	await expect(dialog(page)).toContainText(admin(info, 1));
	await dialog(page).getByRole('button', { name: 'O que mudou' }).click();
	await expect(dialog(page).locator('.added').filter({ hasText: '"$T"' })).toHaveCount(1);
	await page.keyboard.press('Escape');

	// Opened again, it is what was saved.
	await page.reload();
	await showText(page);
	await expect(text(page)).toHaveValue(/PTS_A\d\d": "\$T"/);
	await expect(page.getByRole('heading', { name: '1 aviso' })).toBeVisible();
	expect(await marked()).toContain('$NADA');
});

test('a mistake is shown on its line, and nothing is saved', async ({ page }, info) => {
	await logIn(page, admin(info, 1));
	await openText(page, address('prova', provaFor(info, 2)));
	const lines = (await text(page).inputValue()).split('\n');
	const formula = lines.findIndex((line) => line.includes('ROUND(')) + 1;
	const place = await placeOf(text(page));

	await replaceInText(page, '$Tmin / $T', '$Tmin / / $T');
	await check(page).click();
	await expect(status(page)).toHaveText('Nada foi salvo: 1 erro.');
	await expect(dialog(page)).toHaveCount(0);
	const list = page.getByRole('region', { name: 'Problemas' });
	await expect(list).toContainText('A fórmula não pode ser lida');
	await expect(page.locator('.mark.blocks')).toHaveCount(1);
	// The cursor is on that line already; the button brings it back later.
	const selected = () => text(page).evaluate((field: HTMLTextAreaElement) => field.value.slice(field.selectionStart, field.selectionEnd));
	expect(await selected()).toContain('/ / $T');
	await text(page).press('Control+Home');
	await list.getByRole('button', { name: `Linha ${formula}` }).click();
	expect(await selected()).toContain('/ / $T');
	expect(await placeOf(text(page))).toEqual(place);

	await replaceInText(page, '/ / $T', '/ $T');
	// It is checked while the person types, too.
	await expect(page.getByRole('heading', { name: 'Nenhum problema' })).toBeVisible();
	await check(page).click();
	await expect(dialog(page)).toContainText('Você não mudou nada.');
	await expect(dialog(page).getByRole('button', { name: 'Salvar' })).toHaveCount(0);
	await dialog(page).getByRole('button', { name: 'Voltar ao texto' }).click();
	await expect(text(page)).toBeVisible();
});

test('two formulas that need each other are refused by name', async ({ page }, info) => {
	await logIn(page, admin(info, 1));
	await openText(page, address('prova', provaFor(info, 3)));
	await replaceInText(page, '"pontos": {', '"pontos": {\n"IDA": "$VOLTA + 1",\n"VOLTA": "$IDA + 1",');
	await check(page).click();
	await expect(status(page)).toContainText('Nada foi salvo');
	await expect(page.getByRole('region', { name: 'Problemas' })).toContainText(/IDA, VOLTA|VOLTA, IDA/);
});

test('two admins on the same config: the second sees both texts before anything is replaced', async ({ page, browser }, info) => {
	const prova = provaFor(info, 4);
	const other = await (await browser.newContext({ baseURL: 'http://app.baja.local' })).newPage();
	await logIn(other, admin(info, 3));
	await logIn(page, admin(info, 2));
	await openText(page, address('prova', prova));
	await replaceInText(page, 'Tempo [s]', 'Tempo em segundos');

	await openText(other, address('prova', prova));
	await other.getByLabel('Nome', { exact: true }).fill('Nome do outro');
	await check(other).click();
	await saveInReview(other);

	await check(page).click();
	await expect(dialog(page)).toContainText('Outra pessoa salvou antes');
	await expect(dialog(page)).toContainText(`${admin(info, 3)} salvou em`);
	await expect(dialog(page)).toContainText('Nome do outro');
	await dialog(page).getByRole('button', { name: 'Continuar com o meu texto' }).click();
	await expect(text(page)).toHaveValue(/Tempo em segundos/);
	// The review now says that saving would undo the other one's name; so it is typed again.
	await check(page).click();
	await expect(dialog(page)).toContainText(/Nome: Nome do outro/);
	await dialog(page).getByRole('button', { name: 'Voltar ao texto' }).click();
	await page.getByLabel('Nome', { exact: true }).fill('Nome do outro');
	await check(page).click();
	await saveInReview(page);
	await other.reload();
	await showText(other);
	await expect(text(other)).toHaveValue(/Tempo em segundos/);
	await expect(other.getByLabel('Nome', { exact: true })).toHaveValue('Nome do outro');
	await other.context().close();
});

test('a save on the old page is noticed', async ({ page }, info) => {
	const prova = provaFor(info, 5);
	await logIn(page, admin(info, 2));
	await openText(page, address('prova', prova));
	await page.getByLabel('Nome', { exact: true }).fill('Pelo editor');

	const old = await page.context().newPage();
	await old.goto(`http://juiz.baja.local/${EVENT}/prova.php?id=${prova}`);
	await old.locator('[name="nome"]').fill('Pela página antiga');
	await old.locator('[name="act"][value="Atualizar"]').click();
	await old.close();

	await check(page).click();
	await expect(dialog(page)).toContainText('mudou fora deste editor');
	await expect(dialog(page)).toContainText('Pela página antiga');
	await dialog(page).getByRole('button', { name: 'Descartar o meu e abrir o salvo' }).click();
	await expect(page.getByLabel('Nome', { exact: true })).toHaveValue('Pela página antiga');
});

test('a finished event asks why, each time', async ({ page }, info) => {
	await logIn(page, admin(info, 2));
	await page.goto(address('resultado', `14SU_${info.project.name === 'celular' ? 'A01' : 'A02'}`, '14SU'));
	await expect(page.locator('.notice')).toContainText('Este evento está finalizado');
	await page.getByLabel('Nome', { exact: true }).fill('Resultado corrigido');
	await check(page).click();
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog(page)).toContainText('Escreva o motivo para salvar.');
	await expect(dialog(page).getByLabel('Por que mudar um evento finalizado?')).toBeFocused();
	await dialog(page).getByLabel('Por que mudar um evento finalizado?').fill('O nome estava errado');
	await saveInReview(page);

	await page.getByRole('button', { name: 'Histórico' }).click();
	await expect(dialog(page)).toContainText('Motivo: O nome estava errado');
	await page.keyboard.press('Escape');
	await page.getByLabel('Nome', { exact: true }).fill('Outra vez');
	await check(page).click();
	await expect(dialog(page).getByLabel('Por que mudar um evento finalizado?')).toHaveValue('');
});

test('backups: one with a name, and going back to a version', async ({ page }, info) => {
	const prova = provaFor(info, 6);
	await logIn(page, admin(info, 3));
	await openText(page, address('prova', prova));
	const first = await text(page).inputValue();
	await page.getByRole('button', { name: 'Backups' }).click();
	await expect(dialog(page)).toContainText('Nenhum backup ainda');
	await dialog(page).getByLabel('Guardar o texto que está no editor com o nome').fill('antes da etapa');
	await dialog(page).getByRole('button', { name: 'Guardar' }).click();
	await expect(dialog(page)).toContainText('Guardado como "antes da etapa".');
	await dialog(page).getByRole('button', { name: 'Fechar' }).click();

	await replaceInText(page, '100 *', '300 *');
	await check(page).click();
	await saveInReview(page);
	await page.getByRole('button', { name: 'Backups' }).click();
	await expect(dialog(page).getByRole('listitem')).toHaveCount(2);
	const named = dialog(page).getByRole('listitem').filter({ hasText: 'antes da etapa' });
	await named.getByRole('button', { name: 'Comparar com o editor' }).click();
	await expect(named.locator('.added')).toContainText('300 *');
	await named.getByRole('button', { name: 'Pôr no editor' }).click();
	await expect(text(page)).toHaveValue(first);
	await expect(status(page)).toContainText('Nada foi salvo ainda');
	await check(page).click();
	await saveInReview(page);
	await page.getByRole('button', { name: 'Histórico' }).click();
	await expect(dialog(page)).toContainText('Voltou a uma versão anterior (antes da etapa)');
});

test('a copy of a prova, and a new resultado that reads it', async ({ page }, info) => {
	const own = info.project.name === 'celular' ? 'C1' : 'C2';
	const prova = provaFor(info, 7);
	await logIn(page, admin(info, 3));
	await openText(page, address('prova', prova));
	await page.getByRole('link', { name: 'Fazer uma cópia' }).click();
	await expect(page.getByRole('heading', { name: 'Nova prova' })).toBeVisible();
	await showText(page);
	await expect(text(page)).toHaveValue(new RegExp(`PTS_${prova}`));

	// A code that is taken.
	await page.getByLabel('Código').fill('nor');
	await page.getByRole('button', { name: 'Conferir e criar' }).click();
	await dialog(page).getByRole('button', { name: 'Criar' }).click();
	await expect(page.locator('.save')).toContainText('o código já existe');
	await page.getByLabel('Código').fill(own);
	await page.getByLabel('Nome', { exact: true }).fill(`Prova copiada ${own}`);
	await page.getByRole('button', { name: 'Conferir e criar' }).click();
	await dialog(page).getByRole('button', { name: 'Criar' }).click();
	await expect(page.getByRole('heading', { name: `Prova ${own}` })).toBeVisible();
	await page.getByRole('button', { name: 'Histórico' }).click();
	await expect(dialog(page)).toContainText(`Criou como cópia de ${EVENT}_${prova}`);
	await page.keyboard.press('Escape');

	await page.goto(`/configurar?evt=${EVENT}&tipo=resultado&novo=1`);
	await page.getByLabel('Código').fill(own);
	await page.getByLabel('Nome', { exact: true }).fill('Página nova');
	await page.getByText('Provas que ele lê: nenhuma').click();
	await page.getByRole('checkbox', { name: `Prova copiada ${own}` }).check();
	await showText(page);
	await text(page).fill(`{"colunas": [{"header": "Pontos", "val": "$PTS_${prova}"}]}`);
	await page.getByRole('button', { name: 'Conferir e criar' }).click();
	await dialog(page).getByRole('button', { name: 'Criar' }).click();
	await expect(page.getByRole('heading', { name: `Resultado ${EVENT}_${own}` })).toBeVisible();
	await expect(page.getByText(`Provas que ele lê: ${own}`)).toBeVisible();
});

test('leaving with something typed asks first', async ({ page }, info) => {
	await logIn(page, admin(info, 1));
	await openText(page, address('prova', provaFor(info, 8)));
	await page.getByLabel('Nome', { exact: true }).fill('Ainda não salvo');
	const questions: string[] = [];
	page.once('dialog', (question) => (questions.push(question.message()), void question.dismiss()));
	await page.getByRole('link', { name: '← Evento de teste' }).click();
	await expect.poll(() => questions).toEqual([expect.stringContaining('não foi salvo')]);
	await expect(page.getByLabel('Nome', { exact: true })).toHaveValue('Ainda não salvo');
	page.once('dialog', (question) => void question.accept());
	await page.getByRole('link', { name: '← Evento de teste' }).click();
	await expect(page.getByRole('heading', { name: 'Configurar' })).toBeVisible();
});

// On the phone too: some people use a keyboard with a tablet.
test('the keyboard alone: change, find the mistake, correct it, save', async ({ page }, info) => {
	await logIn(page, admin(info, 2));
	await page.goto(address('prova', provaFor(info, 9)));
	await expect(page.getByRole('button', { name: 'JSON', exact: true })).toBeVisible();
	const focused = page.locator(':focus');
	const goTo = async (name: string, key: 'Tab' | 'Shift+Tab' = 'Tab') => {
		for (let press = 0; press < 40; press++) {
			await page.keyboard.press(key);
			const at = (await focused.count()) > 0 && (await focused.evaluate((element) => (element.tagName === 'TEXTAREA' ? 'text' : element.tagName === 'INPUT' ? 'name' : element.textContent?.trim())));
			if (name === at) return;
		}
		throw new Error(`${key} never reached ${name}`);
	};
	await goTo('JSON');
	await page.keyboard.press('Enter');
	await goTo('text');
	await page.keyboard.press('Control+Home');
	await page.keyboard.type('x');
	await goTo('Conferir e salvar', 'Shift+Tab');
	await page.keyboard.press('Enter');
	await expect(status(page)).toContainText('Nada foi salvo');
	await expect(text(page)).toBeFocused(); // on the line with the mistake
	await page.keyboard.press('Control+Home');
	await page.keyboard.press('Delete');
	await goTo('name', 'Shift+Tab');
	await page.keyboard.press('Control+A');
	await page.keyboard.type('Pelo teclado');
	await goTo('Conferir e salvar', 'Shift+Tab');
	await page.keyboard.press('Enter');
	await expect(dialog(page)).toContainText('Pelo teclado');
	await goTo('Salvar');
	await page.keyboard.press('Enter');
	await expect(status(page)).toContainText('Salvo às');
	await expect(page.getByLabel('Nome', { exact: true })).toHaveValue('Pelo teclado');
});

test('typing on while the check is on its way, and losing the connection in a save', async ({ page }, info) => {
	await logIn(page, admin(info, 3));
	await openText(page, address('prova', provaFor(info, 10)));
	const name = page.getByLabel('Nome', { exact: true });
	await name.fill('Primeiro');
	let answerNow = () => {};
	const held = new Promise<void>((resolve) => (answerNow = resolve));
	await page.route('**/api/app/config/prova?**', async (route) => {
		await held;
		await route.continue();
	});
	await check(page).click();
	await name.fill('Segundo');
	answerNow();
	await expect(status(page)).toHaveText('O texto mudou enquanto era conferido. Confira de novo.');
	await expect(dialog(page)).toHaveCount(0);
	await page.unroute('**/api/app/config/prova?**');

	await check(page).click();
	await expect(dialog(page)).toContainText('Segundo');
	await page.route('**/api/app/config/prova?**', (route) => route.abort());
	await dialog(page).getByRole('button', { name: 'Salvar' }).click();
	await expect(dialog(page).getByRole('alert')).toContainText('Sem conexão com o servidor');
	await page.unroute('**/api/app/config/prova?**');
	await saveInReview(page);
	await page.reload();
	await expect(name).toHaveValue('Segundo');
});

test('the menu of the results site', async ({ page }, info) => {
	// One menu for the event: only one of the two devices saves it.
	await logIn(page, admin(info, 3));
	await page.goto(`/configurar?evt=${EVENT}&tipo=menu`);
	await expect(page.getByRole('heading', { name: 'Menu do evento' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Backups' })).toHaveCount(0);
	await text(page).fill('{"a": ');
	await check(page).click();
	await expect(status(page)).toContainText('Nada foi salvo: 1 erro');
});

test('a judge who configures nothing', async ({ page }, info) => {
	await logIn(page, info.project.name === 'celular' ? 'notas1' : 'notas3');
	await page.goto('/?evt=13SE');
	await expect(page.getByRole('heading', { name: 'Suas páginas' })).toBeVisible();
	await expect(page.getByRole('link', { name: /Configurar/ })).toHaveCount(0);
	for (const where of [`/configurar?evt=${EVENT}`, address('prova', 'A01'), address('resultado', `${EVENT}_A01`), '/configurar?evt=13SE&tipo=prova&novo=1']) {
		await page.goto(where);
		await expect(page.locator('.notice')).toContainText('Não há nada aqui para você');
	}
});
