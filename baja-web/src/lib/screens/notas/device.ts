/**
 * Three small things this browser remembers for the score screens, in
 * localStorage. Without storage, they last as long as the page.
 */
import { site } from '#site';

const inMemory = new Map<string, string>();

function read(key: string): string | null {
	try {
		return localStorage.getItem(key) ?? inMemory.get(key) ?? null;
	} catch {
		return inMemory.get(key) ?? null;
	}
}

function write(key: string, value: string | null): void {
	if (value === null) inMemory.delete(key);
	else inMemory.set(key, value);
	try {
		if (value === null) localStorage.removeItem(key);
		else localStorage.setItem(key, value);
	} catch {
		// Kept in memory.
	}
}

function randomHex(bytes: number): string {
	return [...crypto.getRandomValues(new Uint8Array(bytes))].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

/** A random UUID. crypto.randomUUID() would do, but does not exist without https (development). */
export function newSaveId(): string {
	const hex = randomHex(16);
	const variant = '89ab'[Number.parseInt(hex[16], 16) % 4];
	return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-4${hex.slice(13, 16)}-${variant}${hex.slice(17, 20)}-${hex.slice(20)}`;
}

const LAST_USER = `${site.id}-notas-pessoa`;
const PHONE = `${site.id}-notas-aparelho`;

/** Whoever used the score screens last and did not log out: whose pages open without signal. */
export const lastUser = {
	get: () => read(LAST_USER),
	set: (user: string | null) => write(LAST_USER, user)
};

/** A random name of this browser, for the list of phones of a prova. Says nothing about the person. */
export function phoneId(): string {
	let id = read(PHONE);
	if (id === null || !/^[0-9a-f]{16}$/.test(id)) {
		id = randomHex(8);
		write(PHONE, id);
	}
	return id;
}

/** Whether this browser ever opened the score screens. Other pages then load what guards the saves. */
export function hasUsedScores(): boolean {
	return read(PHONE) !== null;
}
