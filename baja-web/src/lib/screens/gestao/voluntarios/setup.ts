/**
 * Setting up an event on screen (BAJAAPP-134). An event here is what HR calls
 * one, "Nacional 2028", with its sign-ups ("campaigns" in the API: one for
 * graduates, one for students) and the parts of each ("rounds").
 */
import type { components } from '#lib/api/app-api.d.ts';
import { dayRange, momentLabel } from '#lib/screens/voluntarios/dates.ts';
import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
import { counted, roundAddress } from './rounds.ts';
import { eventState } from './words.ts';

type Schemas = components['schemas'];
export type SetupEvent = Schemas['SetupEvent'];
export type SetupCampaign = SetupEvent['campaigns'][number];
export type SetupOverview = Schemas['SetupOverview'];
export type SetupStatus = SetupOverview['status'][number];
export type SetupNote = Schemas['SetupNote'];
export type SetupRound = Schemas['SetupRound'];
export type SetupActivity = SetupRound['activities'][number];
export type SetupItem = SetupRound['items'][number];
export type ItemKind = Schemas['RoundItemKind'];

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

/** What sets one sign-up of the event apart from the other: "comissários", of "Nacional 2027, comissários". */
export function partOf(campaign: string, event: string): string {
	const rest = campaign.startsWith(event) ? campaign.slice(event.length).replace(/^[\s,:–-]+/, '') : '';
	return rest === '' ? campaign : rest;
}

/** The page of one part of the event, inside "Preparar". */
export const setupRoundAddress = (program: string, event: number, round: number) => `${setupAddress(program, event, 'parte')}&rodada=${round}`;

/** Where HR solves what a line is about. Null: not on screen yet, only with the event's file. */
export function solvedAt({ about, round }: SetupNote, program: string, event: number): string | null {
	if (about === 'dates') return setupAddress(program, event, 'datas');
	if (about === 'privacy' || about === 'texts' || about === 'emails') return setupAddress(program, event, 'textos');
	if ((about === 'items' || about === 'confirmation') && round !== null) return setupRoundAddress(program, event, round);
	return about === 'notes' && round !== null ? roundAddress(program, round, 'alocacao/grupos') : null;
}

/** What pressing "Abrir as inscrições" does today. */
export function openingLine({ opens_at, closes_at }: Pick<SetupCampaign, 'opens_at' | 'closes_at'>, now: Date): string {
	const until = closes_at === null ? 'Não há data para fechar.' : `Fecham sozinhas em ${momentLabel(closes_at)}.`;
	return opens_at !== null && now < new Date(opens_at) ? `Abrem sozinhas em ${momentLabel(opens_at)}. Até lá ninguém consegue se inscrever. ${until}` : `Abrem agora, assim que você confirmar. ${until}`;
}

/** What closing before the date does. */
export const closingLine = ({ started }: Pick<SetupStatus, 'started'>): string =>
	`Ninguém mais consegue se inscrever. ${started === 0 ? 'Ninguém está no meio de uma inscrição.' : `${counted(started, 'pessoa começou e não enviou: ela não vai', 'pessoas começaram e não enviaram: elas não vão')} mais poder enviar.`} Quem já se inscreveu continua inscrito.`;

export const signedUpLine = ({ signed_up, started }: Pick<SetupStatus, 'signed_up' | 'started'>): string =>
	`${signed_up === 0 ? 'Ninguém se inscreveu ainda' : counted(signed_up, 'pessoa inscrita', 'pessoas inscritas')}${started === 0 ? '' : `. ${counted(started, 'começou e não enviou', 'começaram e não enviaram')}`}.`;

// ---- What a round asks after the selection -----------------------------------

export const ITEM_KIND: Record<ItemKind, { name: string; text: string }> = {
	confirmacao: { name: 'Confirmar presença', text: 'A pessoa diz se vem. A seleção precisa deste item.' },
	perguntas: { name: 'Perguntas', text: 'A pessoa responde a um formulário: restrições alimentares, camiseta.' },
	alocacao: { name: 'Confirmar atividades e dias', text: 'A pessoa confirma o que vai fazer, depois de receber.' },
	documento: { name: 'Documento para assinar', text: 'O RH envia, e marca quando volta assinado.' },
	equipe: { name: 'Marcado pelo RH', text: 'A pessoa não faz nada: hotel reservado, camiseta entregue.' }
};

/** "Até 10/02 às 23:59. Lembretes 7, 3 e 1 dia antes." */
export function deadlineLine({ deadline, reminders }: Pick<SetupItem, 'deadline' | 'reminders'>): string {
	if (deadline === null) return 'Sem prazo.';
	const [year, month, day] = deadline.slice(0, 10).split('-');
	const days = (reminders ?? '').split(',').filter((one) => one !== '');
	const last = days.at(-1);
	const list = days.length > 1 ? `${days.slice(0, -1).join(', ')} e ${last}` : last;
	return `Até ${day}/${month}/${year} às ${deadline.slice(11)}. ${last === undefined ? 'Sem lembretes.' : `Lembretes ${list} ${last === '1' ? 'dia' : 'dias'} antes.`}`;
}

/** "7, 3 e 1", "7,3,1" or "7 3 1", as the API wants it: "7,3,1". Null when blank; undefined when it is not a list of days. */
export function readReminders(typed: string): string | null | undefined {
	const days = typed.split(/[\s,;e]+/).filter((one) => one !== '');
	if (days.length === 0) return null;
	return days.every((one) => /^\d{1,2}$/.test(one)) && days.length <= 10 ? days.map(Number).sort((a, b) => b - a).join(',') : undefined;
}
