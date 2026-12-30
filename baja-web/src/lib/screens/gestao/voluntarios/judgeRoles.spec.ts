/** The roles that come with an activity, without a server: a long list in parts, and what the page says. */
import { describe, expect, it } from 'vitest';
import { AT_ONCE, inParts, needLine, outcomeLine, type JudgeRolesDone } from './judgeRoles.ts';

const page = { published_at: null, may_choose: true, activities: [], give: [], take: [] };
const people = (count: number) => Array.from({ length: count }, (_, n) => ({ name: `Pessoa ${n}` }));

describe('a long list goes in parts', () => {
	it('sends everybody once, in order', async () => {
		const sent: string[][] = [];
		const outcome = await inParts(people(45), async (part) => {
			sent.push(part.map(({ name }) => name));
			return { ...page, done: part.length, refused: [] };
		}, () => undefined);
		expect(sent.map((part) => part.length)).toEqual([AT_ONCE, AT_ONCE, 5]);
		expect(sent.flat()).toEqual(people(45).map(({ name }) => name));
		expect(outcome.done).toBe(45);
	});

	it('says who was refused, also in the second part', async () => {
		// The server counts from the start of what it was sent, and not of the whole list.
		const answers: JudgeRolesDone[] = [{ ...page, done: 20, refused: [] }, { ...page, done: 1, refused: [{ index: 1, reason: 'Sem conta.' }] }];
		const outcome = await inParts(people(22), async () => answers.shift()!, () => undefined);
		expect(outcome.refused).toEqual([{ name: 'Pessoa 21', reason: 'Sem conta.' }]);
		expect(outcomeLine(outcome, 'give')).toBe('21 acessos dados. Pessoa 21: Sem conta.');
	});

	it('when one part fails, the page still knows what the ones before did', async () => {
		let parts = 0;
		let known = 0;
		const sending = inParts(people(30), async (part) => {
			if (++parts === 2) throw new Error('no connection');
			return { ...page, done: part.length, refused: [] };
		}, () => known++);
		await expect(sending).rejects.toThrow('no connection');
		expect(known).toBe(1);
	});
});

describe('what it says', () => {
	it('one, many and none', () => {
		const said = (done: number, what: 'give' | 'take') => outcomeLine({ done, refused: [], now: null }, what);
		expect([said(1, 'give'), said(2, 'take'), said(0, 'give')]).toEqual(['1 acesso dado.', '2 acessos tirados.', 'Nenhum acesso dado.']);
	});

	it('what an activity needs, and when the role would fit nowhere', () => {
		const activity = { id: 1, name: 'Suspensão', role: 'judge', place: 'Suspensão e tração', roles: [{ code: 'judge', name: 'Juiz' }] };
		expect(needLine(activity)).toBe('Juiz em Suspensão e tração');
		expect(needLine({ ...activity, place: null })).toMatch(/^Juiz, mas não há onde dar/);
		expect(needLine({ ...activity, role: null, place: null })).toBe('Não precisa de acesso');
	});
});
