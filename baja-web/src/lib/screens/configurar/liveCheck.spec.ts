/*
 * The check that runs while somebody types in an editor of configs
 * (liveCheck.svelte.ts). It asks the server half a second after the last
 * letter. Here the server is a function that answers when the test says so,
 * and the clock is the test's own.
 */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConfigAnswer } from './configApi.ts';
import { LiveCheck, type Question } from './liveCheck.svelte.ts';

const question = (text: string): Question => ({ text, provas: [], asked: {} });
const ANSWER: ConfigAnswer = { result: 'checked', problems: [], changes: null, preview: null, conflict: null, page: null, recalculated: false };

/** A server that keeps each question until it is told to answer. */
function server() {
	const asked: string[] = [];
	const waiting: { answer: () => void; fail: () => void }[] = [];
	const seen: string[] = [];
	const live = new LiveCheck(
		({ text }) => {
			asked.push(text);
			return new Promise((resolve, reject) => waiting.push({ answer: () => resolve(ANSWER), fail: () => reject(new Error('no connection')) }));
		},
		(_problems, { text }) => seen.push(text),
		null,
		question('start')
	);
	return { live, asked, seen, answer: () => (waiting.shift()!.answer(), vi.advanceTimersByTimeAsync(0)), fail: () => (waiting.shift()!.fail(), vi.advanceTimersByTimeAsync(0)) };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

it('asks once, when the typing stops', async () => {
	const { live, asked } = server();
	for (const text of ['a', 'ab', 'abc']) {
		live.want(question(text), false);
		await vi.advanceTimersByTimeAsync(200);
	}
	expect(asked).toEqual([]);
	await vi.advanceTimersByTimeAsync(400);
	expect(asked).toEqual(['abc']);
});

it('asks one thing at a time, and then only the newest', async () => {
	const { live, asked, seen, answer } = server();
	live.want(question('a'), false, 0);
	await vi.advanceTimersByTimeAsync(0);
	for (const text of ['b', 'c']) {
		live.want(question(text), false);
		await vi.advanceTimersByTimeAsync(600);
	}
	expect(asked).toEqual(['a']);
	await answer();
	expect(asked).toEqual(['a', 'c']);
	await answer();
	expect(seen).toEqual(['a', 'c']);
});

it('back at a text it knows: asks again only when the screen shows something else', async () => {
	const { live, asked } = server();
	live.want(question('start'), true);
	await vi.advanceTimersByTimeAsync(1000);
	expect(asked).toEqual([]);
	// "Conferir e salvar" put the problems of another text on the screen meanwhile.
	live.want(question('start'), false);
	await vi.advanceTimersByTimeAsync(1000);
	expect(asked).toEqual(['start']);
});

it('without a connection it says so, and tries again by itself', async () => {
	const { live, asked, fail, answer } = server();
	live.want(question('a'), false, 0);
	await vi.advanceTimersByTimeAsync(0);
	await fail();
	expect(live.hasFailed).toBe(true);
	await vi.advanceTimersByTimeAsync(20_000);
	expect(asked).toEqual(['a', 'a']);
	await answer();
	expect(live.hasFailed).toBe(false);
});

it('before a code is changed it asks at once, and says whether the answer is about this text', async () => {
	const { live, answer, fail } = server();
	const first = live.now(question('a'));
	await answer();
	expect(await first).toBe(true);
	const second = live.now(question('b'));
	await fail();
	expect(await second).toBe(false);
	live.stop();
});

it('for a resultado, other provas are another question, with the same text', async () => {
	const { live, asked, answer } = server();
	live.want({ ...question('start'), provas: ['AVF'] }, true, 0);
	await vi.advanceTimersByTimeAsync(0);
	expect(asked).toEqual(['start']);
	await answer();
	expect(live.about?.provas).toEqual(['AVF']);
	live.stop();
});
