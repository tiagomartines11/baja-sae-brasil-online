/**
 * The site's main sections, shown in the bar at the top of every page, and
 * the addresses the bar links to.
 */

import { site } from '#site';
import type { SiteSection } from '#lib/sites/settings.ts';
import { siblingSite, type PageLocation } from './siblingSites.ts';

export interface SiteLink {
	label: string;
	/** A path of this site ("/resultados") or a full address of another one. */
	address: string;
	/** True when it leads to another site (the forum, the certificates). */
	isAnotherSite: boolean;
}

/** Where the results page lives. */
export const RESULTS_PATH = site.resultsPath;

/** HR's pages about the volunteers. In no menu but that of who may open it. */
export const MANAGE_VOLUNTEERS_PATH = '/gestao/voluntarios';

/** How many people my activity needs, for who leads one. In no menu but theirs. */
export const LEADING_PATH = '/voluntarios/lideranca';

/** What the caterer cooks. In no menu but that of who may read it: the kitchen's role is not HR's. */
export const KITCHEN_PATH = '/gestao/cozinha';

/** The page of one event: its results, its links and the rest. */
export const eventPageAddress = (eventId: string) => `/evento?evt=${encodeURIComponent(eventId)}`;

/** The results of one event. */
export const eventResultsAddress = (eventId: string) => `${RESULTS_PATH}?evt=${encodeURIComponent(eventId)}`;

/** Everything one car did in an event. */
export const carResultsAddress = (eventId: string, carNumber: number) => `${eventResultsAddress(eventId)}&equipe=${carNumber}`;

/** The front page, "Início". */
export const FRONT_PAGE_PATH = '/';

/** The addresses nginx sends on to another site begin like this. */
const ELSEWHERE_PREFIX = '/ir/';

/**
 * The links of the bar or of the menu, from the site's settings (src/lib/sites/).
 *
 * @param location `window.location`, or null while the page is being built
 */
export function siteLinks(sections: SiteSection[], location: PageLocation | null): SiteLink[] {
	return sections.map(({ label, address }) =>
		typeof address === 'string'
			? { label, address, isAnotherSite: address.startsWith(ELSEWHERE_PREFIX) }
			: { label, address: siblingSite(address.siblingSite, location) + (address.path ?? ''), isAnotherSite: true }
	);
}

/** Removes a "/" at the end, so "/resultados/" and "/resultados" compare equal. The front page stays "/". */
function withoutEndingSlash(path: string): string {
	return path.length > 1 && path.endsWith('/') ? path.slice(0, -1) : path;
}

/**
 * Tells whether a link is the section the visitor is in, so the bar can mark it.
 *
 * @param currentPath the path of the page being shown, e.g. "/resultados"
 */
export function isCurrentSection(link: SiteLink, currentPath: string): boolean {
	if (link.isAnotherSite) return false;
	const linkPath = withoutEndingSlash(link.address);
	const path = withoutEndingSlash(currentPath);
	// The front page is only "current" on exactly "/": every path starts with "/".
	if (linkPath === FRONT_PAGE_PATH) return path === FRONT_PAGE_PATH;
	// A section is also current on the pages under it ("/resultados/algo").
	return path === linkPath || path.startsWith(linkPath + '/');
}
