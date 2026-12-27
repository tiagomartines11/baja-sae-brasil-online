/**
 * The saves this device still holds: the rules, without storage or network.
 *
 * Every save goes to the device first and to the server next, and leaves the
 * device only when the server has answered. So a save is never lost to a bad
 * connection, a closed page or an update of the app.
 *
 *   waiting    not judged by the server yet; sent again until it is
 *              A save the server keeps failing on lets the other cars go
 *              first (isStuck). Within a car the order never changes.
 *   attention  the server refused it: "precisa de você". It stays, with
 *              everything that was typed, until the person decides.
 *
 * Every function takes the list and returns the new one, oldest first.
 */
import { ApiError } from '#lib/api/client.ts';
import type { components } from '#lib/api/app-api.d.ts';
import type { Sent } from './scoreForm.ts';

export type SaveAnswer = components['schemas']['ScoreSaved'];
export type SaveAction = components['schemas']['ScoreSave']['action'];

/** Why a save needs the person. */
export interface SaveProblem {
	reason: 'invalid' | 'conflict' | 'form_changed' | 'refused';
	/** For "refused": the server's sentence. */
	message: string;
	errors: Record<string, string>;
	conflict: SaveAnswer['conflict'];
	stored: SaveAnswer['stored'] | null;
}

export interface Save {
	/** Of these fields. Another number means another version of the app wrote it: see readSave(). */
	format: number;
	/** The server counts one id once, so sending again is always safe. */
	id: string;
	/** Oldest first. */
	order: number;
	/** Only this person's login may send it. */
	user: string;
	evt: string;
	p: string;
	provaName: string;
	car: number;
	action: SaveAction;
	form: string;
	version: number | null;
	entry: string | null;
	values: Sent;
	/** The values as the person read them, for when the prova's fields are not at hand. */
	summary: { name: string; value: string }[];
	/** The device's clock, in milliseconds. */
	createdAt: number;
	/** Counted BEFORE each try: above zero, the server may already have it. */
	tries: number;
	/** How often the server answered that it could not save this one now. A lost connection does not count. */
	failures: number;
	status: 'waiting' | 'attention';
	problem: SaveProblem | null;
}

// ---- Saves written by another version of the app ------------------------------

export const FORMAT = 1;

/**
 * How to turn a save of format N into format N + 1. Whoever changes the shape
 * of Save raises FORMAT and adds a step here: a judge's phone may hold saves
 * of the old version when the new one arrives.
 */
type Upgrade = (old: Record<string, unknown>) => Record<string, unknown>;
const UPGRADES: Record<number, Upgrade> = {};

/**
 * A save as it was stored, in today's format. Null when it cannot be read,
 * for example one of a NEWER version, after the app went back to an older one.
 * Those are not touched: they stay on the device and the page says so.
 */
export function readSave(stored: unknown, upgrades: Record<number, Upgrade> = UPGRADES, format = FORMAT): Save | null {
	if (stored === null || typeof stored !== 'object') return null;
	let save = stored as Record<string, unknown>;
	while (typeof save.format === 'number' && save.format < format && upgrades[save.format]) {
		save = { ...upgrades[save.format](save), format: save.format + 1 };
	}
	return save.format === format && typeof save.id === 'string' ? (save as unknown as Save) : null;
}

// ---- The list -------------------------------------------------------------------

type Place = Pick<Save, 'user' | 'evt' | 'p' | 'car'>;

export function isSameCar(one: Place, other: Place): boolean {
	return one.user === other.user && one.evt === other.evt && one.p === other.p && one.car === other.car;
}

/** Whether it is about the car's whole score, and not about one entry of a rolling prova. */
function isWholeScore(save: Save): boolean {
	return save.action === 'save' || save.action === 'clear';
}

/**
 * Adds a save. It takes the place of an earlier one of the same car that was
 * refused or never tried: several saves of one car without signal are one
 * save, the last. One that was tried stays, since the server may have it.
 *
 * @param replacesId in a rolling prova, the refused save this one solves
 */
export function addSave(saves: Save[], save: Save, replacesId: string | null = null): Save[] {
	const kept = saves.filter(
		(old) => old.id !== replacesId && !(isWholeScore(save) && isWholeScore(old) && isSameCar(old, save) && (old.status === 'attention' || old.tries === 0))
	);
	const order = Math.max(0, ...saves.map((old) => old.order)) + 1;
	return [...kept, { ...save, order }];
}

/** After so many failures of one save, the other cars go first. */
const GIVES_WAY_AFTER = 3;

/** The server keeps failing on this one save, while it may well save others. */
export function isStuck(save: Save): boolean {
	return save.status === 'waiting' && save.failures >= GIVES_WAY_AFTER;
}

