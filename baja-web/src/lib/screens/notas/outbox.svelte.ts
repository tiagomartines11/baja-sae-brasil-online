/**
 * Sends what the device holds: the one object every score screen shares,
 * `outbox`. What to do with each answer is in outbox.ts.
 *
 * It works on any page of the app (PendingSaves.svelte starts it), one save
 * at a time, oldest first. With several tabs open, only one sends.
 */
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import { lastUser, phoneId } from './device.ts';
import {
	addSave,
	afterAnswer,
	afterRefusal,
	countSaves,
	countTry,
	isSameCar,
	isWorthRetrying,
	nextToSend,
	retryDelay,
	sendAgain,
	withoutSave,
	type Save,
	type SaveAnswer
} from './outbox.ts';
import { memoryStore, openStore, type DeviceStore } from './store.ts';

const CHANNEL = 'baja-notas';
const LOCK = 'baja-notas-envio';
/** A tab the phone put to sleep may hold the lock. The server counts an id once, so going on without it is safe. */
const WAIT_FOR_LOCK_MS = 20_000;
/** Without an answer after this, the save is tried again. */
const ANSWER_WAIT_MS = 15_000;

/** Told to every tab when the server has judged a save. */
interface Judged {
	save: Save;
	/** Null when the request itself was refused (no permission, for example). */
	answer: SaveAnswer | null;
}

export class Outbox {
	/** Everything this device holds, of every login, oldest first. */
	saves = $state.raw<Save[]>([]);
	unreadable = $state(0);
	storage = $state<'opening' | 'device' | 'memory'>('opening');
	/** The server's clock when it last judged a save of this page. */
	lastSentAt = $state<string | null>(null);
	/** False after a request that got no answer. */
	isConnected = $state(true);

	#store: Promise<DeviceStore> | null = null;
	#channel: BroadcastChannel | null = null;
	#listeners: ((judged: Judged) => void)[] = [];
	#ownVersions: Record<string, number> = {};
	#isSending = false;
	#wasAskedAgain = false;
	#failures = 0;
	#timer: ReturnType<typeof setTimeout> | undefined;

	// ---- What the screens ask ------------------------------------------------

	savesOf(user: string | null): Save[] {
		return this.saves.filter((save) => save.user === user);
	}

	/** The version this page's own last save gave the car: newer, but nobody else's. */
	ownVersion(place: Pick<Save, 'user' | 'evt' | 'p' | 'car'>): number | undefined {
		return this.#ownVersions[carKey(place)];
	}

