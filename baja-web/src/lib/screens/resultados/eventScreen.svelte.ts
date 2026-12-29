/**
 * Which event a page is about, and how it is loaded. For the results page
 * (resultsScreen.svelte.ts) and the event's own page (screens/evento/).
 */
import { ApiError, fetchEvent, fetchEventList } from '#lib/api/client.ts';
import type { EventAnswer, EventListEntry } from '#lib/api/types.ts';
import { site } from '#site';
import { eventNotLoaded, eventOfAnotherProgram, unknownEvent, type EventProblem } from './eventProblems';
import { defaultEventId } from './eventsMenu';

export function isCancelled(cause: unknown): boolean {
	return cause instanceof DOMException && cause.name === 'AbortError';
}

export function messageOf(cause: unknown): string {
	return cause instanceof ApiError ? cause.message : 'Algo inesperado aconteceu ao carregar os resultados.';
}

export class EventScreen {
	/** Every event, for the event menu. Null until loaded. */
	eventList = $state<EventListEntry[] | null>(null);
	/** True when the list could not be loaded; the page then works without the menu. */
	eventListFailed = $state(false);

	event = $state<EventAnswer | null>(null);
	/** Set when the event cannot be shown: it did not load, or belongs to another site. */
	eventError = $state<EventProblem | null>(null);

	/**
	 * The event to show: the one the address names, or else the site's default
	 * event, which we only know once the list of events has loaded (null until
	 * then). If the list cannot be loaded, the fallback of the site's settings
	 * is used so the page still works.
	 */
	eventIdFor(fromAddress: string | null): string | null {
		if (fromAddress) return fromAddress;
		if (this.eventList) return defaultEventId(this.eventList);
		return this.eventListFailed ? site.fallbackEventId : null;
	}

	async loadEventList(abortSignal: AbortSignal): Promise<void> {
		try {
			this.eventList = (await fetchEventList(abortSignal)).events;
		} catch (cause) {
			if (!isCancelled(cause)) this.eventListFailed = true;
		}
	}

	async loadEvent(eventId: string, abortSignal: AbortSignal): Promise<void> {
		this.event = null;
		this.eventError = null;
		try {
			const event = await fetchEvent(eventId, abortSignal);
			this.eventError = eventOfAnotherProgram(event, site);
			if (this.eventError === null) this.event = event;
		} catch (cause) {
			if (isCancelled(cause)) return;
			const eventDoesNotExist = cause instanceof ApiError && cause.httpStatus === 404;
			this.eventError = eventDoesNotExist ? unknownEvent(eventId, site) : eventNotLoaded(eventId, messageOf(cause));
		}
	}
}
