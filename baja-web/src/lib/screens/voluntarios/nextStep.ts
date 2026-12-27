/**
 * What /voluntarios says to somebody we know: where they stand, and the one
 * thing to do now.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { momentLabel } from './dates.ts';

export type Overview = components['schemas']['VolunteerOverview'];
export type OpenEvent = Overview['open_events'][number];
export type Me = NonNullable<Overview['me']>;
export type Registration = Me['registration'];
export type Signup = components['schemas']['VolunteerSignup'];
export type SignupPart = Signup['parts'][number];

export const VOLUNTEER_PATH = '/voluntarios';
export const REGISTRATION_PATH = '/voluntarios/cadastro';
export const signupPath = (eventCode: string) => `/voluntarios/inscricao?evento=${encodeURIComponent(eventCode)}`;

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

/** Null when there is nothing for the person to do now. */
export function nextStep({ registration, signups }: Me, openEvents: OpenEvent[]): NextStep | null {
	if (registration?.state === 'recusado') return null;
	const register = (label: string, reason: string) => ({ label, reason, address: REGISTRATION_PATH });
	if (registration?.state === 'falta_informacao') return register('Completar meu cadastro', 'Corrija o que pedimos e envie de novo.');
	if (!maySignUp(registration)) return register('Fazer meu cadastro', 'Pedimos só o que falta no seu perfil. Você faz uma vez, e vale para todos os anos.');
	// They got a place. The result's e-mail sends them here to say whether they will come.
	const chosen = signups.find((signup) => signup.parts.some((part) => part.confirm !== null));
	if (chosen !== undefined) {
		return { label: `Confirmar minha vaga: ${chosen.event.name}`, reason: 'Você tem uma vaga. Confirme que vai, ou avise se não puder ir.', address: signupPath(chosen.event.code) };
	}
	const signupOf = (event: OpenEvent) => signups.find((signup) => signup.event.code === event.code);
	for (const event of openEvents) {
		const signup = signupOf(event);
		const address = signupPath(event.code);
		if (signup === undefined) return { label: `Fazer minha inscrição: ${event.name}`, reason: 'Diga do que quer participar e quando pode.', address };
		if (signup.state === 'draft') return { label: `Continuar minha inscrição: ${event.name}`, reason: 'Você já começou. O que preencheu está salvo.', address };
		if (signup.has_unsent_changes && signup.state === 'sent') {
			return { label: `Ver minha inscrição: ${event.name}`, reason: 'Você mudou respostas e ainda não enviou as mudanças.', address };
		}
	}
	// On file from past years, and nothing to sign up for: they may confirm it already.
	if (!isRegistrationDone(registration)) return register('Conferir meu cadastro', 'Já temos os seus dados de outros anos. Confira e envie: é uma vez só.');
	return null;
}

/** When there is nothing to do now. */
export const nothingToDo = ({ signups }: Me, openEvents: OpenEvent[]) =>
	openEvents.length === 0 && signups.length === 0 ? 'Nenhuma inscrição aberta agora. Quando abrir, ela aparece aqui.' : 'Tudo certo. Você não precisa fazer nada agora.';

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
