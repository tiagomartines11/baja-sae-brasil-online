/**
 * Which of its faces the front page shows. Kept apart from the page itself so
 * that each case can be tested.
 */
import type { HomeAnswer } from '#lib/api/appClient.ts';
import type { ApiError } from '#lib/api/client.ts';
import type { ListGroup } from '#lib/components/GroupedList.svelte';

export type HomeView =
	| { kind: 'loading' }
	/** Nobody is logged in. */
	| { kind: 'visitor' }
	/** Logged in, with no role in any event: most volunteers. Normal, not an error. */
	| { kind: 'noRoles' }
	/** The address names an event the person has no role in (or that does not exist). */
	| { kind: 'noAccess' }
	| { kind: 'failed'; message: string }
	/** The links of an event. The list may be empty: a queue manager, for instance. */
	| { kind: 'event'; home: HomeAnswer & { event: NonNullable<HomeAnswer['event']> } };

export function homeView(
	status: 'loading' | 'loggedIn' | 'loggedOut' | 'unavailable',
	home: HomeAnswer | null,
	error: ApiError | null
): HomeView {
	if (status === 'loggedOut') return { kind: 'visitor' };
	if (status === 'unavailable') return { kind: 'failed', message: 'Sem conexão com o servidor. Verifique sua internet e tente de novo.' };
	if (status === 'loading') return { kind: 'loading' };
	if (error !== null) return error.code === 'forbidden' ? { kind: 'noAccess' } : { kind: 'failed', message: error.message };
	if (home === null) return { kind: 'loading' };
	if (home.event === null) return { kind: 'noRoles' };
	return { kind: 'event', home: { ...home, event: home.event } };
}

/** An event in a list or a menu. A test event says so. */
export const eventLabel = ({ title, test }: { title: string; test: boolean }): string => (test ? `${title} (teste)` : title);

/** The events under their years, for the menu. They arrive newest first. */
export function eventGroups(events: HomeAnswer['events']): ListGroup[] {
	const groups: ListGroup[] = [];
	for (const event of events) {
		const title = String(event.year);
		let group = groups.find((candidate) => candidate.title === title);
		if (!group) groups.push((group = { title, entries: [] }));
		group.entries.push({ value: event.id, label: eventLabel(event) });
	}
	return groups;
}
