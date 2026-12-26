/**
 * The secret of a link we e-mailed: /voluntarios/entrar#<secret>.
 *
 * Whoever has it can connect their account to somebody's record, so it must
 * not stay in the address bar, where it would be copied, photographed or kept
 * in the history. (What comes after "#" is never sent to a server.) While the
 * person logs in it waits in sessionStorage, which belongs to this tab only.
 */
import { site } from '#site';

const STORAGE_KEY = `${site.id}-link-voluntario`;

/** Takes the secret out of the address bar and returns it; null when there is none. */
export function takeSecretFromAddress(): string | null {
	const secret = location.hash.slice(1);
	if (secret === '') return null;
	// The same entry of the history, with another address: "back" does not bring the secret again.
	history.replaceState(history.state, '', location.pathname + location.search);
	return secret;
}

export function keepSecret(secret: string): void {
	try {
		sessionStorage.setItem(STORAGE_KEY, secret);
	} catch {
		// Storage blocked: somebody already logged in can still go on.
	}
}

export function keptSecret(): string | null {
	try {
		return sessionStorage.getItem(STORAGE_KEY);
	} catch {
		return null;
	}
}

export function forgetSecret(): void {
	try {
		sessionStorage.removeItem(STORAGE_KEY);
	} catch {
		// Nothing was kept either.
	}
}
