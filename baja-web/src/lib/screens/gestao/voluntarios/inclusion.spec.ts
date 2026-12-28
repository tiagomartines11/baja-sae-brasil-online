import { describe, expect, it } from 'vitest';
import { foundText, inclusionPost } from './inclusion.ts';

/**
 * Duda never signed up, and HR gives Duda a place. No browser and no server
 * here: `answers` is what the server would say, and `sent` what the page sent.
 */
function withAnswers(...answers: unknown[]) {
	const sent: { path: string; body: Record<string, unknown> }[] = [];
	const post = inclusionPost(
		async <Answer>(path: string, body: Record<string, unknown>) => {
			sent.push({ path, body });
			return answers.shift() as Answer;
		},
		() => ({ by: 'email', typed: 'duda@exemplo.invalid' })
	);
	return { sent, post };
}
const change = { kind: 'include', who: { record: 5 }, teams: null, to: { kind: 'default', day: '2099-03-18' } };

describe('what is sent', () => {
	it('the message goes to the only person there is, who has no number yet', async () => {
		const { sent, post } = withAnswers({ people: [{ person: 31, told: true }] });
		const answer = await post<unknown>('change', { change, rehearsal: false, mark: 'm', tell: true, reason: 'Faltou alguém', confirmed: true, messages: { 0: 'Procure a Bia.' }, worked_until: {}, without_telling: [] });
		expect(sent).toEqual([{ path: 'include', body: { who: { record: 5 }, teams: null, to: change.to, rehearsal: false, mark: 'm', tell: true, reason: 'Faltou alguém', confirmed: true, message: 'Procure a Bia.' } }]);
		// Saved, Duda is number 31. The window still says 0, and has to see that Duda was told.
		expect(answer).toEqual({ people: [{ person: 0, told: true }] });
	});
});

describe('the connection fell while saving. Was Duda included?', () => {
	it('nobody is found: no', async () => {
		const { post } = withAnswers({ people: [] });
		expect(await post('was-saved', { since: 'x', people: [0] })).toMatchObject({ saved: false });
	});
	it('found, and still without a place: no', async () => {
		const { post, sent } = withAnswers({ people: [{ state: 'can_include', person: null }] });
		expect(await post('was-saved', { since: 'x', people: [0] })).toMatchObject({ saved: false });
		expect(sent).toHaveLength(1);
	});
	it('with a place: asks whether it was this change, with the number Duda has now', async () => {
		const { post, sent } = withAnswers({ people: [{ state: 'has_place', person: 31 }] }, { saved: true, told_people: [31], board: { id: 1 } });
		expect(await post('was-saved', { since: 'x', people: [0] })).toEqual({ saved: true, told_people: [0], board: { id: 1 } });
		expect(sent[1]).toEqual({ path: 'was-saved', body: { since: 'x', people: [31] } });
	});
	it('a family with one e-mail: asks about each one who has a place', async () => {
		const { post, sent } = withAnswers({ people: [{ state: 'has_place', person: 30 }, { state: 'has_place', person: 31 }] }, { saved: false, told_people: [], board: null }, { saved: true, told_people: [], board: { id: 1 } });
		expect(await post('was-saved', { since: 'x', people: [0] })).toMatchObject({ saved: true });
		expect(sent.slice(1).map(({ body }) => body.people)).toEqual([[30], [31]]);
	});
});

it('says what to do with each person the search found', () => {
	expect(foundText({ state: 'cannot', why: 'Está suspensa.', must_complete: false })).toBe('Está suspensa.');
	expect(foundText({ state: 'signed_up', why: null, must_complete: false })).toContain('lista de espera');
});
