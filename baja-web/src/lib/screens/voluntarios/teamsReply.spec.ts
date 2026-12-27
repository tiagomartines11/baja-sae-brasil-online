/*
 * Tests for teamsReply.svelte.ts: what somebody says about teams when they
 * sign up. HR uses it so that nobody judges a team they are connected to, so
 * "still the same" must never be assumed.
 */
import { describe, expect, it } from 'vitest';
import { TeamsReply } from './teamsReply.svelte.ts';

describe('TeamsReply', () => {
	it('has to be answered: the page never assumes that nothing changed', () => {
		const reply = new TeamsReply('Fui da Equipe Inventada.');
		expect(reply.check()).toBe(false);
		expect(reply.error).toBe('Diga se continua igual.');
		reply.answer(true);
		expect([reply.check(), reply.toSend, reply.isDirty]).toEqual([true, null, false]);
	});

	it('starts the new answer from the old one', () => {
		const reply = new TeamsReply('Fui da Equipe Inventada.');
		reply.answer(false);
		reply.text += ' Agora oriento a equipe. ';
		expect(reply.check()).toBe(true);
		expect(reply.toSend).toBe('Fui da Equipe Inventada. Agora oriento a equipe.');
		expect(reply.isDirty).toBe(true);
	});

	it('asks for words from somebody who never answered', () => {
		const reply = new TeamsReply(null);
		expect(reply.check()).toBe(false);
		expect(reply.error).toContain('nenhuma');
		reply.text = 'Nenhuma';
		expect([reply.check(), reply.toSend]).toEqual([true, 'Nenhuma']);
	});
});
