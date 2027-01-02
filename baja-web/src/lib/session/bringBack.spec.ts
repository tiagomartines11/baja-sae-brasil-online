/*
 * Tests for "Lembrar-me" under a page that is already open (session.svelte.ts).
 *
 * THE SITUATION. Ana ticked "Lembrar-me", opened a form and went to another
 * tab for two hours. The forum ended her session meanwhile. It can open a new
 * one without her password, from a key that it left in her browser. So the
 * page must ask the forum first, and say "Sua sessão terminou" only if that
 * does not work.
 *
 * THE DANGER. The forum changes the key each time it is used. Somebody who
 * shows the old key again is logged out for good. Two tabs that ask at the
 * same moment would do exactly that.
 *
 * The forum and our server are replaced by the small `world` below, which
 * treats the key as the real forum does. Two tabs are two Session objects.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { SessionAnswer } from '#lib/api/appClient.ts';
import { BRING_BACK_WAIT_MS, Session } from './session.svelte';

const FORUM = 'https://forum.example.test/app.php/baja/keepalive';

/** The browser's cookies, the forum and our server, all in one. */
const world = {
	/** Whose session the forum has now, or null when it ended. */
	loggedIn: null as string | null,
	/** Each new session has another number, and so another token for saving. */
	sessionNumber: 0,
	/** Whose key it is, the key the browser has, and the one the forum accepts. */
	keyOwner: 'ana',
	browserKey: '',
	forumKey: '',
	forumVisits: 0,
	/** What the forum waits for before it answers. */
	forumIsReady: async (): Promise<unknown> => undefined,
	/** Everything our server saved, and in whose name. */
	saved: [] as string[]
};

function logIn(name: string, { rememberMe }: { rememberMe: boolean }) {
	world.loggedIn = name;
	world.sessionNumber++;
	world.keyOwner = name;
	world.browserKey = world.forumKey = rememberMe ? `fake key ${world.sessionNumber}` : '';
}

/** An hour without news: the forum forgets the session. The key stays. */
function endSession() {
	world.loggedIn = null;
}

const token = () => `token of session ${world.sessionNumber}`;

function sessionAnswer(): SessionAnswer {
	const login = {
		action: '',
		csrf_token: 'f'.repeat(64),
		register_url: '',
		forgot_password_url: '',
		forum_login_url: '',
		resume_url: null,
		background_resume_url: world.loggedIn === null && world.browserKey !== '' ? FORUM : null
	};
	if (world.loggedIn === null) return { logged_in: false, user: null, permissions: [], csrf_token: null, login, logout_url: null, keep_alive_url: null };
	const user = { username: world.loggedIn, code: '1', has_account: true, has_roles: true, leads_activity: false };
	return { logged_in: true, user, permissions: [], csrf_token: token(), login, logout_url: '', keep_alive_url: null };
}

/** What phpBB does with a visit: a good key gives a new session and a new key, and any other gives nobody. */
async function visitTheForum(): Promise<Response> {
	world.forumVisits++;
	const shown = world.browserKey; // the browser sends its cookies when the request leaves
	await world.forumIsReady();
	await nextMoment();
	if (shown !== '' && shown === world.forumKey) logIn(world.keyOwner, { rememberMe: true });
	else [world.loggedIn, world.browserKey] = [null, ''];
	return new Response(null, { status: 204 });
}

function askOurServer(init: RequestInit): Response {
	const answer = (status: number, body: unknown) => new Response(JSON.stringify(body), { status });
	if (init.method !== 'POST') return answer(200, sessionAnswer());
	if (world.loggedIn === null) return answer(401, { error: 'Entre de novo.', code: 'not_logged_in' });
	if ((init.headers as Record<string, string>)['X-CSRF-Token'] !== token()) return answer(403, { error: 'Sessão mudou.', code: 'csrf' });
	world.saved.push(`${world.loggedIn}: ${init.body as string}`);
	return answer(200, { saved: true });
}

/** For world.forumIsReady: the request fails, as with the forum down. */
const noConnection = () => Promise.reject(new TypeError('no connection'));

/** Lets everything that is not waiting for a clock happen. */
const nextMoment = () => new Promise((done) => setImmediate(done));
async function settle() {
	for (let i = 0; i < 30; i++) await nextMoment();
}

