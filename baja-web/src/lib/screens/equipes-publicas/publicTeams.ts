/**
 * What the public pages of the permanent teams work out (docs/equipes.md,
 * "The public pages"). No drawing and no requests.
 *
 *   /equipes                          every team of this site's program
 *   /equipes?busca=ufx&estado=MG      the filters chosen
 *   /equipe?id=12                     one team
 */
import type { PublicTeam, PublicTeamEvents, PublicTeamInList } from '#lib/api/types.ts';
import { NETWORKS } from '../equipes/forms.ts';
import { search } from '../equipes/registry.ts';

type Parameters = Pick<URLSearchParams, 'get'>;

export const TEAMS_PATH = '/equipes';
export const publicTeamAddress = (id: number) => `/equipe?id=${id}`;

/** Null when the address names no team. */
export function teamIdIn(parameters: Parameters): string | null {
	const id = parameters.get('id') ?? '';
	return /^[1-9][0-9]{0,8}$/.test(id) ? id : null;
}

// ---- One team -------------------------------------------------------------------

/** The school's name, and the campus when the school has more than one: only then does the API say it. */
export const schoolOf = ({ school, campus }: PublicTeam) => (campus === null ? school : `${school}, campus ${campus}`);

export interface CarRow {
	event: PublicTeamEvents['event'];
	number: number;
	name: string;
}

/** One row for each car: a team may bring several to an event. */
export const carRows = (events: PublicTeamEvents[]): CarRow[] => events.flatMap(({ event, cars }) => cars.map((car) => ({ event, ...car })));

/** The team's own links, with their names. The server checked the addresses already; this is for the day it did not. */
export function shownLinks(links: { kind: string; address: string }[]): { label: string; address: string }[] {
	return links
		.filter(({ address }) => ['https:', 'http:'].includes(URL.parse(address)?.protocol ?? ''))
		.map(({ kind, address }) => ({ label: NETWORKS.find(({ id }) => id === kind)?.label ?? 'Site', address }));
}

// ---- The list ---------------------------------------------------------------------

/** The choice of the teams of other countries, among the states. */
export const ABROAD = 'Exterior';

export const stateOf = ({ country, state }: PublicTeam) => (country === 'BR' ? state : ABROAD);

/** Empty: not filtered by it. */
export interface Filters {
	typed: string;
	state: string;
	school: string;
}

const NAMES = { typed: 'busca', state: 'estado', school: 'escola' } as const;

export const filtersIn = (parameters: Parameters): Filters => ({
	typed: parameters.get(NAMES.typed) ?? '',
	state: parameters.get(NAMES.state) ?? '',
	school: parameters.get(NAMES.school) ?? ''
});

/** Where the list is with these filters, so that "back" and a shared link find it the same. */
export function listAddress(filters: Filters): string {
	const chosen = new URLSearchParams();
	for (const field of ['typed', 'state', 'school'] as const) {
		if (filters[field].trim() !== '') chosen.set(NAMES[field], filters[field].trim());
	}
	return chosen.size === 0 ? TEAMS_PATH : `${TEAMS_PATH}?${chosen}`;
}

/** Whether an address is the list with these filters, however it is written: a space is "%20" or "+". */
export const isListAt = ({ pathname, search: query }: { pathname: string; search: string }, filters: Filters) =>
	pathname === TEAMS_PATH && listAddress(filtersIn(new URLSearchParams(query))) === listAddress(filters);

export function filterTeams(teams: PublicTeamInList[], { typed, state, school }: Filters): PublicTeamInList[] {
	const inPlace = teams.filter((team) => (state === '' || stateOf(team) === state) && (school === '' || team.school === school));
	return search(inPlace, typed, (team) => [team.name, team.short_name, schoolOf(team), team.school_short, team.school_initials, team.city, stateOf(team)].join(' '));
}

const inOrder = (names: (string | null)[]) => [...new Set(names.filter((name) => name !== null))].sort((one, other) => one.localeCompare(other, 'pt-BR'));

/** What each filter offers: only what some team has. The other countries come last. */
export function filterChoices(teams: PublicTeamInList[]): { states: string[]; schools: string[] } {
	const states = inOrder(teams.map(stateOf));
	return {
		states: [...states.filter((state) => state !== ABROAD), ...states.filter((state) => state === ABROAD)],
		schools: inOrder(teams.map(({ school }) => school))
	};
}

/** "159 equipes", or "3 de 159 equipes" with a filter. */
export function countText(shown: number, all: number): string {
	const teams = all === 1 ? 'equipe' : 'equipes';
	return shown === all ? `${all} ${teams}` : `${shown} de ${all} ${teams}`;
}
