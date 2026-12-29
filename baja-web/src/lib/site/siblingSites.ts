/**
 * Addresses of the other sites of the same domain (the forum, the judge area, the certificates, the old results site).
 *
 * The app is built once and the same files run in development, staging and
 * production. So the domain cannot be written in the code: it is read from
 * the address the browser is on. On app.baja.local, the forum is
 * forum.baja.local.
 */

import { site as thisSite } from '#site';

const APP_HOST_PREFIX = 'app.';

/** The two parts of the browser's `window.location` this file needs. */
export type PageLocation = Pick<Location, 'protocol' | 'hostname'>;

/** The first part of the host of each one. */
export type SiblingSite = 'forum' | 'juiz' | 'certificado' | 'resultados';

/**
 * The address of a sibling site, without a slash at the end.
 *
 * @param location `window.location`, or null while the page is being built
 */
export function siblingSite(site: SiblingSite, location: PageLocation | null): string {
	if (location?.hostname.startsWith(APP_HOST_PREFIX)) {
		const domain = location.hostname.slice(APP_HOST_PREFIX.length);
		return `${location.protocol}//${site}.${domain}`;
	}
	// No "app." address to read, such as `npm run dev` on localhost.
	return `https://${site}.${thisSite.productionDomain}`;
}
