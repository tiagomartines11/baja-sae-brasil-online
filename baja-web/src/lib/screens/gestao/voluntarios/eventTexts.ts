/** The e-mails of an event, and the texts people accept in it, as HR reads them. */
import type { components } from '#lib/api/app-api.d.ts';
import { counted } from './rounds.ts';

type Schemas = components['schemas'];
export type EventTexts = Schemas['EventTexts'];
export type EventEmail = EventTexts['emails'][number];
export type EventText = EventTexts['texts'][number];
export interface Written {
	subject: string;
	body: string;
}

/** For whom an e-mail is being written: one sign-up by its number, all those of this event, or every event of the program. */
export type EmailScope = number | 'event' | 'program';

/** The choices, only those this person may save. */
export function scopesOf(email: EventEmail, { campaigns, may_decide }: EventTexts): { value: EmailScope; name: string }[] {
	const mine = email.only_program ? [] : campaigns.filter(({ may_change }) => may_change);
	return [
		...(mine.length > 1 && mine.length === campaigns.length ? [{ value: 'event' as const, name: 'Todas as inscrições deste evento' }] : []),
		...mine.map(({ id, name }) => ({ value: id, name: `Só ${name}` })),
		...(may_decide ? [{ value: 'program' as const, name: 'Todos os eventos do programa' }] : [])
	];
}

/** The text that scope sends today. With several sign-ups, the one of the first that has its own. */
export function writtenFor(email: EventEmail, scope: EmailScope): Written {
	const own = scope === 'program' ? undefined : email.own.find(({ campaign }) => scope === 'event' || campaign === scope);
	const { subject, body } = own ?? email.program ?? { subject: '', body: '' };
	return { subject, body };
}

export const campaignsOf = (scope: EmailScope, { campaigns }: EventTexts): number[] => (scope === 'program' ? [] : scope === 'event' ? campaigns.map(({ id }) => id) : [scope]);

/** Which text people get, for the list. */
export function emailLine({ only_program, program, own }: EventEmail, { campaigns }: EventTexts): string {
	if (only_program) return program === null ? 'Falta escrever.' : 'O mesmo em todos os eventos.';
	if (own.length === campaigns.length) return 'Próprio deste evento.';
	const rest = program === null ? 'falta escrever' : 'o do programa, igual em todos os eventos';
	return own.length === 0 ? `${rest[0].toUpperCase()}${rest.slice(1)}.` : `Próprio em ${own.map(({ campaign }) => campaigns.find(({ id }) => id === campaign)?.name).join(' e ')}. Nas outras inscrições, ${rest}.`;
}

export const acceptedLine = ({ accepted_by }: Pick<EventText, 'accepted_by'>): string => (accepted_by === 0 ? 'Ninguém leu ou aceitou esta versão ainda.' : `${counted(accepted_by, 'pessoa já leu ou aceitou', 'pessoas já leram ou aceitaram')} esta versão.`);

/** Puts "{nome}" where the cursor is. A link gets the spaces it needs to stand alone: the server refuses "aqui:{link}." */
export function inserted(text: string, field: string, from: number, to: number): string {
	const [before, after] = [text.slice(0, from), text.slice(to)];
	const isLink = field.startsWith('link');
	const space = (glued: boolean) => (isLink && glued ? ' ' : '');
	return `${before}${space(/[^ \n]$/.test(before))}{${field}}${space(/^[^ \n]/.test(after))}${after}`;
}
