/**
 * The marks of who came, on their way to the server: kept on the phone until
 * it says that it has them. The rules for each mark are in pendingMarks.ts.
 *
 * WHOSE THEY ARE. Each person's marks are stored under their own code, and
 * only while that person is logged in are they read or sent. Somebody else who
 * logs in on this phone neither sees nor sends them. They wait for their owner.
 *
 * WHEN THEY ARE SENT. A moment after each press; again when the connection or
 * the page comes back, and every now and then until it works. The layout
 * starts it, so a leader who only opens Início later sends them too.
 *
 *     outbox.list       waiting, also those that wait for the person to choose
 *     outbox.answers    what the server said of marks made on this page
 *     outbox.status     for the line that is always on the page
 */
import { site } from '#site';
import { ApiError } from '#lib/api/client.ts';
import { session as theSession, type Session } from '#lib/session/session.svelte.ts';
import { choose, decide, discard, keyOf, markAsTried, nextToSend, parseStored, receive, type Mark, type MarkResult, type Pending, type Place } from './pendingMarks.ts';

/** Several presses go together. */
const WAIT_AFTER_A_PRESS_MS = 400;
/** After a failure: soon at first, and never more than a minute apart. */
const RETRY_MS = [5_000, 10_000, 20_000, 40_000, 60_000];
/** With a bad signal a request may hang. Then it is better to ask again. */
const GIVE_UP_AFTER_MS = 20_000;

/** What the server has now, and since when we know. */
export interface Known {
	mark: Mark | null;
	by: string | null;
	at: string | null;
	/** performance.now(): a list asked for after this moment has it already. */
	heard: number;
}
/** Why a mark waits for the person and not for the signal. */
export type Held = { kind: 'choose'; theirs: Known } | { kind: 'refused'; reason: string };
export type Status = 'saved' | 'waiting' | 'sending' | 'offline';

type Session_ = Pick<Session, 'user' | 'problem' | 'status' | 'send'>;

export class Outbox {
	list = $state.raw<Pending[]>([]);
	answers = $state.raw<Record<string, Known>>({});
	held = $state.raw<Record<string, Held>>({});
	status = $state<Status>('saved');
	/** When the last ones arrived. */
	savedAt = $state<string | null>(null);
	/** False: this browser does not let the page keep anything. Closing the page then loses what was not sent. */
	isKept = $state(true);

	#session: Session_;
	#owner: string | null = null;
	#timer: ReturnType<typeof setTimeout> | undefined;
	#isSending = false;
	#failures = 0;

	constructor(session: Session_) {
		this.#session = session;
	}

	/** Waiting for the signal, and not for the person. */
	get unsent(): Pending[] {
		return this.list.filter((one) => this.held[keyOf(one)] === undefined);
	}
	get toChoose(): Pending[] {
		return this.list.filter((one) => this.held[keyOf(one)]?.kind === 'choose');
	}
	get refused(): (Pending & { reason: string })[] {
		return this.list.flatMap((one) => {
			const held = this.held[keyOf(one)];
			return held?.kind === 'refused' ? [{ ...one, reason: held.reason }] : [];
		});
	}

	// ---- Whose -------------------------------------------------------------

