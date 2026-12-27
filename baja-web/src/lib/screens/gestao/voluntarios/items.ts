/** What those with a place still have to do, in HR's words. */
import type { components } from '#lib/api/app-api.d.ts';
import { dayLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';

type Schemas = components['schemas'];
export type RoundItems = Schemas['RoundItems'];
export type RoundItem = RoundItems['items'][number];
export type PersonItem = Schemas['PersonItem'];
export type PersonItems = Schemas['PersonItems'];
export type MissingPerson = Schemas['PeopleMissingItems']['items'][number];
export type DocumentState = Schemas['DocumentState'];

/** "12 de 160 já fizeram. Faltam 148, e 3 passaram do prazo, 20/02 às 23:59" */
export function goingLine({ done, missing, late, deadline }: RoundItem): string {
	const total = done + missing;
	const start = `${done} de ${total} já ${done === 1 ? 'fez' : 'fizeram'}.`;
	const until = deadline === null ? 'Sem prazo.' : `Prazo: ${momentLabel(deadline)}.`;
	if (missing === 0) return `${start} ${until}`;
	return `${start} ${missing === 1 ? 'Falta 1' : `Faltam ${missing}`}${late === 0 ? '' : `, ${late} com atraso`}. ${until}`;
}

export const DOCUMENT: Record<DocumentState, { text: string; what: string }> = {
	pendente: { text: 'Falta enviar', what: 'Ainda não foi para a pessoa assinar.' },
	enviado: { text: 'Enviado', what: 'Está com a pessoa, para assinar.' },
	assinado: { text: 'Assinado', what: 'Voltou assinado.' },
	recusado: { text: 'Recusado', what: 'A pessoa não quis assinar.' }
};

/** Where one item of one person stands: "Falta responder. Atrasado: o prazo era 20/02 às 23:59" */
export function standing(item: PersonItem): string {
	const { kind, is_done, is_late, deadline, document } = item;
	if (document !== null && document.state === 'assinado') return `Assinado${document.received_on === null ? '' : `, voltou ${dayLabel(document.received_on)}`}`;
	if (is_done) return { perguntas: 'Respondeu', confirmacao: 'Confirmou', documento: 'Assinado', equipe: 'Feito' }[kind];
	const what = document !== null ? { pendente: 'Falta enviar para assinar', enviado: 'Enviado, falta assinar', recusado: 'Recusou assinar', assinado: '' }[document.state] : { perguntas: 'Falta responder', confirmacao: 'Falta confirmar', documento: 'Falta assinar', equipe: 'Falta' }[kind];
	if (deadline === null) return what;
	return is_late ? `${what}. Atrasado: o prazo era ${momentLabel(deadline)}` : `${what}. Prazo: ${momentLabel(deadline)}`;
}

/** The items on the screen, as they are now. One that is done stays where it is; the others of the person are not added. */
export const updated = (shown: PersonItem[], now: PersonItem[]): PersonItem[] => shown.map((item) => now.find(({ id }) => id === item.id) ?? item);
