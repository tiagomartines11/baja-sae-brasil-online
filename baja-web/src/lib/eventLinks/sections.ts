/** The titles the links of an event's page are under, and where a link leads. */
import type { EventLink } from '#lib/api/types.ts';

/** In the page's order. The words are the API's. */
export const SECTIONS = [
	{ section: 'regulation', title: 'Regulamento' },
	{ section: 'bulletins', title: 'Informativos' },
	{ section: 'almanac', title: 'Almanaque' },
	{ section: 'maps', title: 'Mapas' },
	{ section: 'other', title: 'Outros' }
] as const;

export type Section = (typeof SECTIONS)[number]['section'];

export const titleOf = (section: string) => SECTIONS.find((one) => one.section === section)?.title ?? 'Outros';

/** The sections that have a link, each with its own in the order they came. */
export function linksBySection(links: EventLink[]): { section: Section; title: string; links: EventLink[] }[] {
	return SECTIONS.map(({ section, title }) => ({ section, title, links: links.filter((link) => link.section === section) })).filter(
		(group) => group.links.length > 0
	);
}

/** "https://www.saebrasil.org.br/a.pdf" => "saebrasil.org.br" */
export function siteOf(address: string): string {
	return (URL.parse(address)?.hostname ?? '').replace(/^www\./, '');
}

/** Whether to draw a link. The server checked it already; this is for the day it did not. */
export const isSafe = (address: string) => URL.parse(address)?.protocol === 'https:';