/** Whether an earlier save of the same car has to go first. */
export function isBehindAnother(saves: Save[], save: Save): boolean {
	return saves.some((other) => other.order < save.order && other.status === 'waiting' && isSameCar(other, save));
}

/**
 * The oldest first, and stuck ones after all the others. Never one with an
 * earlier save of the same car still waiting: the later one was typed knowing
 * the earlier, and would be a conflict, or be undone by it.
 *
 * @param setAside ids that already failed in this round
 */
export function nextToSend(saves: Save[], user: string, setAside: readonly string[] = []): Save | undefined {
	const ready = saves.filter((save) => save.user === user && save.status === 'waiting' && !setAside.includes(save.id) && !isBehindAnother(saves, save));
	return ready.find((save) => !isStuck(save)) ?? ready[0];
}

export function countFailure(saves: Save[], id: string): Save[] {
	return saves.map((save) => (save.id === id ? { ...save, failures: save.failures + 1 } : save));
}

export function countTry(saves: Save[], id: string): Save[] {
	return saves.map((save) => (save.id === id ? { ...save, tries: save.tries + 1 } : save));
}

export function withoutSave(saves: Save[], id: string): Save[] {
	return saves.filter((save) => save.id !== id);
}

export function sendAgain(saves: Save[], id: string): Save[] {
	return saves.map((save) => (save.id === id ? { ...save, status: 'waiting', problem: null, failures: 0 } : save));
}

function needsPerson(saves: Save[], refused: Save, problem: SaveProblem): Save[] {
	// The person already typed this car again: only the last one matters, and
	// it goes with the version the first was opened with.
	const typedAgain = isWholeScore(refused) && saves.some((save) => save.order > refused.order && isWholeScore(save) && isSameCar(save, refused));
	if (typedAgain) return withoutSave(saves, refused.id);
	return saves.map((save) => (save.id === refused.id ? { ...save, status: 'attention', problem } : save));
}

/** What the server's answer does to the list. */
export function afterAnswer(saves: Save[], id: string, answer: SaveAnswer): Save[] {
	const sent = saves.find((save) => save.id === id);
	if (!sent || answer.result === 'busy') return saves;
	if (answer.result === 'saved' || answer.result === 'unchanged') {
		const version = answer.version;
		return withoutSave(saves, id).map((save) =>
			// What this person saved next was typed knowing this one: it is no
			// conflict. Somebody else's save in between makes the numbers not
			// follow each other, and then it is.
			version !== null && isSameCar(save, sent) && save.version === version - 1 ? { ...save, version } : save
		);
	}
	const { result: reason, errors, conflict, stored } = answer;
	return needsPerson(saves, sent, { reason, message: '', errors, conflict, stored });
}

/** Whether trying again may work, without the person doing anything about the score. */
export function isWorthRetrying(error: ApiError): boolean {
	return error.httpStatus === 0 || error.httpStatus === 408 || error.httpStatus === 429 || error.httpStatus >= 500 || error.httpStatus === 401 || error.code === 'csrf';
}

/**
 * Whether the failure is about this one save. The API answers 500 when saving
 * it failed; without its database it answers 503, and nginx answers 502 or 504
 * without the API. Those, like no signal or a lost session, stop every save.
 */
export function isAboutOneSave(error: ApiError): boolean {
	return error.httpStatus === 500;
}

/** The save was not judged, and trying again would end the same (no permission any more, for example). */
export function afterRefusal(saves: Save[], id: string, message: string): Save[] {
	const sent = saves.find((save) => save.id === id);
	return sent ? needsPerson(saves, sent, { reason: 'refused', message, errors: {}, conflict: null, stored: null }) : saves;
}

/** How long to wait after so many failures in a row, in milliseconds. */
export function retryDelay(failures: number): number {
	return Math.min(30_000, 2000 * 2 ** Math.max(0, failures - 1));
}

export interface Counts {
	/** Not sent, whatever the reason. */
	waiting: number;
	/** Of those, how many need the person. */
	attention: number;
}

export function countSaves(saves: Save[]): Counts {
	return { waiting: saves.length, attention: saves.filter((save) => save.status === 'attention').length };
}

/** "2 de ana e 1 de bia": the saves on this device that belong to other logins. */
export function othersText(saves: Save[], user: string | null): string {
	const owners = new Map<string, number>();
	for (const save of saves) if (save.user !== user) owners.set(save.user, (owners.get(save.user) ?? 0) + 1);
	return [...owners].map(([owner, count]) => `${count} de ${owner}`).join(' e ');
}
