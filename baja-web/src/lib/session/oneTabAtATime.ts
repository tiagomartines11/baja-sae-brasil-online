/**
 * Does something in one tab of this browser at a time. The others wait for
 * their turn.
 *
 *     await oneTabAtATime('baja-sessao-forum', () => askTheForum());
 *
 * Browsers have this ready: navigator.locks. Old ones do not, and neither do
 * addresses without https. There, a note in localStorage, which all the tabs
 * see, says who has the turn.
 */

/** A turn without an end, because the tab was closed in the middle, counts as over after this. */
export const LONGEST_TURN_MS = 30_000;
const LOOK_AGAIN_MS = 100;
/** Two tabs may write their note at the same moment. After this, both see the one that stayed. */
const SETTLE_MS = 50;

interface Note {
	tab: string;
	until: number;
}

export async function oneTabAtATime<Result>(name: string, work: () => Promise<Result>): Promise<Result> {
	if ('locks' in navigator) return navigator.locks.request(name, work);

	const tab = String(Math.random());
	try {
		await waitForTurn(name, tab);
	} catch {
		// No localStorage either (a private window, for example): without turns.
		return work();
	}
	try {
		return await work();
	} finally {
		if (readNote(name)?.tab === tab) localStorage.removeItem(name);
	}
}

async function waitForTurn(name: string, tab: string): Promise<void> {
	for (;;) {
		const note = readNote(name);
		if (note === null || note.until < Date.now()) {
			localStorage.setItem(name, JSON.stringify({ tab, until: Date.now() + LONGEST_TURN_MS } satisfies Note));
			await pause(SETTLE_MS);
			if (readNote(name)?.tab === tab) return;
		}
		await pause(LOOK_AGAIN_MS);
	}
}

function readNote(name: string): Note | null {
	return JSON.parse(localStorage.getItem(name) ?? 'null') as Note | null;
}

function pause(ms: number): Promise<void> {
	return new Promise((done) => setTimeout(done, ms));
}
