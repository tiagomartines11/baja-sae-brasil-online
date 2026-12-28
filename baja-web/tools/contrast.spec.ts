/*
 * Can the text be read? Measured for every site, in both themes.
 *
 * The situation: each site may bring its own colours (src/lib/sites/looks/).
 * A blue that looks good in a logo may be unreadable as text on a dark bar,
 * for people with low vision and for everybody in the sun beside a track.
 *
 * "Contrast" is a number from 1 (the same colour) to 21 (black on white). The
 * accessibility rules (WCAG 2, level AA) ask for 4.5 for text, and for 3 for
 * large bold text and for things that are not text, such as a line.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { SITES } from '../src/lib/sites/all.ts';
import type { SiteSettings } from '../src/lib/sites/settings.ts';

type Colour = [red: number, green: number, blue: number, opacity: number];

/** The colour names of a site in one theme, read in the order the page loads the files. */
function colours(site: SiteSettings, theme: 'dark' | 'light'): Map<string, string> {
	const found = new Map<string, string>();
	for (const file of ['src/lib/styles/tokens.css', `src/lib/sites/looks/${site.look}.css`, 'src/lib/styles/base.css']) {
		const css = readFileSync(file, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
		for (const [, selector, rules] of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
			if (!selector.includes(':root') && !new RegExp(`data-theme=['"]${theme}['"]`).test(selector)) continue;
			for (const [, name, value] of rules.matchAll(/--([\w-]+):\s*([^;]+);/g)) found.set(name, value.trim());
		}
	}
	return found;
}

function parse(text: string): Colour {
	const hex = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(text);
	if (hex) return [parseInt(hex[1], 16), parseInt(hex[2], 16), parseInt(hex[3], 16), 1];
	const rgba = /^rgba\((\d+), (\d+), (\d+), ([\d.]+)\)$/.exec(text);
	if (rgba) return [Number(rgba[1]), Number(rgba[2]), Number(rgba[3]), Number(rgba[4])];
	throw new Error(`Not a colour this test understands: ${text}`);
}

/** What is seen when a colour that lets some light through is over another. */
function over(top: Colour, bottom: Colour): Colour {
	const mix = (index: 0 | 1 | 2) => top[index] * top[3] + bottom[index] * (1 - top[3]);
	return [mix(0), mix(1), mix(2), 1];
}

/** WCAG's formula: how much light a colour gives, from 0 to 1. */
function light(colour: Colour): number {
	const [red, green, blue] = colour.slice(0, 3).map((value) => {
		const part = value / 255;
		return part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4;
	});
	return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function contrast(one: Colour, other: Colour): number {
	const [darker, lighter] = [light(one), light(other)].sort((a, b) => a - b);
	return (lighter + 0.05) / (darker + 0.05);
}

/** What is drawn on what. "a over b" is a see-through background a on b. */
const PAIRS: { least: number; of: string; on: string[] }[] = [
	{ least: 4.5, of: 'ink', on: ['bg', 'surface', 'surface-raised', 'surface-sunken', 'row-alternate', 'row-hover', 'action-soft over bg', 'action-soft over surface'] },
	{ least: 4.5, of: 'ink-muted', on: ['bg', 'surface', 'surface-raised', 'surface-sunken', 'row-alternate'] },
	{ least: 4.5, of: 'link', on: ['bg', 'surface', 'info-soft over bg'] },
	// The section you are in, in the menu; "Entrar" under the pointer.
	{ least: 4.5, of: 'action', on: ['surface', 'surface-raised'] },
	// The text of a button.
	{ least: 4.5, of: 'on-action', on: ['action', 'action-hover'] },
	{ least: 4.5, of: 'on-plate', on: ['plate'] },
	// A tournament: the winner's plate, the names of who lost, a pressed car,
	// and the lines of the tree.
	{ least: 4.5, of: 'bg', on: ['ok'] },
	{ least: 4.5, of: 'ink-faint', on: ['surface'] },
	{ least: 4.5, of: 'ink-muted', on: ['action-soft over surface'] },
	{ least: 4.5, of: 'ok', on: ['action-soft over surface'] },
	{ least: 3, of: 'action', on: ['surface-sunken'] },
	// As a label, and as a number in a table.
	{ least: 4.5, of: 'ok', on: ['ok-soft over bg', 'surface', 'row-alternate'] },
	{ least: 4.5, of: 'warn', on: ['warn-soft over bg', 'surface', 'row-alternate'] },
	{ least: 4.5, of: 'danger', on: ['danger-soft over bg'] },
	// The first three places: large, bold numbers.
	{ least: 3, of: 'podium-gold', on: ['surface', 'row-alternate'] },
	{ least: 3, of: 'podium-silver', on: ['surface', 'row-alternate'] },
	{ least: 3, of: 'podium-bronze', on: ['surface', 'row-alternate'] },
	// The outline around what the keyboard is on.
	{ least: 3, of: 'focus', on: ['bg', 'surface'] }
];

/**
 * Pairs that are under the rule and that somebody decided to accept, written
 * as this test reports them: 'ok on ok-soft over bg: 4.21, needs 4.5'. Empty
 * is what we want. If a new colour fails here, correct the colour; add a line
 * only when the people who run the sites agreed to it.
 */
const KNOWN: Record<'dark' | 'light', string[]> = {
	dark: [],
	light: []
};

const cases = SITES.flatMap((site) => (['dark', 'light'] as const).map((theme) => ({ name: site.name, theme, site })));

describe.each(cases)('$name, $theme theme', ({ site, theme }) => {
	const names = colours(site, theme);
	const colour = (name: string): Colour => {
		const value = names.get(name);
		if (value === undefined) throw new Error(`There is no colour named ${name}`);
		const other = /^var\(--([\w-]+)\)$/.exec(value);
		return other ? colour(other[1]) : parse(value);
	};
	const background = (text: string): Colour => {
		const [top, bottom] = text.split(' over ');
		return bottom ? over(colour(top), colour(bottom)) : colour(top);
	};

	it('has enough contrast everywhere, but for what is known', () => {
		const tooLittle = PAIRS.flatMap(({ least, of, on }) =>
			on
				.map((place) => ({ place, value: contrast(colour(of), background(place)) }))
				.filter(({ value }) => value < least)
				.map(({ place, value }) => `${of} on ${place}: ${value.toFixed(2)}, needs ${least}`)
		);
		expect(tooLittle).toEqual(KNOWN[theme]);
	});
});

describe('a look (src/lib/sites/looks/)', () => {
	it.each(SITES)('of $name changes brand and action colours only', (site) => {
		// "Ok", "warning", "error" and gold, silver and bronze mean the same on
		// every site. A look that changed them would change what a table says.
		const css = readFileSync(`src/lib/sites/looks/${site.look}.css`, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
		const changed = [...css.matchAll(/--([\w-]+):/g)].map(([, name]) => name);
		expect(changed.filter((name) => !/^(on-)?action|^brand-/.test(name))).toEqual([]);
	});
});

describe('the contrast formula', () => {
	it('gives the two values everybody knows', () => {
		expect(contrast(parse('#000000'), parse('#ffffff'))).toBeCloseTo(21);
		expect(contrast(parse('#777777'), parse('#777777'))).toBeCloseTo(1);
	});
});