	/** Calls `listener` for every save judged from now on. Returns how to stop. */
	onJudged(listener: (judged: Judged) => void): () => void {
		this.#listeners.push(listener);
		return () => void (this.#listeners = this.#listeners.filter((one) => one !== listener));
	}

	// ---- What the screens do ---------------------------------------------------

	/** Keeps the save on the device, and starts sending. Ready when it is kept. */
	async add(save: Save, replacesId: string | null = null): Promise<void> {
		await this.#change((saves) => addSave(saves, save, replacesId));
		void this.send();
	}

	/** Waits for the server to judge a save, at most so long. Null when it did not yet. */
	judged(id: string, atMostMs: number): Promise<Judged | null> {
		return new Promise((resolve) => {
			const finish = (judged: Judged | null) => {
				clearTimeout(timer);
				stop();
				resolve(judged);
			};
			const timer = setTimeout(() => finish(null), atMostMs);
			const stop = this.onJudged((judged) => judged.save.id === id && finish(judged));
		});
	}

	async discard(id: string): Promise<void> {
		await this.#change((saves) => withoutSave(saves, id));
	}

	async tryAgain(id: string): Promise<void> {
		await this.#change((saves) => sendAgain(saves, id));
		void this.send();
	}

	get store(): Promise<DeviceStore> {
		this.#store ??= openStore().then((store) => {
			this.storage = store.kind;
			return store;
		});
		return this.#store;
	}

	/** Brings `saves` up to date with what the device holds. */
	read(): Promise<void> {
		return this.#change((saves) => saves, false);
	}

	// ---- Starting ----------------------------------------------------------------

	/** Reads what the device holds and starts sending. Returns how to stop. */
	start(): () => void {
		this.#channel = 'BroadcastChannel' in window ? new BroadcastChannel(CHANNEL) : null;
		this.#channel?.addEventListener('message', ({ data }: MessageEvent<Judged | null>) => {
			if (data !== null) this.#tell(data);
			void this.read();
		});
		const sendNow = () => void this.send();
		const onReturn = () => {
			if (!document.hidden) sendNow();
		};
		const askBeforeLeaving = (event: BeforeUnloadEvent) => {
			if (!session.isLoggingOut && this.savesOf(this.#user()).length > 0) event.preventDefault();
		};
		window.addEventListener('online', sendNow);
		window.addEventListener('beforeunload', askBeforeLeaving);
		document.addEventListener('visibilitychange', onReturn);
		void this.read().then(sendNow);
		return () => {
			this.#channel?.close();
			this.#channel = null;
			clearTimeout(this.#timer);
			window.removeEventListener('online', sendNow);
			window.removeEventListener('beforeunload', askBeforeLeaving);
			document.removeEventListener('visibilitychange', onReturn);
		};
	}

	#user(): string | null {
		return session.user?.username ?? lastUser.get();
	}

	async #change(change: (saves: Save[]) => Save[], tellOtherTabs = true): Promise<void> {
		let store = await this.store;
		let result;
		try {
			result = await store.changeSaves(change);
		} catch {
			// The device stopped keeping things (full, for example). What this
			// page knows goes on in memory, and the page says so.
			store = memoryStore(this.saves);
			this.#store = Promise.resolve(store);
			this.storage = 'memory';
			result = await store.changeSaves(change);
		}
		this.saves = result.saves;
		this.unreadable = result.unreadable;
		if (tellOtherTabs) this.#channel?.postMessage(null);
	}

	#tell(judged: Judged): void {
		const { save, answer } = judged;
		if (answer) {
			this.lastSentAt = answer.now;
			if (answer.version !== null) this.#ownVersions[carKey(save)] = answer.version;
		}
		for (const listener of this.#listeners) listener(judged);
	}

	// ---- Sending -------------------------------------------------------------------

	/** Sends everything there is. May be called at any time, as often as wanted. */
	async send(): Promise<void> {
		this.#wasAskedAgain = true;
		if (this.#isSending) return;
		this.#isSending = true;
		clearTimeout(this.#timer);
		let isDone = true;
		try {
			while (this.#wasAskedAgain && isDone) {
				this.#wasAskedAgain = false;
				isDone = await this.#withLock(() => this.#sendAll());
			}
		} finally {
			this.#isSending = false;
		}
		if (isDone) this.#failures = 0;
		else this.#timer = setTimeout(() => void this.send(), retryDelay(++this.#failures));
	}

	async #withLock(work: () => Promise<boolean>): Promise<boolean> {
		if (!('locks' in navigator)) return work();
		let hasStarted = false;
		try {
			return await navigator.locks.request(LOCK, { signal: AbortSignal.timeout(WAIT_FOR_LOCK_MS) }, () => {
				hasStarted = true;
				return work();
			});
		} catch (error) {
			if (hasStarted) throw error;
			return work();
		}
	}

	/** Returns false when something is left that should be tried again soon. */
	async #sendAll(): Promise<boolean> {
		for (;;) {
			await this.#change((saves) => saves, false); // another tab may have sent some
			const user = this.#user();
			if (user === null || nextToSend(this.saves, user) === undefined) return true;

			// The device knows it has no signal: nothing leaves, so the save does
			// not count as tried and can still be changed here.
			if (!navigator.onLine) {
				this.isConnected = false;
				return false;
			}
			// Opened without signal: who is logged in is not known yet.
			if (session.status !== 'loggedIn' && session.problem === null) await session.ask();
			if (session.status === 'unavailable') {
				this.isConnected = false;
				return false;
			}
			// Logged out, or somebody else: the page shows it, and a login calls send() again.
			if (session.status !== 'loggedIn' || session.problem !== null) return true;

			const next = nextToSend(this.saves, session.user?.username ?? '');
			if (next === undefined) return true;
			if (!(await this.#sendOne(next))) return session.problem !== null;
		}
	}

	async #sendOne(save: Save): Promise<boolean> {
		await this.#change((saves) => countTry(saves, save.id), false);
		// The version may have changed since: the save before it was one of ours.
		const { id, action, car, form, version, entry, values, evt, p } = this.saves.find((one) => one.id === save.id) ?? save;
		const others = countSaves(this.saves.filter((one) => one.id !== id && one.user === save.user && one.evt === evt && one.p === p));
		let answer: SaveAnswer;
		try {
			answer = await session.send<SaveAnswer>(
				'POST',
				`/scores?evt=${encodeURIComponent(evt)}&p=${encodeURIComponent(p)}`,
				{ id, action, car, form, version, entry, values, phone: phoneId(), waiting: others.waiting, attention: others.attention },
				AbortSignal.timeout(ANSWER_WAIT_MS)
			);
		} catch (cause) {
			const error = cause instanceof ApiError ? cause : new ApiError('Sem resposta do servidor.', 0, null);
			this.isConnected = error.httpStatus !== 0;
			if (isWorthRetrying(error)) return false;
			await this.#change((saves) => afterRefusal(saves, id, error.message));
			this.#announce({ save, answer: null });
			return true;
		}
		this.isConnected = true;
		if (answer.result === 'busy') return false;
		await this.#change((saves) => afterAnswer(saves, id, answer));
		this.#announce({ save, answer });
		return true;
	}

	#announce(judged: Judged): void {
		this.#channel?.postMessage(judged);
		this.#tell(judged);
	}
}

function carKey({ user, evt, p, car }: Pick<Save, 'user' | 'evt' | 'p' | 'car'>): string {
	return `${user}|${evt}|${p}|${car}`;
}

/** The person's saves of one car, oldest first. */
export function savesOfCar(saves: Save[], place: Pick<Save, 'user' | 'evt' | 'p' | 'car'>): Save[] {
	return saves.filter((save) => isSameCar(save, place));
}

export const outbox = new Outbox();
