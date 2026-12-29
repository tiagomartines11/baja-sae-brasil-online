/**
 * Who is using the app: the one object every page shares, `session`.
 *
 *   session.status    'loading' until the first answer, then 'loggedIn',
 *                     'loggedOut' or 'unavailable' (the server did not answer)
 *   session.user      name and whether they have roles, or null
 *   session.get()     loads a screen's data
 *   session.send()    saves something
 *   session.problem   not null when the session ended, or changed hands, under an
 *                     open page. SessionDialog.svelte shows it.
 *
 * THE RULE BEHIND `problem`: a page belongs to whoever it was opened for (the
 * owner). If that person's session ends, or somebody else logs in in another
 * tab, the page stays exactly as it is, with what was typed in it, and
 * send() refuses to save until the owner is back. get() refuses too while
 * somebody else is logged in: the server would answer with that person's data,
 * and the page would show it under the owner's name.
 */
import { site } from '#site';
import { untrack } from 'svelte';
import { callApp, type LoginFormInfo, type SavingMethod, type SessionAnswer } from '#lib/api/appClient.ts';
import { ApiError } from '#lib/api/client.ts';

export type SessionProblem =
	| { kind: 'ended'; owner: string }
	| { kind: 'otherPerson'; owner: string; now: string };

/** How often an open page asks again. The forum ends a session after an hour without news. */
const RECHECK_EVERY_MS = 5 * 60 * 1000;
/** Coming back to the tab asks again, but not on every quick switch. */
const RECHECK_ON_RETURN_AFTER_MS = 10 * 1000;
/** Logging out goes on to the forum even if our half does not answer. */
const LOGOUT_WAIT_MS = 5000;

/** The ApiError code of get() while somebody else is logged in. The server never sends it. */
export const OTHER_PERSON = 'other_person';

const CHANNEL_NAME = `${site.id}-sessao`;

export class Session {
	status = $state<'loading' | 'loggedIn' | 'loggedOut' | 'unavailable'>('loading');
	problem = $state.raw<SessionProblem | null>(null);
	/** Whether the dialog about the problem is open. Closing it does not solve the problem. */
	isDialogOpen = $state(false);
	isLoggingOut = $state(false);
	/** Asked before logging out; false stops it. Used by the score screens, which may hold saves not sent. */
	beforeLogOut: (() => Promise<boolean>) | null = null;

	#answer = $state.raw<SessionAnswer | null>(null);
	#owner: string | null = null;
	#resumeWasTried = false;
	#wasAsked = false;
	#lastAskedAt = 0;
	#newestRequest = 0;
	#channel: BroadcastChannel | null = null;

	get user() {
		return this.#answer?.user ?? null;
	}

	/** Whether they have this permission somewhere. Only to show a link or not: every page and every request checks for itself. */
	mayDo(permission: string): boolean {
		return this.#answer?.permissions.includes(permission) ?? false;
	}

	/** What the login form needs, or null until the server has answered. */
	get loginForm(): LoginFormInfo | null {
		return this.#answer?.login ?? null;
	}

	// ---- Asking who is logged in -------------------------------------------

