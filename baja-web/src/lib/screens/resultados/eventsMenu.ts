/**
 * The list of events a visitor can switch to, grouped by year.
 */
import type { EventListEntry } from '#lib/api/types.ts';

export interface EventMenuEntry {
	eventId: string;
	label: string;
}

export interface EventMenuYear {
	year: number;
	entries: EventMenuEntry[];
}

/**
 * Short name of an event inside its year: "Nacional", "Etapa Sul"...
 * The year is the group's title, so it is not repeated here.
 *
 * @param regionalStages the types that are a stage of the year, on this site (src/lib/sites/)
 */
export function shortEventLabel(eventType: string, regionalStages: string[]): string {
	return regionalStages.includes(eventType) ? `Etapa ${eventType}` : eventType;
}

/** Groups the listed events by year, keeping the API's order (newest first). */
export function buildEventsMenu(events: EventListEntry[], regionalStages: string[]): EventMenuYear[] {
	const years: EventMenuYear[] = [];
	for (const entry of events) {
		if (!entry.event.listed) continue;
		let yearGroup = years.find((candidate) => candidate.year === entry.event.year);
		if (!yearGroup) {
			yearGroup = { year: entry.event.year, entries: [] };
			years.push(yearGroup);
		}
		yearGroup.entries.push({ eventId: entry.event.id, label: shortEventLabel(entry.event.type, regionalStages) });
	}
	return years;
}

/**
 * The event to open when the address names none: the one the organisers
 * marked as the site's default, else the newest. Null when the site has no
 * events yet.
 */
export function defaultEventId(events: EventListEntry[]): string | null {
	const markedDefault = events.find((entry) => entry.status.default_event);
	return (markedDefault ?? events[0])?.event.id ?? null;
}