beforeEach(() => {
	Object.assign(world, { loggedIn: null, sessionNumber: 0, keyOwner: 'ana', browserKey: '', forumKey: '', forumVisits: 0, forumIsReady: async () => {}, saved: [] });
	vi.stubGlobal('fetch', async (address: string, init: RequestInit = {}) => {
		await nextMoment();
		return address === FORUM ? visitTheForum() : askOurServer(init);
	});
	// Only the clock of setTimeout stands still, until a test moves it.
	vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
});
afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
});

/** A tab Ana opened. `dialogs` gets a line each time the dialog opens. */
async function openTab() {
	const session = new Session();
	const dialogs: string[] = [];
	let isOpen = false;
	Object.defineProperty(session, 'isDialogOpen', {
		get: () => isOpen,
		set: (open: boolean) => {
			if (open && !isOpen) dialogs.push(session.problem?.kind ?? '');
			isOpen = open;
		}
	});
	await session.ask();
	return { session, dialogs };
}

describe('the session ended, with "Lembrar-me"', () => {
	it('comes back in silence, and what was typed is saved', async () => {
		logIn('ana', { rememberMe: true });
		const { session, dialogs } = await openTab();
		endSession();

		// She comes back to the tab, which asks who is logged in.
		await session.ask();
		expect([session.status, session.user?.username]).toEqual(['loggedIn', 'ana']);
		await session.send('POST', '/notas', { nota: 10 });

		expect(world.saved).toEqual(['ana: {"nota":10}']);
		expect(dialogs).toEqual([]);
	});

	it('also when saving is the first thing that notices', async () => {
		logIn('ana', { rememberMe: true });
		const { session, dialogs } = await openTab();
		endSession();
		await session.send('POST', '/notas', { nota: 10 });
		expect(world.saved).toEqual(['ana: {"nota":10}']);
		expect(dialogs).toEqual([]);
	});

	it('a save pressed in the middle waits for the forum, and is sent once', async () => {
		logIn('ana', { rememberMe: true });
		const { session, dialogs } = await openTab();
		endSession();
		let forumAnswers: (value?: unknown) => void = () => {};
		const answering = new Promise((ready) => (forumAnswers = ready));
		world.forumIsReady = () => answering;
		const asking = session.ask();
		await settle();
		expect(world.forumVisits).toBe(1);

		const saving = session.send('POST', '/notas', { nota: 10 });
		await settle();
		// The page shows nothing meanwhile: still Ana's, and without a problem.
		expect([session.status, session.problem, world.saved]).toEqual(['loggedIn', null, []]);

		forumAnswers();
		await Promise.all([asking, saving]);
		expect(world.saved).toEqual(['ana: {"nota":10}']);
		expect(dialogs).toEqual([]);
	});

	it('two things saved at once are both saved', async () => {
		// Both are refused, and both ask. The older question must wait for the
		// newer one, which is bringing the session back, and not give up.
		logIn('ana', { rememberMe: true });
		const { session } = await openTab();
		endSession();
		await Promise.all([session.send('POST', '/notas', { nota: 1 }), session.send('POST', '/notas', { nota: 2 })]);
		expect(world.saved.toSorted()).toEqual(['ana: {"nota":1}', 'ana: {"nota":2}']);
		expect(world.forumVisits).toBe(1);
	});
});

describe('two tabs at once', () => {
	// With navigator.locks, and as in an old browser, which has only localStorage.
	for (const browser of ['new', 'old']) {
		it(`only one shows the key to the forum, in a browser that is ${browser}`, async () => {
			if (browser === 'old') {
				const stored = new Map<string, string>();
				vi.stubGlobal('navigator', {});
				vi.stubGlobal('localStorage', {
					getItem: (key: string) => stored.get(key) ?? null,
					setItem: (key: string, value: string) => stored.set(key, value),
					removeItem: (key: string) => stored.delete(key)
				});
			}
			logIn('ana', { rememberMe: true });
			const [one, other] = [await openTab(), await openTab()];
			endSession();

			const asking = Promise.all([one.session.ask(), other.session.ask()]);
			// In an old browser the tabs look again every tenth of a second.
			for (let i = 0; i < 10; i++) {
				await settle();
				await vi.advanceTimersByTimeAsync(100);
			}
			await asking;

			expect(world.forumVisits).toBe(1);
			expect(world.browserKey, '"Lembrar-me" goes on for the next time').not.toBe('');
			expect([...one.dialogs, ...other.dialogs]).toEqual([]);
			await one.session.send('POST', '/notas', { nota: 1 });
			await other.session.send('POST', '/notas', { nota: 2 });
			expect(world.saved).toEqual(['ana: {"nota":1}', 'ana: {"nota":2}']);
		});
	}
});

