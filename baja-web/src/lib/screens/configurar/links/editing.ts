/** What the buttons of the links screen do to the list. Nothing here is saved. */
import { SECTIONS, type Section } from '#lib/eventLinks/sections.ts';
import type { StoredLink } from './linksApi.ts';

/** A link on the screen. The key tells two apart while their names are being typed. */
export interface EditedLink extends StoredLink {
	key: number;
}

/** In the page's order: by section, and in each one as they are. */
export function inOrder<Link extends { section: Section }>(links: Link[]): Link[] {
	return SECTIONS.flatMap(({ section }) => links.filter((link) => link.section === section));
}

/** One place up (-1) or down (1) in its section. At the end of it, nothing changes. */
export function move(links: EditedLink[], key: number, by: -1 | 1): EditedLink[] {
	const link = links.find((one) => one.key === key);
	const own = links.filter((one) => one.section === link?.section);
	const other = own[own.findIndex((one) => one.key === key) + by];
	if (!link || !other) return links;
	return links.map((one) => (one === link ? other : one === other ? link : one));
}

/** Changes a link. In another section it goes to the end. */
export function change(links: EditedLink[], key: number, changes: Partial<StoredLink>): EditedLink[] {
	const old = links.find((one) => one.key === key);
	if (!old) return links;
	const link = { ...old, ...changes };
	if (link.section === old.section) return links.map((one) => (one === old ? link : one));
	return inOrder([...links.filter((one) => one !== old), link]);
}

/** As it is sent: without the keys, and without the spaces around what was typed. */
export function toSend(links: EditedLink[]): StoredLink[] {
	return links.map(({ section, name, address, visible }) => ({ section, name: name.trim(), address: address.trim(), visible }));
}

export const sameLinks = (a: StoredLink[], b: StoredLink[]) =>
	a.length === b.length &&
	a.every((link, place) => {
		const other = b[place];
		return link.section === other.section && link.name === other.name && link.address === other.address && link.visible === other.visible;
	});
