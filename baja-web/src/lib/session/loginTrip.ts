/**
 * What the app has to remember while the person is away logging in.
 *
 * The login form posts to the forum, and the forum always sends the browser
 * back to one page, /entrar/retorno. Where the person wanted to go is kept
 * here meanwhile, in sessionStorage: it belongs to this tab only and goes
 * away with it.
 */
import { site } from '#site';

export const LOGIN_PATH = '/entrar';

export interface LoginTrip {
	/** The page to open after the login: always a path of this site. */
	wanted: string;
	/** True in the second window, opened over a page whose session ended. */
	isSecondWindow: boolean;
}

const STORAGE_KEY = `${site.id}-entrada`;

/** Any site: only used to see how a browser would read a path. */
const SOME_SITE = 'https://site.invalid';

/**
 * A path of this site, or "/" when the text is anything else.
 *
 * The text comes from the address bar, so somebody could send a judge a link
 * such as /entrar?para=https://site-falso.example: after a real login, the
 * judge would land on a copy of our page. Browsers read some odd texts as
 * another site too ("//x", "/\x"), so the browser's own reading decides.
 */
export function pathInsideTheApp(text: string | null): string {
	if (text === null || !text.startsWith('/')) return '/';
	let url: URL;
	try {
		url = new URL(text, SOME_SITE);
	} catch {
		return '/';
	}
	if (url.origin !== SOME_SITE) return '/';
	// Back to the login page would go in circles; the API is not a page.
	if (/^\/(entrar|api)(\/|$)/.test(url.pathname)) return '/';
	const path = url.pathname + url.search;
	// "/./\x" and the like only turn into "//x" once read.
	return path.startsWith('//') ? '/' : path;
}

/** Do they come from the volunteers' pages? Many of them have no forum account yet. */
export function isForVolunteers(trip: LoginTrip | null): boolean {
	return trip !== null && !trip.isSecondWindow && /^\/(voluntarios|perfil|meus-dados)([/?]|$)/.test(trip.wanted);
}

/** The address of the login page that comes back to `path` afterwards. */
export function loginAddress(path: string): string {
	const wanted = pathInsideTheApp(path);
	return wanted === '/' ? LOGIN_PATH : `${LOGIN_PATH}?para=${encodeURIComponent(wanted)}`;
}

/** Reads what the login page's own address asks for. */
export function tripFromAddress(parameters: URLSearchParams): LoginTrip {
	return { wanted: pathInsideTheApp(parameters.get('para')), isSecondWindow: parameters.get('janela') === '1' };
}

export function rememberTrip(trip: LoginTrip): void {
	try {
		sessionStorage.setItem(STORAGE_KEY, JSON.stringify(trip));
	} catch {
		// Storage blocked: the login still works and ends on the front page.
	}
}

/** The trip under way in this tab, or null. What was stored is checked again. */
export function currentTrip(): LoginTrip | null {
	try {
		const stored = JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? 'null');
		if (stored === null || typeof stored !== 'object') return null;
		return {
			wanted: pathInsideTheApp(typeof stored.wanted === 'string' ? stored.wanted : null),
			isSecondWindow: stored.isSecondWindow === true
		};
	} catch {
		return null;
	}
}

export function forgetTrip(): void {
	try {
		sessionStorage.removeItem(STORAGE_KEY);
	} catch {
		// Nothing was stored either.
	}
}
