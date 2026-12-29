/*
 * Tests for outbox.svelte.ts: marks kept on the phone until the server has them.
 *
 * The browser's storage is a Map, the clock is stopped and moved by the test,
 * and the session is a small object that answers what the test prepared. So
 * "ten seconds without signal" takes no time here.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { Outbox } from './outbox.svelte.ts';
import type { Mark, MarkResult } from './pendingMarks.ts';

const at = (person: number, day = '2027-03-17') => ({ round: 12, day, person, activity: 5 });
const press = (person: number, mark: Mark | null, onServer: Mark | null = null) => [{ place: at(person), mark, onServer }];
type Sent = { round: number; day: string; marks: { person: number; activity: number; mark: Mark | null; seen: Mark | null }[] };

let stored: Map<string, string>;
let sent: Sent[];
/** What the server does with each request. A test changes it. */
let server: (body: Sent) => Promise<{ results: MarkResult[] }>;
const saves = async ({ marks }: Sent) => ({ results: marks.map(({ person, activity, mark }): MarkResult => ({ person, activity, result: 'saved', mark, by: 'leo', is_mine: true, at: '2027-03-17T09:00:00-03:00', reason: null })) });
const noSignal = async () => { throw new ApiError('Sem conexão.', 0, null); };

/** A page opened by the person with this code. */
function open(code: string | null) {
	const session = {
		user: code === null ? null : { username: 'x', code, has_account: true, has_roles: true, leads_activity: true },
		problem: null, status: 'loggedIn' as const,
		send: async (_method: string, _path: string, body: Record<string, unknown>) => {
			sent.push(structuredClone(body) as Sent);
			return server(body as Sent);
		}
	};
	const outbox = new Outbox(session as never);
	outbox.belongTo(code);
	return { outbox, session };
}
const pass = (ms: number) => vi.advanceTimersByTimeAsync(ms);

beforeEach(() => {
	vi.useFakeTimers();
	[stored, sent, server] = [new Map(), [], saves];
	vi.stubGlobal('localStorage', { getItem: (key: string) => stored.get(key) ?? null, setItem: (key: string, value: string) => stored.set(key, value), removeItem: (key: string) => stored.delete(key) });
});
afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
});

describe('with a good signal', () => {
	it('several presses go in one request, and then nothing is left on the phone', async () => {
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		outbox.press(press(2, 'absent'));
		expect([outbox.status, stored.size]).toEqual(['waiting', 1]);
		await pass(1000);
		expect(sent.map(({ marks }) => marks.map(({ person, mark }) => [person, mark]))).toEqual([[[1, 'came'], [2, 'absent']]]);
		expect([outbox.status, outbox.list, stored.size]).toEqual(['saved', [], 0]);
		expect(outbox.savedAt).not.toBeNull();
	});
});

describe('without a signal', () => {
	it('keeps them, says so, and sends them by itself when it comes back', async () => {
		server = noSignal;
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		await pass(1000);
		expect([outbox.status, outbox.unsent.length]).toEqual(['offline', 1]);
		await pass(120_000);
		expect(sent.length).toBeGreaterThan(3);
		expect(sent.length).toBeLessThan(10); // It does not spend the battery on it.

		server = saves;
		await pass(60_000);
		expect([outbox.status, outbox.list]).toEqual(['saved', []]);
	});

	it('survives closing the page', async () => {
		server = noSignal;
		open('7').outbox.press(press(1, 'came'));
		await pass(1000);
		server = saves;
		const { outbox } = open('7');
		expect(outbox.unsent).toHaveLength(1);
		await pass(100);
		expect(outbox.list).toEqual([]);
	});

	it('the answer was lost, and they changed their mind: the new mark arrives and nobody is asked', async () => {
		let onServer: Mark | null = null;
		// Like the real one: it writes, compares "seen", and the first answer never comes back.
		server = async ({ marks: [one] }) => {
			const result = one.mark === onServer || one.seen === onServer ? 'saved' : 'other';
			if (result === 'saved') onServer = one.mark;
			if (sent.length === 1) throw new ApiError('Sem conexão.', 0, null);
			return { results: [{ person: 1, activity: 5, result, mark: onServer, by: 'leo', is_mine: true, at: null, reason: null }] };
		};
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		await pass(1000);
		outbox.press(press(1, 'absent'));
		await pass(2000);
		expect([onServer, outbox.list, outbox.toChoose]).toEqual(['absent', [], []]);
	});
});

