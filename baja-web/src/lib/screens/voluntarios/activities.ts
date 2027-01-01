/**
 * "Minhas atividades": the words for what somebody does at the event, when,
 * and what changed since they last read it.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { longDayLabel, momentLabel } from './dates.ts';
import type { SignupPart } from './nextStep.ts';

export type Activities = components['schemas']['VolunteerActivities'];
export type WorkDay = Activities['days'][number];
/** A day as it was, or as it is: without the guidance, which has no "before". */
export type PlainDay = components['schemas']['VolunteerDay'];
export type Change = Activities['changes'][number];
export type InShort = NonNullable<SignupPart['activities']>;

export const activitiesPath = (event: string, part: string) => `/voluntarios/atividades?evento=${encodeURIComponent(event)}&parte=${encodeURIComponent(part)}`;

const inWords = new Intl.ListFormat('pt-BR', { type: 'conjunction' });
/** "Projeto, Final e Segurança" */
export const namesOf = (names: string[]): string => inWords.format(names);

/** Each activity with the one at the top above it, when that is another: "Tenda 1 (Segurança)". For texts of one line. */
export const withTops = ({ activities, tops }: Pick<PlainDay, 'activities' | 'tops'>): string[] => activities.map((name, i) => (tops[i] === null ? name : `${name} (${tops[i]})`));

/** "Das 08:00 às 18:00". Null where there are no hours: reports. */
export const hoursOf = ({ from, to }: Pick<PlainDay, 'from' | 'to'>): string | null => (from === null || to === null ? null : `Das ${from} às ${to}`);

/** "quarta-feira, 18 de março". Reports have no day. */
export const titleOf = (day: string | null): string => (day === null ? 'Em qualquer dia, de casa' : longDayLabel(day));

export interface Guidance {
	/** Who uses the same group and note: often several activities under the same one. */
	activities: string[];
	whatsapp: string | null;
	note: string | null;
	/** On which it counts. Empty for reports. */
	days: string[];
}

/** The groups and notes of all the days, each one once: whoever does the same every day, or goes from one tent to another with the same group, reads it one time. */
export function guidanceOf(days: WorkDay[]): Guidance[] {
	const all: Guidance[] = [];
	for (const { day, guidance } of days) {
		for (const one of guidance) {
			let known = all.find(({ whatsapp, note }) => whatsapp === one.whatsapp && note === one.note);
			if (known === undefined) all.push((known = { activities: [], whatsapp: one.whatsapp, note: one.note, days: [] }));
			if (!known.activities.includes(one.activity)) known.activities.push(one.activity);
			if (day !== null && !known.days.includes(day)) known.days.push(day);
		}
	}
	return all;
}

/** One day in a line: "Projeto, das 08:00 às 18:00". */
function inOneLine(day: PlainDay): string {
	const line = ({ from, to, ...what }: Pick<PlainDay, 'from' | 'to' | 'activities' | 'tops'>) => [namesOf(withTops(what)), hoursOf({ from, to })?.replace('Das', 'das')].filter(Boolean).join(', ');
	return [...day.done, ...(day.activities.length > 0 ? [day] : [])].map(line).join('; ');
}

/** What changed on one day: how it was, and how it is now. */
export function changeText({ before, now }: Change): { before: string | null; now: string } {
	const was = before === null ? null : inOneLine(before);
	if (now === null) return { before: was, now: 'Você não tem mais atividade.' };
	return { before: was, now: inOneLine(now) + (now.activities.length === 0 ? '. Depois disso, nada mais.' : '') };
}

/** The days they may say no to: with something still to do. */
export const daysToAnswer = ({ days }: Activities): string[] => days.flatMap(({ day, activities }) => (day === null || activities.length === 0 ? [] : [day]));

/** Where their answer stands. Above the buttons. */
export function answerText({ answer, may_answer, days, deadline, is_late }: Activities): string {
	if (answer?.kind === 'confirmed') return 'Você confirmou. Esperamos você!';
	if (answer?.kind === 'cannot') return 'Você avisou que não pode. O RH vai ver e escreve para você. A sua vaga continua sua.';
	if (days.every(({ activities }) => activities.length === 0)) return 'Não há nada para confirmar agora.';
	if (!may_answer) return 'Já passou: não há mais nada para responder.';
	if (deadline === null) return 'Diga se você pode ir.';
	return is_late ? `O prazo para responder era ${momentLabel(deadline)}, mas você ainda pode.` : `Responda até ${momentLabel(deadline)}.`;
}

/** Nobody answered yet, and an answer is possible. */
export const isWaitingForThem = (activities: InShort | null): boolean => activities !== null && activities.may_answer && activities.answer === null;

/** Under the name of a part of the event, beside the link to the page. */
export function inShortText(activities: InShort): string {
	if (isWaitingForThem(activities)) {
		const what = activities.has_changed ? 'As suas atividades mudaram.' : 'As suas atividades estão prontas.';
		if (activities.deadline === null) return `${what} Falta responder.`;
		return activities.is_late ? `${what} O prazo para responder era ${momentLabel(activities.deadline)}, mas você ainda pode.` : `${what} Responda até ${momentLabel(activities.deadline)}.`;
	}
	if (activities.answer === 'confirmed') return 'Você confirmou as suas atividades.';
	if (activities.answer === 'cannot') return 'Você avisou que não pode em algum dia. O RH vai responder.';
	return 'Veja o que você faz no evento.';
}
