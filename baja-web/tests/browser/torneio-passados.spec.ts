/*
 * The real tournaments of past events, in a real browser.
 *
 * Only on Baja's site (playwright.config.ts): they are Baja's events, which no
 * other site shows. Three of them (24BR, 25BR and 26BR) do not list their
 * tournament in the event's menu: it opens by its address all the same.
 *
 * Everything else about brackets is in torneio.spec.ts.
 */
import { readFileSync } from 'node:fs';
import type { TournamentAnswer } from '../../src/lib/api/types.ts';
import { expect, test } from './fixtures';

const seedBracket = (event: string): TournamentAnswer =>
	JSON.parse(readFileSync(new URL(`../../src/lib/screens/resultados/bracket-fixtures/${event}.json`, import.meta.url), 'utf8'));

test('the real brackets of past events are all drawn as trees', async ({ page, request, site }) => {
	for (const event of ['23SU', '24SU', '25SU', '24BR', '25BR', '26BR']) {
		// The copies the other tests use must be what the API really sends.
		const answer: TournamentAnswer = await (await request.get(`/api/resultados/torneio.php?evt=${event}&id=${event}_SPR`)).json();
		const matches = (rounds: TournamentAnswer['rounds']) =>
			rounds.map(({ round, matches: all }) => [round, all.map((match) => ({ ...match, prova_id: undefined, slots: match.slots.map((slot) => ({ ...slot, seed: undefined })) }))]);
		expect(JSON.stringify(matches(answer.rounds)), event).toBe(JSON.stringify(matches(seedBracket(event).rounds)));

		await page.goto(`${site.results}?evt=${event}&r=${event}_SPR`);
		await expect(page.locator('h3:text-is("Quartas de final") + ol > li')).toHaveCount(4);
		await expect(page.locator('.tree > svg path')).toHaveCount(6);
	}
});
