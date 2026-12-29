import type { SiblingSite } from '#lib/site/siblingSites.ts';

/**
 * What one site says about itself.
 *
 * The same code is built once for each competition's site. Everything that
 * differs between them is in one file of this folder (baja.ts, formula.ts), a
 * file of colours (looks/) and a folder of images (static-<id>/). Components
 * read it as `site`, from '#site':
 *
 *     import { site } from '#site';
 *
 * The build decides which file '#site' is (vite.config.ts), so a site's files
 * hold its own settings only, and the first page the browser receives already
 * has the right name, logo and colours.
 *
 * docs/program-sites.md says how to add a site.
 */
export interface SiteSettings {
	/** Short name, for folders and for what the browser stores: "baja". */
	id: string;
	/** As the public knows it: "Baja SAE BRASIL". Ends every page's title. */
	name: string;
	/** As people call it in a sentence: "Baja". */
	shortName: string;
	/** The site's program in the database, at the top of the tree. Its address must give the same one in nginx (00-sites.conf.template). */
	program: string;
	/**
	 * Which pages it has:
	 *   app       everything, with login: src/routes/
	 *   results   the results only, as the front page: src/routes-results/
	 */
	pages: 'app' | 'results';
	/** The path of its results page. */
	resultsPath: string;
	/** The page of a queue, without what comes after "?". The queues are in Baja's app, for every program. */
	queuePath: string;
	/** The links in the bar, in order. */
	sections: SiteSection[];
	/** The links that are only in the menu's panel, at every width, in order. */
	menuLinks: SiteSection[];
	/** Where the forum and the judge area are, for `npm run dev` on localhost. Elsewhere the page's own address says it (siblingSites.ts). */
	productionDomain: string;

	/** The file of looks/ with its brand and action colours. */
	look: string;
	/** The logo at the left of the bar, 48px tall: one file for each theme (they may be the same). */
	logo: { dark: string; light: string; width: number };
	/** The theme of somebody who has not chosen one. "system" follows their device. */
	defaultTheme: 'system' | 'dark' | 'light';

	/** The event opened when the address names none and the list of events did not load. Also the example in messages. */
	fallbackEventId: string;
	/** The types of event that are a stage of the year: "Sul" is shown as "Etapa Sul". */
	regionalStages: string[];
	/** How the id of an overall result ends: 26BR_GER. A competition with classes has one for each. */
	overallEndings: string[];
	/** Other programs' sites, by program, for an event opened on the wrong one. nginx knows the address behind each /ir/. */
	otherSites: Record<string, { name: string; address: string }>;
	/** Whether the results API at this address refuses another program's event. Only Baja's opens them all. */
	refusesOtherPrograms: boolean;

	/** Shown on every page while the site is a demonstration. Null when it is the real thing. */
	demonstration: { label: string; text: string } | null;
}

export interface SiteSection {
	label: string;
	/**
	 * A path of this site; or "/ir/...", which nginx sends on to another one;
	 * or a site beside this one (app.<domain> has forum.<domain>), and maybe a
	 * page of it ("/overlay.php").
	 */
	address: string | { siblingSite: SiblingSite; path?: string };
}
