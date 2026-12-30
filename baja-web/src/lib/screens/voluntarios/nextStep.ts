/**
 * What /voluntarios says to somebody we know: where they stand, what to do
 * first, and what each open event has for them.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { activitiesPath, isWaitingForThem } from './activities.ts';
import { dayLabel, momentLabel } from './dates.ts';

export type Overview = components['schemas']['VolunteerOverview'];
export type OpenEvent = Overview['open_events'][number];
export type Me = NonNullable<Overview['me']>;
export type Registration = Me['registration'];
export type Signup = components['schemas']['VolunteerSignup'];
export type SignupPart = Signup['parts'][number];
export type ToDo = SignupPart['to_do'][number];

export const VOLUNTEER_PATH = '/voluntarios';
export const REGISTRATION_PATH = '/voluntarios/cadastro';
export const signupPath = (eventCode: string) => `/voluntarios/inscricao?evento=${encodeURIComponent(eventCode)}`;

/** The questions of one item: the diet, the shirt. */
export const itemPath = (event: string, part: string, item: string) => `/voluntarios/resposta?evento=${encodeURIComponent(event)}&parte=${encodeURIComponent(part)}&item=${encodeURIComponent(item)}`;

export interface NextStep {
	/** On the button. */
	label: string;
	/** Why, in one sentence. */
	reason: string;
	address: string;
}

/** Has the person sent it, with nothing asked of them since? */
export function isRegistrationDone(registration: Registration): boolean {
	return registration !== null && registration.sent_at !== null && (registration.state === 'em_analise' || registration.state === 'aprovado');
}

/** They asked to be a volunteer, or HR has them on file, and HR did not refuse. What is missing is asked with the sign-up. */
export function maySignUp(registration: Registration): boolean {
	return registration !== null && registration.state !== 'rascunho' && registration.state !== 'recusado';
}

/** The button of an open event's card. The event's name is not on it: the page says it to a screen reader. */
export interface EventStep {
	label: string;
	/** Above the button. */
	note: string | null;
}

/** Null: nothing to do about this event now, or the registration does not let them sign up yet. */
export function eventStep({ code }: Pick<OpenEvent, 'code'>, { registration, signups }: Pick<Me, 'registration' | 'signups'>): EventStep | null {
	if (!maySignUp(registration)) return null;
	const signup = signups.find(({ event }) => event.code === code);
	if (signup === undefined) return { label: 'Fazer minha inscrição', note: null };
	if (signup.state === 'draft') return { label: 'Continuar minha inscrição', note: 'Você já começou. O que preencheu está salvo.' };
	if (signup.state === 'sent' && signup.has_unsent_changes) return { label: 'Ver minha inscrição', note: 'Você mudou respostas e ainda não enviou as mudanças.' };
	return null;
}

/** The open events they have not signed up for: never, or only in a draft. */
export const notSignedUp = (openEvents: OpenEvent[], signups: Signup[]): OpenEvent[] =>
	openEvents.filter(({ code }) => !signups.some(({ event, state }) => event.code === code && state !== 'draft'));

/**
 * The big button, above everything else. It is never about choosing an open
 * event: each of them has its own (eventStep), or a person with two would
 * think that there is only one. Null when there is no such thing to do.
 */
export function nextStep({ registration, signups }: Me, openEvents: OpenEvent[]): NextStep | null {
	if (registration?.state === 'recusado') return null;
	const register = (label: string, reason: string) => ({ label, reason, address: REGISTRATION_PATH });
	if (registration?.state === 'falta_informacao') return register('Completar meu cadastro', 'Corrija o que pedimos e envie de novo.');
	if (!maySignUp(registration)) return register('Fazer meu cadastro', 'Pedimos só o que falta no seu perfil. Você faz uma vez, e vale para todos os anos.');
	// What they do at the event. Before the place alone: answering this confirms the place too.
	for (const { event, parts } of signups) {
		const told = parts.find(({ activities }) => isWaitingForThem(activities));
		if (told !== undefined) {
			const reason = told.activities?.has_changed ? 'O que você faz no evento mudou. Confira e responda.' : 'Já sabemos o que você faz no evento. Confira e responda.';
			return { label: `Ver minhas atividades: ${event.name}`, reason, address: activitiesPath(event.code, told.code) };
		}
	}
	// They got a place. The result's e-mail sends them here to say whether they will come.
	const chosen = signups.find((signup) => signup.parts.some((part) => part.confirm !== null));
	if (chosen !== undefined) {
		return { label: `Confirmar minha vaga: ${chosen.event.name}`, reason: 'Você tem uma vaga. Confirme que vai, ou avise se não puder ir.', address: signupPath(chosen.event.code) };
	}
	for (const { event, parts } of signups) {
		const missing = parts.flatMap(({ to_do }) => to_do.filter(isTheirs)).map(({ name }) => name);
		if (missing.length > 0) return { label: `Ver o que falta: ${event.name}`, reason: `Falta: ${missing.join(', ')}.`, address: signupPath(event.code) };
	}
	// On file from past years, and nothing to sign up for: they may confirm it already.
	// With something to sign up for, the sign-up asks for what is missing.
	if (!isRegistrationDone(registration) && !openEvents.some((event) => eventStep(event, { registration, signups }) !== null)) return register('Conferir meu cadastro', 'Já temos os seus dados de outros anos. Confira e envie: é uma vez só.');
	return null;
}