	/** Called when somebody is logged in, or no longer. The marks of the one before stay in the browser, for them. */
	belongTo(code: string | null): void {
		if (code === this.#owner) return;
		clearTimeout(this.#timer);
		this.#owner = code;
		[this.answers, this.held, this.savedAt, this.#failures] = [{}, {}, null, 0];
		this.list = this.#read();
		this.status = this.list.length === 0 ? 'saved' : 'waiting';
		if (this.list.length > 0) this.#sendIn(0);
	}

	// ---- What the person does ----------------------------------------------

	/** @param onServer what the list showed as saved */
	press(marks: { place: Place; mark: Mark | null; onServer: Mark | null }[]): void {
		this.#change((list) => marks.reduce((so, { place, mark, onServer }) => decide(so, place, mark, onServer), list));
		// Whoever changes a mark that was refused, or was a question, is deciding again.
		this.#release(marks.map(({ place }) => place));
		this.#sendIn(WAIT_AFTER_A_PRESS_MS);
	}

	choose(place: Place, mine: boolean): void {
		const held = this.held[keyOf(place)];
		if (held?.kind !== 'choose') return;
		this.#change((list) => choose(list, place, mine, held.theirs.mark));
		this.#release([place]);
		this.#sendIn(0);
	}

	/** They read why it cannot be saved. */
	discard(places: Place[]): void {
		this.#change((list) => places.reduce(discard, list));
		this.#release(places);
	}

	sendNow(): void {
		this.#failures = 0;
		this.#sendIn(0);
	}

	// ---- Storing -----------------------------------------------------------

	get #key(): string {
		return `${site.id}-presenca-${this.#owner}`;
	}

	#read(): Pending[] {
		if (this.#owner === null) return [];
		try {
			return parseStored(localStorage.getItem(this.#key));
		} catch {
			this.isKept = false;
			return this.list;
		}
	}

	/** Always from what is stored now: another tab of the same person may have changed it. */
	#change(how: (list: Pending[]) => Pending[]): void {
		const list = how(this.isKept ? this.#read() : this.list);
		try {
			if (this.#owner !== null && list.length > 0) localStorage.setItem(this.#key, JSON.stringify(list));
			else if (this.#owner !== null) localStorage.removeItem(this.#key);
		} catch {
			this.isKept = false; // private windows, a full phone: it stays in this page
		}
		this.list = list;
		if (!this.#isSending) this.status = this.unsent.length === 0 ? 'saved' : this.#failures > 0 ? 'offline' : 'waiting';
	}

	#release(places: Place[]): void {
		const keys = new Set(places.map(keyOf));
		this.held = Object.fromEntries(Object.entries(this.held).filter(([key]) => !keys.has(key)));
	}

	// ---- Sending -----------------------------------------------------------

	#sendIn(ms: number): void {
		clearTimeout(this.#timer);
		this.#timer = setTimeout(() => void this.#send(), ms);
	}

	async #send(): Promise<void> {
		// Not while the session is over or somebody else's: SessionDialog is asking about it.
		if (this.#isSending || this.#owner === null || this.#session.problem !== null || this.#session.user?.code !== this.#owner) return;
		const batch = nextToSend(this.list, (one) => this.held[keyOf(one)] !== undefined);
		if (batch.length === 0) {
			this.status = 'saved';
			return;
		}
		const owner = this.#owner;
		this.#isSending = true;
		if (this.#failures === 0) this.status = 'sending'; // Otherwise "sem internet" would blink at each try.
		this.#change((list) => markAsTried(list, batch));
		let failed = false;
		try {
			const { round, day } = batch[0];
			const answer = await this.#session.send<{ results: MarkResult[] }>('POST', '/manage/volunteers/attendance/mark', {
				round, day, marks: batch.map(({ person, activity, mark, seen }) => ({ person, activity, mark, seen }))
			}, AbortSignal.timeout(GIVE_UP_AFTER_MS));
			if (owner === this.#owner) this.#receive(batch, answer.results);
		} catch (cause) {
			if (owner !== this.#owner) return;
			const refusal = cause instanceof ApiError && [403, 409, 422].includes(cause.httpStatus) && cause.code !== 'csrf' ? cause : null;
			if (refusal !== null) this.#refuse(batch, refusal.httpStatus === 403 ? 'Você não marca mais a presença deste evento. Avise o RH.' : refusal.message);
			else failed = true;
		} finally {
			this.#isSending = false;
			if (owner === this.#owner) this.#afterSending(failed);
			else this.#sendIn(0);
		}
	}

	#afterSending(failed: boolean): void {
		if (failed) {
			this.status = 'offline';
			this.#sendIn(RETRY_MS[Math.min(this.#failures++, RETRY_MS.length - 1)]);
			return;
		}
		this.#failures = 0;
		if (this.unsent.length > 0) this.#sendIn(0);
		else this.status = 'saved';
	}

	#receive(batch: Pending[], results: MarkResult[]): void {
		const heard = performance.now();
		const answers = { ...this.answers };
		const held = { ...this.held };
		this.#change((list) => {
			for (const [i, sent] of batch.entries()) {
				const { mark, by, at, reason, result } = results[i];
				const [key, theirs] = [keyOf(sent), { mark, by, at, heard }];
				const outcome = receive(list, sent, results[i]);
				list = outcome.list;
				if (result !== 'refused') answers[key] = theirs;
				if (outcome.kind === 'choose') held[key] = { kind: 'choose', theirs };
				if (outcome.kind === 'refused') held[key] = { kind: 'refused', reason: reason ?? '' };
			}
			return list;
		});
		[this.answers, this.held, this.savedAt] = [answers, held, new Date().toISOString()];
	}

	#refuse(batch: Pending[], reason: string): void {
		this.held = { ...this.held, ...Object.fromEntries(batch.map((one) => [keyOf(one), { kind: 'refused', reason }])) };
	}

	/** Called once, by the layout. Returns how to stop. */
	watch(): () => void {
		const again = () => {
			if (!document.hidden && this.unsent.length > 0) this.sendNow();
		};
		const onStorage = ({ key }: StorageEvent) => {
			if (key === this.#key) this.list = this.#read();
		};
		const onLeave = (event: BeforeUnloadEvent) => {
			if (!this.isKept && this.list.length > 0) event.preventDefault();
		};
		window.addEventListener('online', again);
		document.addEventListener('visibilitychange', again);
		window.addEventListener('storage', onStorage);
		window.addEventListener('beforeunload', onLeave);
		return () => {
			clearTimeout(this.#timer);
			window.removeEventListener('online', again);
			document.removeEventListener('visibilitychange', again);
			window.removeEventListener('storage', onStorage);
			window.removeEventListener('beforeunload', onLeave);
		};
	}
}

export const outbox = new Outbox(theSession);
