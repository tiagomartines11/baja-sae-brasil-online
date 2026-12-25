/**
 * The site's main sections, shown in the bar at the top of every page, and
 * the addresses the bar links to.
 */

export interface SiteLink {
	label: string;
	/** A path of this site ("/resultados") or a full address of another one. */
	address: string;
	/** True when the address belongs to another site (the forum). */
	isAnotherSite: boolean;
}

/** Where the results page lives. */
export const RESULTS_PATH = '/resultados';

/** The front page. It does not exist yet: for now it sends visitors to the results. */
export const FRONT_PAGE_PATH = '/';

/**
 * The sections, in the order the bar shows them.
 *
 * @param forumSite the forum's address on this domain (see siblingSites.ts)
 */
export function siteLinks(forumSite: string): SiteLink[] {
	return [
		{ label: 'Início', address: FRONT_PAGE_PATH, isAnotherSite: false },
		{ label: 'Resultados', address: RESULTS_PATH, isAnotherSite: false },
		{ label: 'Fórum', address: forumSite, isAnotherSite: true }
	];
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

/**
 * Where the front page sends the visitor while it does not exist: the
 * results page, keeping what came after "?" in the address. Links to
 * results shared before the results page moved ("/?evt=26BR&r=26BR_GER")
 * keep working that way.
 *
 * @param search the part of the address from "?" on, or "" when there is none
 */
export function addressFrontPageSendsTo(search: string): string {
	return RESULTS_PATH + search;
}
