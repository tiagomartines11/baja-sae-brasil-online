/**
 * The secret of a link we e-mailed: /voluntarios/entrar#<secret>, and
 * /perfil/email#<secret>, which keeps its own (`about`).
 *
 * Whoever has it can connect their account to somebody's record, so it must
 * not stay in the address bar, where it would be copied, photographed or kept
 * in the history. (What comes after "#" is never sent to a server.) While the
 * person logs in it waits in sessionStorage, which belongs to this tab only.
 */
import { site } from '#site';

const STORAGE_KEY = { person: `${site.id}-link-voluntario`, email: `${site.id}-link-email` };
type About = keyof typeof STORAGE_KEY;

/** Takes the secret out of the address bar and returns it; null when there is none. */
export function takeSecretFromAddress(): string | null {
	const secret = location.hash.slice(1);
	if (secret === '') return null;
	// The same entry of the history, with another address: "back" does not bring the secret again.
	history.replaceState(history.state, '', location.pathname + location.search);
	return secret;
}

export function keepSecret(secret: string, about: About = 'person'): void {
	try {
		sessionStorage.setItem(STORAGE_KEY[about], secret);
	} catch {
		// Storage blocked: somebody already logged in can still go on.
	}
}

export function keptSecret(about: About = 'person'): string | null {
	try {
		return sessionStorage.getItem(STORAGE_KEY[about]);
	} catch {
		return null;
	}
}

export function forgetSecret(about: About = 'person'): void {
	try {
		sessionStorage.removeItem(STORAGE_KEY[about]);
	} catch {
		// Nothing was kept either.
	}
}