	/**
	 * Called by the layout for every page opened.
	 *
	 * @param mayLeave the page is only opening and is of no use without a
	 *   login. If the person ticked "Lembrar-me", the browser then goes to the
	 *   forum, which brings the session back and returns here.
	 */
	async openPage(mayLeave: boolean): Promise<void> {
		// Chrome may load a page before the person asks for it. Such a page
		// must not go anywhere: wait until it is really shown.
		if ('prerendering' in document && document.prerendering) {
			await new Promise((shown) => document.addEventListener('prerenderingchange', shown, { once: true }));
		}
		const couldResumeNow = mayLeave && !this.#resumeWasTried && this.status === 'loggedOut' && this.#owner === null;
		if (!this.#wasAsked || couldResumeNow) await this.ask(mayLeave);
	}

	/** Asks the server who is logged in and updates everything from the answer. */
	async ask(mayLeave = false): Promise<void> {
		this.#wasAsked = true;
		this.#lastAskedAt = Date.now();
		if (mayLeave) this.#resumeWasTried = true;
		if (this.#owner === null) this.status = 'loading';

		const request = ++this.#newestRequest;
		let answer: SessionAnswer;
		try {
			answer = await callApp<SessionAnswer>(mayLeave ? '/session?resume=1' : '/session');
		} catch {
			// A page already in use goes on as it was: one failed question
			// does not mean the person was logged out.
			if (request === this.#newestRequest && this.#owner === null) this.status = 'unavailable';
			return;
		}
		// A slow, older answer must not undo a newer one.
		if (request !== this.#newestRequest) return;

		if (mayLeave && answer.login.resume_url !== null) {
			const here = location.origin + location.pathname + location.search;
			location.replace(`${answer.login.resume_url}?redirect=${encodeURIComponent(here)}`);
			return; // still 'loading': the page is about to go
		}
		this.receive(answer);
		if (answer.keep_alive_url !== null) this.#keepAlive(answer.keep_alive_url);
	}

	/** Applies an answer: the rule at the top of this file. */
	receive(answer: SessionAnswer): void {
		const now = answer.user?.username ?? null;
		this.#owner ??= now;
		if (now === this.#owner) {
			this.#answer = answer;
			this.status = answer.logged_in ? 'loggedIn' : 'loggedOut';
		}
		// Otherwise status and user go on describing the owner, so that no
		// screen changes its content because of a problem.

		const before = this.problem;
		if (now === this.#owner || this.#owner === null) this.problem = null;
		else if (now === null) this.problem = { kind: 'ended', owner: this.#owner };
		else this.problem = { kind: 'otherPerson', owner: this.#owner, now };

		// Open the dialog for news only: whoever closed it is not asked again
		// every five minutes.
		if (this.problem === null) this.isDialogOpen = false;
		else if (before?.kind !== this.problem.kind) this.isDialogOpen = true;
	}

	/** Tells the forum the person is still here. The answer cannot be read, and is not needed. */
	#keepAlive(address: string): void {
		fetch(address, { mode: 'no-cors', credentials: 'include', cache: 'no-store' }).catch(() => {});
	}

	// ---- Loading and saving ------------------------------------------------

	/**
	 * Loads something from /api/app, e.g. `session.get<HomeAnswer>('/home', signal)`.
	 * Throws an ApiError when it was not loaded, with the code OTHER_PERSON
	 * when somebody else is logged in now.
	 */
	async get<Answer>(path: string, signal?: AbortSignal): Promise<Answer> {
		// untrack: screens call this inside $effect. Without it, a problem
		// that appears later would make them load again, and lose what was typed.
		if (untrack(() => this.problem) !== null) await this.ask(); // perhaps solved meanwhile
		this.#refuseForOtherPerson();
		// The token tells the server which login this page belongs to. If
		// somebody logged in on the forum meanwhile, which this page cannot
		// notice by itself, the server refuses instead of sending their data.
		const attempt = () => callApp<Answer>(path, { token: untrack(() => this.#answer?.csrf_token) ?? undefined, signal });
		let answer: Answer;
		try {
			answer = await attempt();
		} catch (error) {
			const isOldToken = isCode(error, 'csrf');
			if (this.#owner === null || (!isOldToken && !isCode(error, 'not_logged_in'))) throw error;
			await this.ask();
			this.#refuseForOtherPerson();
			// The same person logged in again: once more, with the new token.
			if (!isOldToken || this.problem !== null) throw error;
			answer = await attempt();
		}
		// Again: they may have been noticed while the answer was on its way.
		this.#refuseForOtherPerson();
		return answer;
	}

	#refuseForOtherPerson(): void {
		if (untrack(() => this.problem)?.kind !== 'otherPerson') return;
		this.isDialogOpen = true;
		throw new ApiError('Nada foi carregado, porque outra pessoa entrou neste navegador.', 403, OTHER_PERSON);
	}

	/**
	 * Saves something. Throws an ApiError when it was not saved; what the
	 * person typed must then stay on the screen.
	 */
	async send<Answer>(method: SavingMethod, path: string, body: Record<string, unknown>, signal?: AbortSignal): Promise<Answer> {
		const attempt = () => {
			const token = this.#answer?.csrf_token;
			if (this.problem !== null || !token) {
				if (this.problem !== null) this.isDialogOpen = true;
				throw new ApiError('Nada foi salvo. Entre de novo e salve outra vez.', 401, 'not_logged_in');
			}
			return callApp<Answer>(path, { method, body, token, signal });
		};
		try {
			return await attempt();
		} catch (error) {
			const isOldToken = isCode(error, 'csrf');
			if (this.problem !== null || (!isOldToken && !isCode(error, 'not_logged_in'))) throw error;
			// Refused before anything was saved, so asking again and repeating
			// once is safe. If the session ended or is somebody else's now,
			// attempt() refuses by itself.
			await this.ask();
			if (!isOldToken && this.problem === null) throw error;
			return await attempt();
		}
	}

	// ---- Logging in and out ------------------------------------------------

	/** Tells this browser's other tabs that somebody just logged in. */
	announceLogin(): void {
		this.#channel?.postMessage('login');
	}

	async logOut(): Promise<void> {
		const forumLogout = this.#answer?.logout_url;
		const token = this.#answer?.csrf_token;
		if (!forumLogout || !token || this.isLoggingOut) return;
		if (this.beforeLogOut !== null && !(await this.beforeLogOut())) return;
		this.isLoggingOut = true;
		try {
			await callApp('/logout', { method: 'POST', body: {}, token, signal: AbortSignal.timeout(LOGOUT_WAIT_MS) });
		} catch {
			// The forum's logout, next, is the one that ends the session.
		}
		location.assign(forumLogout);
	}

	// ---- Noticing changes --------------------------------------------------

	/** Starts watching. Called once, by the layout; returns how to stop. */
	watch(): () => void {
		const recheck = () => {
			// A visitor reading the results has no session to watch.
			if (this.#owner !== null && !document.hidden && !this.isLoggingOut) void this.ask();
		};
		const onReturn = () => {
			if (Date.now() - this.#lastAskedAt > RECHECK_ON_RETURN_AFTER_MS || this.problem !== null) recheck();
		};
		const onLoginElsewhere = () => {
			if (this.#owner !== null || this.status === 'loggedOut') void this.ask();
		};
		// "Back" may bring a page out of the browser's memory, as it was before
		// a login or a logout.
		const onPageShow = (event: PageTransitionEvent) => {
			if (!event.persisted) return;
			this.isLoggingOut = false;
			void this.ask();
		};

		this.#channel = 'BroadcastChannel' in window ? new BroadcastChannel(CHANNEL_NAME) : null;
		this.#channel?.addEventListener('message', onLoginElsewhere);
		const timer = setInterval(recheck, RECHECK_EVERY_MS);
		window.addEventListener('focus', onReturn);
		document.addEventListener('visibilitychange', onReturn);
		window.addEventListener('pageshow', onPageShow);
		return () => {
			this.#channel?.close();
			this.#channel = null;
			clearInterval(timer);
			window.removeEventListener('focus', onReturn);
			document.removeEventListener('visibilitychange', onReturn);
			window.removeEventListener('pageshow', onPageShow);
		};
	}
}

function isCode(error: unknown, code: string): boolean {
	return error instanceof ApiError && error.code === code;
}

export const session = new Session();
