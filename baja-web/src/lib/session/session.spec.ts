/*
 * Tests for session.svelte.ts: what happens to an open page when the session
 * behind it ends or changes hands.
 *
 * The situation: a judge fills in a long form. Meanwhile the forum ends their
 * session, or a colleague logs in on the same computer. What was typed must
 * not be lost, and above all it must not be saved in the colleague's name.
 *
 * The server is replaced by a list of prepared answers (`answers`), used in
 * order, and every call the app makes is written down (`calls`).
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { SessionAnswer } from '#lib/api/appClient.ts';
import { OTHER_PERSON, Session } from './session.svelte';

const LOGIN = {
	action: 'https://forum.example.test/app.php/baja/login',
	csrf_token: 'f'.repeat(64),
	register_url: '',
	forgot_password_url: '',
	forum_login_url: '',
	resume_url: null,
	background_resume_url: null
};

/** The answer of /session for a person, with a token that belongs to one login only. */
function loggedIn(username: string, token = `token of ${username}`): SessionAnswer {
	return {
		logged_in: true,
		user: { username, code: `code of ${username}`, has_account: true, has_roles: true, leads_activity: false },
		permissions: [],
		csrf_token: token,
		login: LOGIN,
		logout_url: 'https://forum.example.test/logout',
		keep_alive_url: null
	};
}
const LOGGED_OUT: SessionAnswer = {
	logged_in: false,
	user: null,
	permissions: [],
	csrf_token: null,
	login: LOGIN,
	logout_url: null,
	keep_alive_url: null
};

let answers: { status: number; body: unknown }[] = [];
let calls: { address: string; method: string; token?: string; body?: string }[] = [];
const ok = (body: unknown) => ({ status: 200, body });
const refused = (status: number, code: string) => ({ status, body: { success: false, error: 'Recusado.', code } });

beforeEach(() => {
	answers = [];
	calls = [];
	vi.stubGlobal('fetch', async (address: string, init: RequestInit = {}) => {
		calls.push({
			address,
			method: init.method ?? 'GET',
			token: (init.headers as Record<string, string>)?.['X-CSRF-Token'],
			body: init.body as string | undefined
		});
		const answer = answers.shift();
		if (!answer) throw new TypeError('no connection');
		return new Response(JSON.stringify(answer.body), { status: answer.status });
	});
});
afterEach(() => vi.unstubAllGlobals());

/** A page Ana opened, with everything in order. */
async function pageOfAna() {
	const session = new Session();
	answers = [ok(loggedIn('ana'))];
	await session.ask();
	calls = [];
	return session;
}

describe('an open page', () => {
	it('starts by asking who is logged in', async () => {
		const session = await pageOfAna();
		expect(session.status).toBe('loggedIn');
		expect(session.user?.username).toBe('ana');
		expect(session.problem).toBeNull();
	});

	it('says the server is unavailable when the first question fails', async () => {
		const session = new Session();
		await session.ask();
		expect(session.status).toBe('unavailable');
	});

	it('stays as it is when a later question fails', async () => {
		// The Wi-Fi of a venue drops all the time. That is not a logout.
		const session = await pageOfAna();
		await session.ask();
		expect(session.status).toBe('loggedIn');
		expect(session.problem).toBeNull();
	});

	it('ignores an old answer that arrives after a newer one', async () => {
		const session = await pageOfAna();
		let answerTheFirst: (response: Response) => void = () => {};
		const fast = globalThis.fetch;
		vi.stubGlobal('fetch', () => new Promise((resolve) => (answerTheFirst = resolve)));
		const first = session.ask();
		vi.stubGlobal('fetch', fast);
		answers = [ok(loggedIn('ana', 'new token'))];
		await session.ask();
		answerTheFirst(new Response(JSON.stringify(LOGGED_OUT)));
		await first;
		expect(session.problem).toBeNull();
	});
});

describe('when the session ends', () => {
	it('shows the dialog, and closes it when the same person is back', async () => {
		const session = await pageOfAna();
		answers = [ok(LOGGED_OUT), ok(loggedIn('ana', 'token of the new login'))];
		await session.ask();
		expect(session.problem).toEqual({ kind: 'ended', owner: 'ana' });
		expect(session.isDialogOpen).toBe(true);
		// The screens decide what to show from these two. If they changed, the
		// page would redraw itself as a visitor's, and the form would be gone.
		expect([session.status, session.user?.username]).toEqual(['loggedIn', 'ana']);

		await session.ask();
		expect(session.problem).toBeNull();
		expect(session.isDialogOpen).toBe(false);
	});

	it('does not insist after the person closed the dialog', async () => {
		const session = await pageOfAna();
		answers = [ok(LOGGED_OUT), ok(LOGGED_OUT)];
		await session.ask();
		session.isDialogOpen = false;
		await session.ask();
		expect(session.isDialogOpen).toBe(false);
	});

	it('sends nothing, and opens the dialog again when they try to save', async () => {
		const session = await pageOfAna();
		answers = [ok(LOGGED_OUT)];
		await session.ask();
		session.isDialogOpen = false;
		calls = [];
		await expect(session.send('POST', '/notas', { nota: 10 })).rejects.toThrow('Nada foi salvo');
		expect(calls).toEqual([]);
		expect(session.isDialogOpen).toBe(true);
	});

	it('is noticed when saving is refused, too', async () => {
		const session = await pageOfAna();
		answers = [refused(401, 'not_logged_in'), ok(LOGGED_OUT)];
		await expect(session.send('POST', '/notas', { nota: 10 })).rejects.toThrow('Nada foi salvo');
		expect(session.problem?.kind).toBe('ended');
		expect(calls.map((call) => call.method)).toEqual(['POST', 'GET']);
	});

	it('is noticed when loading is refused', async () => {
		const session = await pageOfAna();
		answers = [refused(401, 'not_logged_in'), ok(LOGGED_OUT)];
		await expect(session.get('/home')).rejects.toThrow('Recusado.');
		expect(session.problem?.kind).toBe('ended');
	});
});

