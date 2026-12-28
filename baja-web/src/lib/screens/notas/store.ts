/**
 * Where the device keeps what must survive a closed page: IndexedDB, the
 * browser's own database.
 *
 *   saves    what the server has not judged yet (outbox.ts)
 *   sheets   the last answer of each prova, to open it without signal
 *   drafts   what was typed and not saved
 *
 * When the browser cannot keep anything, the same functions work in memory,
 * and the page says that closing it loses what was not sent.
 *
 * The database stays at version 1: a save says its own format (readSave), so
 * a new version of the app never needs to rebuild anything here.
 */
import { site } from '#site';
import { readSave, type Save } from './outbox.ts';
import type { ScoreSheet, Typed } from './scoreForm.ts';

const DATABASE = `${site.id}-notas`;
const STORES = ['saves', 'sheets', 'drafts'] as const;
type StoreName = (typeof STORES)[number];

/** Sheets and drafts nobody opened for this long are deleted. Saves never are. */
const KEEP_MS = 30 * 24 * 60 * 60 * 1000;
/** Some browsers neither open nor refuse. The screens wait for the store, so they must not wait for ever. */
const OPEN_WAIT_MS = 5000;

export interface KeptSheet {
	key: string;
	user: string;
	at: number;
	sheet: ScoreSheet;
}

export interface Draft {
	key: string;
	user: string;
	at: number;
	/** evt and p, as sheetKey() writes them. */
	sheetKey: string;
	car: number;
	typed: Typed;
	/** What the form showed before the person typed. */
	shown: Typed;
	/** The version the car was opened with. */
	version: number;
}

export interface SavesOnDevice {
	saves: Save[];
	/** Written by another version of the app; kept and not sent. */
	unreadable: number;
}

export interface DeviceStore {
	kind: 'device' | 'memory';
	/** Changes the list in one step: another tab cannot get in between. */
	changeSaves(change: (saves: Save[]) => Save[]): Promise<SavesOnDevice>;
	sheet(key: string): Promise<KeptSheet | undefined>;
	keepSheet(sheet: KeptSheet): Promise<void>;
	drafts(sheetKey: string): Promise<Draft[]>;
	keepDraft(draft: Draft): Promise<void>;
	dropDraft(key: string): Promise<void>;
	/** On logging out: the sheets go. Saves and drafts wait for their owner. */
	forgetSheets(): Promise<void>;
}

export function sheetKey(user: string, evt: string, p: string): string {
	return `${user}|${evt}|${p}`;
}

/** The list that comes out of `change`, and what has to be written for it. */
function plan(stored: unknown[], change: (saves: Save[]) => Save[]) {
	const read = stored.map((one) => readSave(one));
	const before = read.filter((save) => save !== null).sort((one, other) => one.order - other.order || (one.id < other.id ? -1 : 1));
	const after = change(before);
	return {
		result: { saves: after, unreadable: read.length - before.length },
		write: after.filter((save) => !before.includes(save)),
		remove: before.filter((save) => !after.some((kept) => kept.id === save.id)).map((save) => save.id)
	};
}

export function memoryStore(saves: Save[] = []): DeviceStore {
	const kept = { saves: [...saves] as unknown[], sheets: new Map<string, KeptSheet>(), drafts: new Map<string, Draft>() };
	return {
		kind: 'memory',
		async changeSaves(change) {
			const { result } = plan(kept.saves, change);
			kept.saves = [...kept.saves.filter((one) => readSave(one) === null), ...result.saves];
			return result;
		},
		sheet: async (key) => kept.sheets.get(key),
		keepSheet: async (sheet) => void kept.sheets.set(sheet.key, sheet),
		drafts: async (key) => [...kept.drafts.values()].filter((draft) => draft.sheetKey === key),
		keepDraft: async (draft) => void kept.drafts.set(draft.key, draft),
		dropDraft: async (key) => void kept.drafts.delete(key),
		forgetSheets: async () => kept.sheets.clear()
	};
}

function openDatabase(): Promise<IDBDatabase> {
	return new Promise((resolve, reject) => {
		const request = indexedDB.open(DATABASE, 1);
		let isTooLate = false;
		setTimeout(() => {
			isTooLate = true;
			reject(new Error('no answer')); // does nothing once it is open
		}, OPEN_WAIT_MS);
		request.onupgradeneeded = () => {
			for (const name of STORES) request.result.createObjectStore(name, { keyPath: name === 'saves' ? 'id' : 'key' });
		};
		request.onsuccess = () => (isTooLate ? request.result.close() : resolve(request.result));
		request.onerror = () => reject(request.error);
		request.onblocked = () => reject(new Error('blocked'));
	});
}

/** The device's store, or one in memory when the browser refuses. Never fails. */
export async function openStore(): Promise<DeviceStore> {
	try {
		const store = deviceStore(await openDatabase());
		await store.changeSaves((saves) => saves); // some browsers only refuse here
		return store;
	} catch {
		return memoryStore();
	}
}

function deviceStore(database: IDBDatabase): DeviceStore {
	/** Runs `work` in one transaction. Done only when the browser says it is written. */
	function run<Result>(name: StoreName, mode: IDBTransactionMode, work: (store: IDBObjectStore, done: (result: Result) => void) => void): Promise<Result> {
		return new Promise((resolve, reject) => {
			// "strict": written to the disk, not only promised to be.
			const transaction = database.transaction(name, mode, { durability: name === 'saves' ? 'strict' : 'default' });
			let result: Result;
			transaction.oncomplete = () => resolve(result);
			transaction.onerror = transaction.onabort = () => reject(transaction.error ?? new Error('aborted'));
			work(transaction.objectStore(name), (value) => (result = value));
		});
	}
	const all = <Kept>(name: StoreName) =>
		run<Kept[]>(name, 'readonly', (store, done) => {
			const request = store.getAll();
			request.onsuccess = () => done(request.result);
		});
	const put = (name: StoreName, value: unknown) => run<void>(name, 'readwrite', (store) => void store.put(value));

	void (async () => {
		for (const name of ['sheets', 'drafts'] as const) {
			const old = (await all<{ key: string; at: number }>(name)).filter((one) => one.at < Date.now() - KEEP_MS);
			if (old.length > 0) await run<void>(name, 'readwrite', (store) => old.forEach((one) => store.delete(one.key)));
		}
	})().catch(() => {}); // only tidying up

	return {
		kind: 'device',
		changeSaves: (change) =>
			run('saves', 'readwrite', (store, done) => {
				const request = store.getAll();
				request.onsuccess = () => {
					const { result, write, remove } = plan(request.result, change);
					for (const id of remove) store.delete(id);
					for (const save of write) store.put(save);
					done(result);
				};
			}),
		sheet: async (key) => (await all<KeptSheet>('sheets')).find((sheet) => sheet.key === key),
		keepSheet: (sheet) => put('sheets', sheet),
		drafts: async (key) => (await all<Draft>('drafts')).filter((draft) => draft.sheetKey === key),
		keepDraft: (draft) => put('drafts', draft),
		dropDraft: (key) => run<void>('drafts', 'readwrite', (store) => void store.delete(key)),
		forgetSheets: () => run<void>('sheets', 'readwrite', (store) => void store.clear())
	};
}
