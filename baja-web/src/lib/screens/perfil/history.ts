/** The history of a person, one block for each event with everything they did there. */
import type { CardOf } from './cards.ts';

export type Fact = CardOf<'history'>['data']['facts'][number];

type Named = { event: string | null; event_code: string | null; year: number; activity: string };
/** The code of the event, or the name and year of one that is not in our list. */
export const eventKey = (fact: Omit<Named, 'activity'>) => fact.event_code ?? `${fact.event}|${fact.year}`;
/** "Nacional 2026": the year, when the name does not say it. */
export const eventName = ({ event, year }: Pick<Named, 'event' | 'year'>) => (event === null ? `Evento de ${year}` : event.includes(String(year)) ? event : `${event} ${year}`);

/**
 * The events in the order they came in, the newest first. In each, the
 * activities by name: a corrected line is a new one for the server, and must
 * not go to another place because of that.
 */
export function byEvent<Item extends Named>(facts: Item[]): { key: string; name: string; facts: Item[] }[] {
	const blocks = new Map<string, { key: string; name: string; facts: Item[] }>();
	for (const fact of facts) {
		const key = eventKey(fact);
		const block = blocks.get(key) ?? { key, name: eventName(fact), facts: [] };
		block.facts.push(fact);
		blocks.set(key, block);
	}
	for (const { facts } of blocks.values()) facts.sort((a, b) => a.activity.localeCompare(b.activity, 'pt-BR'));
	return [...blocks.values()];
}
