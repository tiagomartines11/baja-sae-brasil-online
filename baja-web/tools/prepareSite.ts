/**
 * Puts together, before SvelteKit starts, the files of one site:
 *
 *   .site/<id>/static/     static/ (every site's) and static-<id>/ (its images)
 *   .site/<id>/app.html    src/app.html with the site's settings filled in
 *
 * Used by vite.config.ts, so it runs for `npm run dev`, the build and the
 * tests. After changing an image or app.html, start `npm run dev` again.
 */
import { cpSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { SITES } from '../src/lib/sites/all.ts';
import type { SiteSettings } from '../src/lib/sites/settings.ts';

export function siteNamed(id: string): SiteSettings {
	const site = SITES.find((candidate) => candidate.id === id);
	if (!site) throw new Error(`SITE=${id}: there is no such site. There are: ${SITES.map(({ id }) => id).join(', ')}`);
	return site;
}

/** Fills in the words between percent signs that start with "site.". Unknown ones are a mistake in the template. */
export function fillTemplate(template: string, site: SiteSettings): string {
	const words: Record<string, string> = {
		id: site.id,
		defaultTheme: site.defaultTheme,
		// For a browser without JavaScript, which cannot ask the device.
		themeWithoutScript: site.defaultTheme === 'light' ? 'light' : 'dark'
	};
	return template.replace(/%site\.(\w+)%/g, (whole, word: string) => {
		if (!(word in words)) throw new Error(`app.html: nothing to put in place of ${whole}`);
		return words[word];
	});
}

/** @returns the folder of static files and the page template, for SvelteKit's settings */
export function prepareSite(site: SiteSettings): { assets: string; appTemplate: string } {
	const folder = `.site/${site.id}`;
	mkdirSync(folder, { recursive: true });
	cpSync('static', `${folder}/static`, { recursive: true });
	cpSync(`static-${site.id}`, `${folder}/static`, { recursive: true });
	writeFileSync(`${folder}/app.html`, fillTemplate(readFileSync('src/app.html', 'utf8'), site));
	return { assets: `${folder}/static`, appTemplate: `${folder}/app.html` };
}