describe('whose they are', () => {
	it('somebody else on the same phone neither sees nor sends them', async () => {
		server = noSignal;
		open('7').outbox.press(press(1, 'came'));
		await pass(1000);
		[sent, server] = [[], saves];

		const other = open('8').outbox;
		await pass(200_000);
		// The first page is still open in this test and keeps trying: what counts is what the second one has.
		expect(other.list).toEqual([]);
		other.press(press(2, 'part'));
		await pass(1000);
		expect(sent.at(-1)?.marks.map(({ person }) => person)).toEqual([2]);
	});

	it('nothing is sent while the session is over, and everything is when they are back', async () => {
		const { outbox, session } = open('7');
		session.problem = { kind: 'ended', owner: 'x' } as never;
		outbox.press(press(1, 'came'));
		await pass(5000);
		expect([sent, outbox.unsent.length]).toEqual([[], 1]);
		session.problem = null;
		outbox.sendNow();
		await pass(100);
		expect(outbox.list).toEqual([]);
	});

	it('when they log out, the page forgets, and the phone does not', async () => {
		server = noSignal;
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		outbox.belongTo(null);
		expect([outbox.list, stored.size]).toEqual([[], 1]);
	});
});

describe('when the server has something to say', () => {
	const says = (result: MarkResult['result'], mark: Mark | null, reason: string | null = null) => async ({ marks }: Sent) =>
		({ results: marks.map(({ person, activity }): MarkResult => ({ person, activity, result, mark, by: 'rh', is_mine: false, at: null, reason })) });

	it('another mark: it waits for the person, and is not sent again meanwhile', async () => {
		server = says('other', 'absent');
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		await pass(200_000);
		expect([sent.length, outbox.toChoose.length, outbox.unsent.length]).toEqual([1, 1, 0]);
		expect(Object.values(outbox.held)).toMatchObject([{ kind: 'choose', theirs: { mark: 'absent', by: 'rh' } }]);
		expect([...stored.values()].join()).not.toContain('rh'); // No names on the phone.

		server = saves;
		outbox.choose(at(1), true);
		await pass(1000);
		expect(sent.at(-1)?.marks[0]).toMatchObject({ mark: 'came', seen: 'absent' });
		expect(outbox.list).toEqual([]);
	});

	it('they keep the other one: nothing is sent, and the page shows it', async () => {
		server = says('other', 'absent');
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		await pass(1000);
		outbox.choose(at(1), false);
		await pass(1000);
		expect([sent.length, outbox.list, Object.values(outbox.answers)[0].mark]).toEqual([1, [], 'absent']);
	});

	it('refused: it stays until they read why', async () => {
		server = says('refused', null, 'Avise o RH.');
		const { outbox } = open('7');
		outbox.press(press(1, 'came'));
		await pass(200_000);
		expect([sent.length, outbox.refused.map(({ reason }) => reason)]).toEqual([1, ['Avise o RH.']]);
		outbox.discard(outbox.refused);
		expect([outbox.list, stored.size]).toEqual([[], 0]);
	});

	it('the whole request is refused, because the two days are over', async () => {
		server = async () => { throw new ApiError('O prazo terminou.', 409, 'not_possible_now'); };
		const { outbox } = open('7');
		outbox.press([...press(1, 'came'), ...press(2, 'came')]);
		await pass(200_000);
		expect([sent.length, outbox.refused.map(({ reason }) => reason)]).toEqual([1, ['O prazo terminou.', 'O prazo terminou.']]);
	});
});

it('a browser that keeps nothing: the marks are still sent, and the page knows', async () => {
	vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => { throw new Error('full'); }, removeItem: () => {} });
	server = noSignal;
	const { outbox } = open('7');
	outbox.press(press(1, 'came'));
	outbox.press(press(2, 'came'));
	expect([outbox.isKept, outbox.list.length]).toEqual([false, 2]);
	server = saves;
	await pass(10_000);
	expect(outbox.list).toEqual([]);
});