/** Said when there is nothing to do now. Null: the page says already what there is, above or in the cards of the events. */
export const nothingToDo = (me: Me, openEvents: OpenEvent[]): string | null =>
	me.cpf_asked_again || me.photo_removed !== null || openEvents.some((event) => eventStep(event, me) !== null) ? null : openEvents.length === 0 && me.signups.length === 0 ? 'Nenhuma inscrição aberta agora. Quando abrir, ela aparece aqui.' : 'Tudo certo. Você não precisa fazer nada agora.';

/** The link to a sign-up. Closed, the answers cannot change, and leaving is still possible. */
export function signupLinkText({ state, is_open }: Signup): string {
	if (is_open) return 'Ver ou mudar minha inscrição';
	return state === 'withdrawn' ? 'Ver minha inscrição' : 'Ver minha inscrição ou desistir';
}

/** What the state of a registration means to the person. */
export function registrationText(registration: Registration): string | null {
	switch (registration?.state) {
		case 'em_analise':
			return registration.sent_at === null ? null : 'Recebemos o seu cadastro. Avisamos por e-mail quando houver resposta.';
		case 'aprovado':
			return 'O seu cadastro está aprovado.';
		case 'falta_informacao':
			return 'Olhamos o seu cadastro e precisamos de uma informação.';
		case 'recusado':
			return 'O seu cadastro não foi aprovado.';
		default:
			return null;
	}
}

/** One sentence under the state of a part of the event. The state's own name comes from the server. */
export function partText(part: SignupPart): string | null {
	switch (part.state) {
		case 'inscrito':
			return 'O resultado ainda não saiu.';
		case 'selecionado':
			return `Você tem uma vaga. ${toConfirm(part)}`.trim();
		case 'confirmado':
			return 'Você confirmou a sua participação.';
		case 'nao_elegivel':
			return part.explanation;
		case 'lista_de_espera':
			return 'Ainda há chance: abrem vagas até os últimos dias. Se uma for sua, escrevemos para você.';
		case 'recusado':
			return part.contact === null ? null : `Se tiver dúvidas, escreva para ${part.contact}.`;
		default:
			return null;
	}
}

/** They have a place in it: leaving gives it up. */
export const hasPlace = (part: SignupPart) => part.state === 'selecionado' || part.state === 'confirmado';

function toConfirm({ confirm }: SignupPart): string {
	if (confirm === null) return '';
	if (confirm.deadline === null) return 'Falta confirmar.';
	const deadline = momentLabel(confirm.deadline);
	return confirm.is_late ? `O prazo para confirmar era ${deadline}, mas você ainda pode confirmar.` : `Confirme até ${deadline}.`;
}

// ---- What they still have to do --------------------------------------------

/** Can they do it now? A document only once it was sent to them. */
export const isTheirs = ({ kind, is_done, document }: ToDo): boolean => !is_done && (kind === 'questions' || document?.state === 'enviado');

/** Under the name of an item: where it stands, and until when. */
export function toDoText({ kind, is_done, is_late, deadline, document }: ToDo): string {
	if (kind === 'questions' && is_done) return 'Respondido.';
	if (document?.state === 'assinado') return document.received_on === null ? 'Assinado.' : `Assinado. Recebemos ${dayLabel(document.received_on)}.`;
	if (document?.state === 'recusado') return 'Está como recusado. Se não for isso, escreva para nós.';
	if (document?.state === 'pendente') return 'Vamos enviar o documento para você assinar.';
	const verb = kind === 'questions' ? 'responder' : 'assinar';
	if (deadline === null) return `Falta ${verb}.`;
	return is_late ? `O prazo para ${verb} era ${momentLabel(deadline)}, mas você ainda pode.` : `Falta ${verb}, até ${momentLabel(deadline)}.`;
}
