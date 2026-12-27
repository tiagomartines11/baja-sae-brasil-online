/*
 * Tests for teamsReply.svelte.ts: what somebody says about teams when they
 * sign up. HR uses it so that nobody judges a team they are connected to, so
 * "still the same" must never be assumed.
 */
import { describe, expect, it } from 'vitest';
import { TeamsReply } from './teamsReply.svelte.ts';

const ADVISER = { has_tie: true, text: 'Fui da Equipe Inventada.' };

describe('TeamsReply', () => {
	it('has to be answered: the page never assumes that nothing changed', () => {
		const reply = new TeamsReply(ADVISER);
		expect(reply.check()).toBe(false);
		expect(reply.error).toBe('Diga se continua igual.');
		reply.answer(true);
		expect([reply.check(), reply.toSend, reply.isDirty]).toEqual([true, null, false]);
	});

	it('that changed starts from the old words, and may be "Não" now', () => {
		const reply = new TeamsReply(ADVISER);
		reply.answer(false);
		expect(reply.check()).toBe(false);
		reply.choose(true);
		reply.text += ' Agora oriento a equipe. ';
		expect(reply.check()).toBe(true);
		expect(reply.toSend).toEqual({ has_tie: true, text: 'Fui da Equipe Inventada. Agora oriento a equipe.' });
		expect(reply.isDirty).toBe(true);
		reply.choose(false);
		expect([reply.check(), reply.toSend]).toEqual([true, { has_tie: false }]);
	});

	it('asks "Não" or "Sim" from somebody who never answered, and words only for "Sim"', () => {
		const reply = new TeamsReply({ has_tie: null, text: null });
		expect(reply.before).toBeNull();
		expect(reply.check()).toBe(false);
		expect(reply.error).toBe('Escolha "Não" ou "Sim".');
		reply.choose(true);
		expect(reply.check()).toBe(false);
		reply.choose(false);
		expect(reply.check()).toBe(true);
	});

	it('knows an answer from before there was a yes and a no', () => {
		expect(new TeamsReply({ has_tie: null, text: 'nenhuma' }).before?.text).toBe('nenhuma');
	});
});
