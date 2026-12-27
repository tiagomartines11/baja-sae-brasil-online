/**
 * Addresses of the other sites of the same domain (the forum, the judge area).
 *
 * The app is built once and the same files run in development, staging and
 * production. So the domain cannot be written in the code: it is read from
 * the address the browser is on. On app.baja.local, the forum is
 * forum.baja.local.
 */

/** Used where there is no "app." address to read, such as `npm run dev` on localhost. */
const PRODUCTION_DOMAIN = 'bajasaebrasil.net';

const APP_HOST_PREFIX = 'app.';

/** The two parts of the browser's `window.location` this file needs. */
export type PageLocation = Pick<Location, 'protocol' | 'hostname'>;

/**
 * The address of a sibling site, without a slash at the end.
 *
 * @param site the first part of its host: "forum" or "juiz"
 * @param location `window.location`, or null while the page is being built
 */
export function siblingSite(site: 'forum' | 'juiz', location: PageLocation | null): string {
	if (location?.hostname.startsWith(APP_HOST_PREFIX)) {
		const domain = location.hostname.slice(APP_HOST_PREFIX.length);
		return `${location.protocol}//${site}.${domain}`;
	}
	return `https://${site}.${PRODUCTION_DOMAIN}`;
}