describe('the dialog opens when it does not work', () => {
	it('without "Lembrar-me": at once, and the forum is not even asked', async () => {
		logIn('ana', { rememberMe: false });
		const { session, dialogs } = await openTab();
		endSession();
		await session.ask();
		expect(session.problem).toEqual({ kind: 'ended', owner: 'ana' });
		expect(dialogs).toEqual(['ended']);
		expect(world.forumVisits).toBe(0);
	});

	it('the forum does not answer: after the time limit, and not before', async () => {
		logIn('ana', { rememberMe: true });
		const { session, dialogs } = await openTab();
		endSession();
		let forumAnswers: (value?: unknown) => void = () => {};
		const answering = new Promise((ready) => (forumAnswers = ready));
		world.forumIsReady = () => answering;
		const asking = session.ask();
		await settle();
		await vi.advanceTimersByTimeAsync(BRING_BACK_WAIT_MS - 1);
		expect(dialogs).toEqual([]);
		await vi.advanceTimersByTimeAsync(1);
		await asking;
		expect(dialogs).toEqual(['ended']);

		// The request was not cancelled: the answer has the new key in it. When
		// it comes after all, the dialog closes by itself.
		forumAnswers();
		await settle();
		expect([session.problem, session.isDialogOpen]).toEqual([null, false]);
		expect(world.browserKey).not.toBe('');
	});

	it('there is no way to reach the forum: at once', async () => {
		logIn('ana', { rememberMe: true });
		const { session, dialogs } = await openTab();
		endSession();
		world.forumIsReady = noConnection;
		await session.ask();
		expect(dialogs).toEqual(['ended']);
		expect(session.isDialogOpen).toBe(true);
	});

	it('the forum no longer accepts the key, as after a new password', async () => {
		logIn('ana', { rememberMe: true });
		const { session, dialogs } = await openTab();
		endSession();
		world.forumKey = 'another fake key';
		await session.ask();
		expect(dialogs).toEqual(['ended']);
		await expect(session.send('POST', '/notas', { nota: 10 })).rejects.toThrow('Nada foi salvo');
		expect(world.saved).toEqual([]);
	});

	it('one try for each ending', async () => {
		logIn('ana', { rememberMe: true });
		const { session } = await openTab();
		endSession();
		world.forumIsReady = noConnection;
		await session.ask();
		await session.ask();
		expect(world.forumVisits, 'the page goes on asking, but not the forum').toBe(1);

		// She logs in again, and hours later that session ends too.
		world.forumIsReady = async () => {};
		logIn('ana', { rememberMe: true });
		await session.ask();
		endSession();
		await session.ask();
		expect(world.forumVisits).toBe(2);
		expect(session.problem).toBeNull();
	});
});

it("somebody else's session comes back: the page says who, and saves nothing", async () => {
	// Ana's page was open when Bia logged in on the forum, with "Lembrar-me".
	// The page did not notice. Then Bia's session ended: the key is hers.
	logIn('ana', { rememberMe: false });
	const { session, dialogs } = await openTab();
	logIn('bia', { rememberMe: true });
	endSession();
	await expect(session.send('POST', '/notas', { nota: 10 })).rejects.toThrow('Nada foi salvo');
	expect(session.problem).toEqual({ kind: 'otherPerson', owner: 'ana', now: 'bia' });
	expect(dialogs, 'never "Sua sessão terminou" in between').toEqual(['otherPerson']);
	expect(session.user?.username, 'the page is still hers').toBe('ana');
	expect(world.saved).toEqual([]);
});
