/**
 * The answers of a form while it is on the screen.
 *
 * A field needs things the API does not have, such as a number half typed or
 * a day with no hours yet. So each question has a FieldState, and this file
 * turns it into what the API takes, and back.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { availabilityProblem, describeDay, fromAvailability, toAvailability, type Availability, type DayPlan } from './availability.ts';
import { HIDDEN_ANSWER, holds, type Condition } from './conditions.ts';
import { dayLabel, daysBetween } from './dates.ts';

export type Form = components['schemas']['Form'];
export type Question = components['schemas']['Question'];
export type Section = Form['sections'][number];
export type Agreement = components['schemas']['Agreement'];

export type FieldValue = string | string[] | boolean | null | DayPlan[];

export interface FieldState {
	value: FieldValue;
	/** "I agree that you use this", for a sensitive question only. */
	consent: boolean;
	/** Uses the answer saved before, which the page never gets to see (a CPF, a diet). */
	keepsSaved: boolean;
}

export type FieldStates = Record<string, FieldState>;

/** "Which parts of the event?", when it has only one: it is answered already, and not asked. */
export const isSettled = (question: Question): boolean => question.is_parts && question.required && question.options?.length === 1;

export const questionsOf = (form: Form): Question[] => form.sections.flatMap((section) => section.questions);

// ---- From the API to the screen, and back ----------------------------------

function blankValue(question: Question): FieldValue {
	switch (question.type) {
		case 'varias':
		case 'ordem':
		case 'dias':
		case 'disponibilidade':
			return [];
		case 'sim_nao':
			return null;
		case 'aceite':
			return false;
		default:
			return '';
	}
}

export function fieldStates(form: Form, answers: Record<string, unknown>, kept: string[]): FieldStates {
	return Object.fromEntries(
		questionsOf(form).map((question) => {
			const known = answers[question.code];
			let value = isSettled(question) ? question.options!.map((option) => option.code) : blankValue(question);
			if (known !== undefined && known !== null && !isSettled(question)) {
				if (question.type === 'disponibilidade') value = fromAvailability(known as Availability, daysOf(question));
				else if (question.type === 'numero') value = String(known).replace('.', ',');
				else value = known as FieldValue;
			}
			return [question.code, { value, consent: false, keepsSaved: kept.includes(question.code) }];
		})
	);
}

export const daysOf = (question: Question): string[] =>
	question.first_day === null || question.last_day === null ? [] : daysBetween(question.first_day, question.last_day);

/** "7,5" and "7.5" are the same number. Null when it is not one. */
function readNumber(text: string): number | null {
	return /^-?\d+([.,]\d+)?$/.test(text.trim()) ? Number(text.trim().replace(',', '.')) : null;
}

/** The answer in the API's format, without consent; null when there is none (or not a whole one yet). */
export function plainAnswer(question: Question, state: FieldState): unknown {
	const { value } = state;
	switch (question.type) {
		case 'numero':
			return readNumber(value as string);
		case 'disponibilidade':
			return toAvailability(value as DayPlan[]);
		case 'varias':
		case 'ordem':
		case 'dias':
			return (value as string[]).length === 0 ? null : value;
		case 'aceite':
			return value === true ? true : null;
		case 'sim_nao':
			return value;
		default:
			return (value as string).trim() === '' ? null : value;
	}
}

/** What to send: the shown questions that have an answer. */
export function answersToSend(form: Form, states: FieldStates, errors: Record<string, string> = {}): Record<string, unknown> {
	const answers: Record<string, unknown> = {};
	for (const question of shownSections(form, states, errors).flatMap((section) => section.questions)) {
		const state = states[question.code];
		if (state.keepsSaved) {
			answers[question.code] = { manter: true };
			continue;
		}
		const answer = plainAnswer(question, state);
		if (answer === null) continue;
		answers[question.code] = question.sensitive ? { valor: answer, consentimento: state.consent } : answer;
	}
	return answers;
}

// ---- What is shown ---------------------------------------------------------

export interface ShownSection extends Section {
	/** Its place in the whole form, from 1. It does not change when another section appears. */
	number: number;
}

/**
 * The sections and questions that apply now. A question only looks at the
 * ones before it, so what opens is always below what was touched.
 *
 * @param errors from the server. A question it complains about is shown, even
 *   where the page alone cannot tell whether it applies
 */
export function shownSections(form: Form, states: FieldStates, errors: Record<string, string> = {}): ShownSection[] {
	const given = new Map<string, unknown>();
	const answer = (code: string) => given.get(code) ?? null;
	const shown: ShownSection[] = [];
	form.sections.forEach((section, index) => {
		const ofSection = holds(section.show_if as Condition, answer);
		const questions = section.questions.filter((question) => {
			const applies = ofSection === false ? false : holds(question.show_if as Condition, answer);
			const state = states[question.code];
			const isShown = applies === false ? false : applies === true && ofSection === true ? true : state.keepsSaved || question.code in errors;
			if (isShown) given.set(question.code, state.keepsSaved ? HIDDEN_ANSWER : plainAnswer(question, state));
			return isShown;
		});
		if (questions.length > 0) shown.push({ ...section, questions, number: index + 1 });
	});
	return shown;
}

