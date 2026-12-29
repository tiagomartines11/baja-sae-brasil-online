/**
 * Setting up an event on screen (BAJAAPP-134). An event here is what HR calls
 * one, "Nacional 2028", with its sign-ups ("campaigns" in the API: one for
 * graduates, one for students) and the parts of each ("rounds").
 */
import type { components } from '#lib/api/app-api.d.ts';
import { dayRange } from '#lib/screens/voluntarios/dates.ts';
import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
import { eventState } from './words.ts';

type Schemas = components['schemas'];
export type SetupEvent = Schemas['SetupEvent'];
export type SetupCampaign = SetupEvent['campaigns'][number];

const SETUP_PATH = `${MANAGE_VOLUNTEERS_PATH}/preparar`;
/** @param step "" for the page with everything */
export const setupAddress = (program: string, event: number, step = '') => `${SETUP_PATH}${step === '' ? '' : `/${step}`}?prog=${encodeURIComponent(program)}&evento=${event}`;

/** The one in the address, by any of its sign-ups. Without one, the newest. */
export function chooseSetupEvent(events: SetupEvent[], asked: string | null): SetupEvent | undefined {
	return asked === null ? events[0] : events.find(({ campaigns }) => campaigns.some(({ id }) => String(id) === asked));
}

/** "18 a 21 de março de 2027": the days of the competition or, when there is none, of whatever there is. */
export function eventDays({ campaigns }: SetupEvent): string {
	const all = campaigns.flatMap(({ rounds }) => rounds);
	const present = all.filter(({ kind }) => kind === 'presenca');
	const rounds = present.length > 0 ? present : all;
	if (rounds.length === 0) return 'Sem datas';
	return dayRange(rounds.map(({ from }) => from).sort()[0], rounds.map(({ to }) => to).sort().reverse()[0]);
}

/** What a sign-up says of itself in a list. */
export const campaignLine = (campaign: SetupCampaign, now: Date) => (campaign.state === 'rascunho' ? 'Em preparação. Ninguém vê ainda' : eventState(campaign, now));
