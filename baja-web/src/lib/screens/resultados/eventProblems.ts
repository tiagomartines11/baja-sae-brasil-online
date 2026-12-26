/**
 * What to tell a visitor whose address names an event this site cannot show.
 */
import type { EventAnswer } from '#lib/api/types.ts';
import type { SiteSettings } from '#lib/sites/settings.ts';

export interface EventProblem {
	kind: 'info' | 'danger';
	title: string;
	text: string;
	/** Where to look instead. */
	links: { label: string; address: string }[];
}

type Site = Pick<SiteSettings, 'name' | 'program' | 'otherSites' | 'refusesOtherPrograms' | 'fallbackEventId'>;

/** The event could not be loaded, for a reason that has nothing to do with the event. */
export function eventNotLoaded(eventId: string, message: string): EventProblem {
	return { kind: 'danger', title: `Não foi possível abrir o evento ${eventId}`, text: message, links: [] };
}

/**
 * The API says there is no such event.
 *
 * Baja's address knows every program's events, so there it exists nowhere. The
 * others know only their own: the event may be on another site, and we cannot
 * tell which. So the message offers them.
 */
export function unknownEvent(eventId: string, site: Site): EventProblem {
	const problem = eventNotLoaded(eventId, `Este evento não existe. Confira o código, por exemplo ${site.fallbackEventId}.`);
	if (!site.refusesOtherPrograms) return problem;
	return {
		...problem,
		text: `Este evento não existe no site ${site.name}. Se for de outra competição, procure no site dela:`,
		links: Object.values(site.otherSites).map(({ name, address }) => ({ label: name, address: `${address}?evt=${eventId}` }))
	};
}

/** The message for another program's event, or null when the event is this site's. */
export function eventOfAnotherProgram({ event }: EventAnswer, site: Site): EventProblem | null {
	const program = event.program?.site;
	if (program === undefined || program === site.program) return null;
	const other = site.otherSites[program];
	if (!other) return { kind: 'info', title: 'Este evento é de outra competição', text: `Ele não faz parte dos eventos ${site.name}.`, links: [] };
	return {
		kind: 'info',
		title: `Este evento é da competição ${other.name}`,
		text: 'Os resultados estão no site dela:',
		links: [{ label: other.name, address: `${other.address}?evt=${event.id}` }]
	};
}