describe('when Ana logged in again in another window', () => {
	it('takes the new token and repeats what was refused, once', async () => {
		// The token belongs to a login. The page still has the old one, so the
		// server refuses, before saving anything.
		const session = await pageOfAna();
		answers = [refused(403, 'csrf'), ok(loggedIn('ana', 'token of the new login')), ok({ saved: true })];
		await expect(session.send('POST', '/notas', { nota: 10 })).resolves.toEqual({ saved: true });
		expect(calls.map((call) => [call.method, call.token])).toEqual([
			['POST', 'token of ana'],
			['GET', undefined],
			['POST', 'token of the new login']
		]);
	});

	it('gives up after the second refusal instead of insisting', async () => {
		const session = await pageOfAna();
		answers = [refused(403, 'csrf'), ok(loggedIn('ana')), refused(403, 'csrf')];
		await expect(session.send('POST', '/notas', {})).rejects.toThrow('Recusado.');
		expect(calls).toHaveLength(3);
	});
});

describe("when somebody else logged in, on Ana's page", () => {
	it('says who, and sends nothing in their name', async () => {
		// Bia logged in in another tab. Ana's page does not know yet: it sends
		// with Ana's old token, which the server refuses.
		const session = await pageOfAna();
		answers = [refused(403, 'csrf'), ok(loggedIn('bia')), ok({ saved: true })];
		await expect(session.send('POST', '/notas', { nota: 10 })).rejects.toThrow('Nada foi salvo');
		expect(session.problem).toEqual({ kind: 'otherPerson', owner: 'ana', now: 'bia' });
		expect(calls.filter((call) => call.method === 'POST')).toHaveLength(1);
		expect(calls.some((call) => call.token === 'token of bia')).toBe(false);
	});

	it('goes on once Ana is back', async () => {
		const session = await pageOfAna();
		answers = [ok(loggedIn('bia')), ok(loggedIn('ana', 'newest')), ok({ saved: true })];
		await session.ask();
		await session.ask();
		await expect(session.send('POST', '/notas', {})).resolves.toEqual({ saved: true });
		expect(calls.at(-1)?.token).toBe('newest');
	});

	it("does not load Bia's data into Ana's page", async () => {
		// Ana's page knows about Bia, and the message was closed with "Agora
		// não". Opening another screen would show Bia's data, which may be
		// personal, under Ana's name. So the server is not even asked for it.
		const session = await pageOfAna();
		answers = [ok(loggedIn('bia')), ok(loggedIn('bia'))];
		await session.ask();
		session.isDialogOpen = false;
		await expect(session.get('/ficha')).rejects.toMatchObject({ code: OTHER_PERSON });
		expect(session.isDialogOpen).toBe(true);
		expect(calls.some((call) => call.address.endsWith('/ficha'))).toBe(false);
	});

	it("asks with Ana's token, and shows the message when the server refuses it", async () => {
		// Bia logged in on the forum. Ana's page has no way to know, so it is
		// the server that notices: the token is not of Bia's login.
		const session = await pageOfAna();
		answers = [refused(403, 'csrf'), ok(loggedIn('bia'))];
		await expect(session.get('/ficha')).rejects.toMatchObject({ code: OTHER_PERSON });
		expect(calls.find((call) => call.address.endsWith('/ficha'))?.token).toBe('token of ana');
		expect(session.isDialogOpen).toBe(true);
	});

	it('loads with the new token when it was Ana herself who logged in again', async () => {
		const session = await pageOfAna();
		answers = [refused(403, 'csrf'), ok(loggedIn('ana', 'newest')), ok({ name: 'Ana' })];
		await expect(session.get('/ficha')).resolves.toEqual({ name: 'Ana' });
		expect(calls.at(-1)?.token).toBe('newest');
		expect(session.problem).toBeNull();
	});

	it("throws Bia's data away when she is noticed while it is on its way", async () => {
		const session = await pageOfAna();
		answers = [ok({ name: 'Bia' })];
		const loading = session.get('/ficha');
		session.receive(loggedIn('bia'));
		await expect(loading).rejects.toMatchObject({ code: OTHER_PERSON });
	});

	it('loads once Ana is back, even if the page had not noticed yet', async () => {
		const session = await pageOfAna();
		answers = [ok(loggedIn('bia')), ok(loggedIn('ana')), ok({ name: 'Ana' })];
		await session.ask();
		await expect(session.get('/ficha')).resolves.toEqual({ name: 'Ana' });
		expect(session.problem).toBeNull();
	});
});

describe('other refusals', () => {
	it('are passed on at once, with what is wrong in each field', async () => {
		const session = await pageOfAna();
		answers = [
			{ status: 422, body: { success: false, error: 'Confira os campos.', code: 'invalid_fields', fields: { nota: 'Informe um número.' } } }
		];
		await expect(session.send('POST', '/notas', {})).rejects.toMatchObject({
			code: 'invalid_fields',
			fields: { nota: 'Informe um número.' }
		});
		expect(calls).toHaveLength(1);
	});
});
