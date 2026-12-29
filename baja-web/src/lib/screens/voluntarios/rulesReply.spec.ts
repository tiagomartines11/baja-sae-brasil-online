import { describe, expect, it } from 'vitest';
import { RulesReply, type VolunteerRules } from './rulesReply.svelte.ts';

const RULES: VolunteerRules = { id: 7, title: 'Regras de exemplo', version: '1', url: 'https://exemplo.invalid/regras', body: 'Texto', is_accepted: false, have_changed: false };
/** The rules this person has, and the ones the server has by the time they send. */
const reply = (rules: VolunteerRules | null, now = rules) => new RulesReply(rules, async () => ({ rules: now }));

describe('RulesReply', () => {
	it('needs the tick, and sends which version was ticked', () => {
		const asked = reply(RULES);
		expect([asked.check(), asked.error, asked.toSend]).toEqual([false, 'Leia as regras e marque que você leu e concorda.', null]);
		asked.tick(true);
		expect([asked.check(), asked.error, asked.toSend]).toEqual([true, '', 7]);
	});

	it('asks nothing of who agreed before, or where there are no rules', () => {
		for (const rules of [{ ...RULES, is_accepted: true }, null]) {
			const same = reply(rules);
			expect([same.isAsked, same.check(), same.toSend]).toEqual([false, true, null]);
		}
	});

	it('takes a new version that came while the page was open, and asks again', async () => {
		const newer = { ...RULES, id: 8, version: '2' };
		for (const before of [RULES, { ...RULES, is_accepted: true }]) {
			const asked = reply(before, newer);
			asked.tick(true);
			expect(await asked.isOutdated()).toBe(true);
			expect([asked.rules?.id, asked.isTicked, asked.toSend]).toEqual([8, false, null]);
			expect(asked.error).toContain('As regras mudaram');
		}
	});

	it('keeps the tick when the refusal was about something else, or nothing came back', async () => {
		for (const asked of [reply(RULES), new RulesReply(RULES, () => Promise.reject(new Error('offline')))]) {
			asked.tick(true);
			expect([await asked.isOutdated(), asked.toSend]).toEqual([false, 7]);
		}
	});
});