// ---- One consent for questions in a row ------------------------------------

/**
 * The sensitive questions that share a consent with this one: those beside it,
 * in the same section, with the same text. "Você tem restrição alimentar?" and
 * "Qual?" show the text and the box once, after the last of them.
 *
 * Also the ones that are hidden now: whoever agreed and then ticks "Outra" has
 * agreed about "Qual?" too, because it is the same text. Each answer still goes
 * to the server with its own consent.
 */
export function sharesConsent(form: Form, question: Question): Question[] {
	const beside = form.sections.find((section) => section.questions.some(({ code }) => code === question.code))?.questions ?? [question];
	const isSame = (other: Question | undefined) => other !== undefined && other.sensitive && other.agreement?.id === question.agreement?.id;
	let first = beside.findIndex(({ code }) => code === question.code);
	let last = first;
	while (isSame(beside[first - 1])) first--;
	while (isSame(beside[last + 1])) last++;
	return beside.slice(first, last + 1);
}

/** Where the consent is asked for: after which of the questions on the screen, and for which of them. */
export function consentsAfter(form: Form, states: FieldStates, shown: Question[]): Map<string, Question[]> {
	const asked = new Map<string, Question[]>();
	for (const question of shown.filter(({ sensitive }) => sensitive)) {
		const codes = sharesConsent(form, question).map(({ code }) => code);
		const together = shown.filter(({ code }) => codes.includes(code));
		// An answer we have already came with its consent.
		if (together.some(({ code }) => !states[code].keepsSaved)) asked.set(together[together.length - 1].code, together);
	}
	return asked;
}

/** Answered, and they did not agree yet that we keep it. */
export const lacksConsent = (question: Question, state: FieldState): boolean => question.sensitive && !state.keepsSaved && !state.consent && plainAnswer(question, state) !== null;

// ---- What is wrong ---------------------------------------------------------

const CONSENT_FIRST = 'Para guardar o que você respondeu, marque que concorda. Ou deixe em branco.';

/**
 * What the page itself can say about an answer, or null. Everything else is
 * the server's to say, in answer to "Enviar".
 *
 * @param isKnown the answer may stay blank, because we have it (the CPF)
 */
export function problemWith(question: Question, state: FieldState, isKnown: boolean): string | null {
	if (state.keepsSaved) return null;
	if (question.type === 'disponibilidade') {
		const problem = availabilityProblem(state.value as DayPlan[]);
		if (problem !== null) return problem;
	}
	if (question.type === 'numero' && (state.value as string).trim() !== '' && plainAnswer(question, state) === null) return 'Escreva só o número.';
	if (lacksConsent(question, state)) return CONSENT_FIRST;
	if (plainAnswer(question, state) !== null) return null;
	if (!question.required || isKnown) return null;
	return question.type === 'aceite' ? 'É preciso aceitar para continuar.' : 'Responda esta pergunta.';
}

// ---- To read ---------------------------------------------------------------

/** The answer in words, one line for each item. Empty: not answered. */
export function answerLines(question: Question, state: FieldState): string[] {
	if (state.keepsSaved) return ['Já informado'];
	const answer = plainAnswer(question, state);
	if (answer === null) return [];
	const label = (code: string) => question.options?.find((option) => option.code === code)?.label ?? code;
	if (question.type === 'escolha') return [label(answer as string)];
	if (question.type === 'varias' || question.type === 'ordem') return describe(question.type, (answer as string[]).map(label));
	if (question.type === 'disponibilidade') return (state.value as DayPlan[]).map(describeDay);
	return describe(question.type, answer);
}

/** An answer already sent. It comes with the names of the options, not their codes. */
export function describe(type: Question['type'], value: unknown): string[] {
	// A CPF or a diet. The page never gets them back, and for a diet not even
	// whether it was left blank.
	if (value === null || value === undefined) return ['Por segurança, esta resposta não aparece aqui.'];
	switch (type) {
		case 'sim_nao':
			return [value === true ? 'Sim' : 'Não'];
		case 'aceite':
			return ['Li e concordo'];
		case 'ordem':
			return (value as string[]).map((name, index) => `${index + 1}. ${name}`);
		case 'varias':
			return value as string[];
		case 'numero':
			return [String(value).replace('.', ',')];
		case 'data':
			return [(value as string).split('-').reverse().join('/')];
		case 'dias':
			return (value as string[]).map(dayLabel);
		case 'disponibilidade': {
			const { periodos } = value as Availability;
			if (periodos.length === 0) return [];
			const days = periodos.flatMap((p) => [p.inicio.slice(0, 10), p.fim.slice(0, 10)]).sort();
			return fromAvailability({ periodos }, daysBetween(days[0], days[days.length - 1])).map(describeDay);
		}
		default:
			return [String(value)];
	}
}
