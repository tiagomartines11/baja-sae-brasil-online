/**
 * A new event from a previous one: the arithmetic of its names and dates.
 *
 * EVERY DATE MOVES BY THE SAME NUMBER OF DAYS as the first day of the
 * competition. 364 days are 52 weeks: a competition that began on a Thursday
 * begins on a Thursday, and a deadline on a Tuesday stays on a Tuesday.
 */
import type { components } from '#lib/api/app-api.d.ts';

type Schemas = components['schemas'];
export type EventToCopy = Schemas['EventToCopy'];
export type CampaignToCopy = EventToCopy['campaigns'][number];

const DAY = 86_400_000;
const asDate = (day: string) => new Date(`${day}T12:00:00Z`);

/** "2027-03-18" some days later. What comes after the day ("T23:59") stays. */
export function shifted(when: string, days: number): string {
	return new Date(asDate(when.slice(0, 10)).getTime() + days * DAY).toISOString().slice(0, 10) + when.slice(10);
}
export const daysFrom = (first: string, last: string) => Math.round((asDate(last).getTime() - asDate(first).getTime()) / DAY);

/** The first day of the competition or, with only reports, of the first of them. */
export function firstDay({ campaigns }: EventToCopy): string {
	const all = campaigns.flatMap(({ rounds }) => rounds);
	const present = all.filter(({ kind }) => kind === 'presenca');
	return (present.length > 0 ? present : all).map(({ from }) => from).sort()[0] ?? '';
}

/** The same day of the week about a year later, or as many years as it takes to be in the future. */
export function nextYears(day: string, today: string): string {
	let next = shifted(day, 364);
	while (next <= today) next = shifted(next, 364);
	return next;
}

/** "Nacional 2027, graduados" to "Nacional 2028, graduados". A name without a year stays as it is. */
export const renamed = (name: string, from: string, to: string) => name.replaceAll(from.slice(0, 4), to.slice(0, 4));

/** "3 linhas, 12 lugares" */
export function demandOf(campaigns: CampaignToCopy[]): { lines: number; places: number } {
	const days = campaigns.flatMap(({ rounds }) => rounds.flatMap(({ demand }) => demand));
	return { lines: days.reduce((sum, { lines }) => sum + lines, 0), places: days.reduce((sum, { places }) => sum + places, 0) };
}
