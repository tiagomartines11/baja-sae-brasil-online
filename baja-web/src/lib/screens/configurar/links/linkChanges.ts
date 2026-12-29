/** What changed between two lists of links, in sentences. */
import { SECTIONS, titleOf } from '#lib/eventLinks/sections.ts';
import type { StoredLink } from './linksApi.ts';

const quoted = (link: StoredLink) => `“${link.name}”`;
const hidden = (link: StoredLink) => (link.visible ? '' : ', oculto');

/**
 * Which link of the list after is which of the one before. Links have no
 * number of their own, so: the same in everything, then the same address, then
 * the same name.
 */
function pairs(before: StoredLink[], after: StoredLink[]): Map<StoredLink, StoredLink> {
	const found = new Map<StoredLink, StoredLink>();
	const taken = new Set<StoredLink>();
	const rules: ((a: StoredLink, b: StoredLink) => boolean)[] = [
		(a, b) => a.section === b.section && a.name === b.name && a.address === b.address,
		(a, b) => a.address === b.address,
		(a, b) => a.name === b.name
	];
	for (const isSame of rules) {
		for (const link of after) {
			if (found.has(link)) continue;
			const old = before.find((one) => !taken.has(one) && isSame(one, link));
			if (!old) continue;
			found.set(link, old);
			taken.add(old);
		}
	}
	return found;
}

export function linkChanges(before: StoredLink[], after: StoredLink[]): string[] {
	const oldOf = pairs(before, after);
	const kept = new Set(oldOf.values());
	const changes = before.filter((link) => !kept.has(link)).map((link) => `Saiu de ${titleOf(link.section)}: ${quoted(link)}, ${link.address}`);
	for (const link of after) {
		const old = oldOf.get(link);
		if (!old) {
			changes.push(`Entrou em ${titleOf(link.section)}: ${quoted(link)}, ${link.address}${hidden(link)}`);
			continue;
		}
		if (old.name !== link.name) changes.push(`Mudou o nome: ${quoted(old)} → ${quoted(link)}`);
		if (old.address !== link.address) changes.push(`Mudou o endereço de ${quoted(link)}: ${old.address} → ${link.address}`);
		if (old.section !== link.section) changes.push(`${quoted(link)} foi de ${titleOf(old.section)} para ${titleOf(link.section)}`);
		if (old.visible !== link.visible) changes.push(`${quoted(link)} ${link.visible ? 'passa a aparecer na página' : 'deixa de aparecer na página'}`);
	}
	for (const { section, title } of SECTIONS) {
		// Only those that were in this section before and still are.
		const now = after.filter((link) => link.section === section && oldOf.get(link)?.section === section);
		const places = now.map((link) => before.indexOf(oldOf.get(link)!));
		if (places.some((place, index) => index > 0 && place < places[index - 1])) {
			changes.push(`Nova ordem em ${title}: ${now.map(quoted).join(', ')}`);
		}
	}
	return changes;
}
