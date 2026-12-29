/**
 * A form being filled in: the answers on the screen, the draft that is saved
 * while the person goes, and "Enviar".
 *
 * Nothing typed is kept in the browser: the draft is on the server, so it is
 * there on another device, and not on a computer somebody else uses next.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import {
	answersToSend, fieldStates, lacksConsent, plainAnswer, problemWith, sharesConsent, shownSections,
	type Agreement, type FieldStates, type FieldValue, type Form, type Question, type ShownSection
} from './answers.ts';
import { clockLabel } from './dates.ts';

type LastSave = components['schemas']['LastSave'];
type DraftSaved = components['schemas']['DraftSaved'];

/** What the API gives for a form, whichever form it is. */
export interface FormToFill {
	form: Form;
	/** Null: this form has no notice of its own to agree to. */
	privacy: Agreement | null;
	answers: Record<string, unknown>;
	saved: LastSave;
	kept: string[];
	/** The CPF on file, masked. */
	cpf?: string | null;
}

export type SaveStatus =
	| { kind: 'nothing' }
	| { kind: 'saving' }
	| { kind: 'saved'; at: string }
	| { kind: 'failed'; message: string }
	/** Something newer was saved on another device: this screen is old. */
	| { kind: 'outdated' };

const SAVE_AFTER_MS = 1200;

export class FormDraft {
	readonly form: Form;
	readonly privacy: Agreement | null;
	readonly cpf: string | null;
	states: FieldStates = $state({});
	/** What is wrong, by question code. */
	errors = $state.raw<Record<string, string>>({});
	status = $state.raw<SaveStatus>({ kind: 'nothing' });
	isSending = $state(false);
	/** Why the server did not take it, when that is not about one question: "you are in another event on the same days". */
	refusal = $state('');

	/** Questions the server asked for. They stay on the screen while they are being answered. */
	#askedFor = $state.raw<Record<string, string>>({});
	readonly #path: string;
	readonly #query: string;
	readonly #savesDrafts: boolean;
	#revision: number | null;
	#isDirty = false;
	#timer: ReturnType<typeof setTimeout> | undefined;
	#queue: Promise<void> = Promise.resolve();

	/**
	 * @param path of the API, e.g. "/volunteer/signup"; the draft goes to `${path}/draft`
	 * @param query "?event=..." when the form belongs to an event
	 * @param savesDrafts false for a short form: only "Enviar" saves it
	 */
	constructor(toFill: FormToFill, path: string, query = '', savesDrafts = true) {
		this.form = toFill.form;
		this.privacy = toFill.privacy;
		this.cpf = toFill.cpf ?? null;
		this.states = fieldStates(toFill.form, toFill.answers, toFill.kept);
		this.#path = path;
		this.#query = query;
		this.#savesDrafts = savesDrafts;
		this.#revision = toFill.saved?.revision ?? null;
		if (toFill.saved?.is_draft) this.status = { kind: 'saved', at: toFill.saved.at };
	}

	/** The sections and questions that apply now. */
	get sections(): ShownSection[] {
		return shownSections(this.form, this.states, this.#askedFor);
	}

	/** "Salvo às 14:32", for the fixed place at the foot of the form. */
	get statusText(): string {
		switch (this.status.kind) {
			case 'nothing':
				return this.#savesDrafts ? 'Suas respostas são salvas enquanto você preenche.' : 'As respostas só são salvas quando você envia.';
			case 'saving':
				return 'Salvando…';
			case 'saved':
				return `Rascunho salvo às ${clockLabel(this.status.at)}.`;
			case 'failed':
				return this.status.message;
			case 'outdated':
				return 'Você preencheu este formulário em outro aparelho depois de abrir esta página.';
		}
	}

	get hasUnsaved(): boolean {
		return this.#isDirty;
	}

	// ---- Answering -----------------------------------------------------------

	set(question: Question, value: FieldValue): void {
		this.states[question.code].value = value;
		this.changed(question);
	}

	/** One box may be for several questions in a row (sharesConsent). */
	setConsent(question: Question, consent: boolean): void {
		for (const each of sharesConsent(this.form, question)) {
			this.states[each.code].consent = consent;
			this.changed(each);
		}
	}

	/** Uses the saved answer the page cannot see, or gives a new one in its place. */
	keepSaved(question: Question, keeps: boolean): void {
		this.states[question.code].keepsSaved = keeps;
		this.changed(question);
	}

	/** After any change, also one inside a value (the hours of a day). Saves a moment later. */
	changed(question: Question): void {
		if (question.code in this.errors) {
			const { [question.code]: _solved, ...others } = this.errors;
			this.errors = others;
		}
		this.#isDirty = true;
		clearTimeout(this.#timer);
		if (this.#savesDrafts) this.#timer = setTimeout(() => void this.save(), SAVE_AFTER_MS);
	}

	/** They are done with this field, for now. A blank one waits for "Enviar". */
	leave(question: Question): void {
		// The box is below this field: they are on their way to it.
		if (lacksConsent(question, this.states[question.code])) return;
		const problem = problemWith(question, this.states[question.code], true);
		if (problem !== null) this.errors = { ...this.errors, [question.code]: problem };
	}

	// ---- Saving --------------------------------------------------------------

	/** Saves now what is not saved yet. Never throws: `status` says how it went. */
	save(): Promise<void> {
		clearTimeout(this.#timer);
		// One at a time: each save says which one it follows.
		this.#queue = this.#queue.then(() => this.#saveNow());
		return this.#queue;
	}

	async #saveNow(): Promise<void> {
		if (!this.#savesDrafts || !this.#isDirty || this.status.kind === 'outdated') return;
		this.#isDirty = false;
		this.status = { kind: 'saving' };
		try {
			const saved = await session.send<DraftSaved>('PUT', `${this.#path}/draft${this.#query}`, {
				answers: answersToSend(this.form, this.states, this.#askedFor),
				revision: this.#revision
			});
			this.#revision = saved.revision;
			this.status = { kind: 'saved', at: saved.saved_at };
			// Left out of the draft because something is wrong with them.
			if (Object.keys(saved.not_saved).length > 0) this.errors = { ...this.errors, ...saved.not_saved };
		} catch (cause) {
			this.#isDirty = true;
			const isOld = cause instanceof ApiError && cause.code === 'out_of_date';
			this.status = isOld ? { kind: 'outdated' } : { kind: 'failed', message: `Não foi salvo. ${sentence(cause)}` };
		}
	}

	stop(): void {
		clearTimeout(this.#timer);
	}

	// ---- Sending -------------------------------------------------------------

	/** Everything that is wrong now, by question code: what the page sees and what the server said. */
	get problems(): Record<string, string> {
		const problems: Record<string, string> = {};
		for (const question of this.sections.flatMap((section) => section.questions)) {
			const isKnown = question.is_cpf && this.cpf !== null;
			const problem = problemWith(question, this.states[question.code], isKnown) ?? this.errors[question.code];
			if (problem !== undefined) problems[question.code] = problem;
		}
		return problems;
	}

	isAnswered(question: Question): boolean {
		return this.states[question.code].keepsSaved || plainAnswer(question, this.states[question.code]) !== null;
	}

	/**
	 * Everything wrong is said at once, next to each question.
	 *
	 * @return whether it may be sent
	 */
	checkAll(): boolean {
		this.errors = this.problems;
		return Object.keys(this.errors).length === 0;
	}

	/**
	 * "Enviar". Returns the server's answer, or null when it was not sent:
	 * `errors` then names the questions, or `refusal` or `status` says why.
	 *
	 * @param more what goes along and is not a question of the form
	 */
	async send<Answer>(more: Record<string, unknown> = {}): Promise<Answer | null> {
		if (this.isSending || !this.checkAll()) return null;
		this.isSending = true;
		this.refusal = '';
		try {
			// A draft arriving after the form itself would look like a new change.
			clearTimeout(this.#timer);
			await this.#queue;
			const answer = await session.send<Answer>('POST', `${this.#path}${this.#query}`, {
				version_id: this.form.version_id,
				...(this.privacy === null ? {} : { privacy_id: this.privacy.id }),
				answers: answersToSend(this.form, this.states, this.#askedFor),
				...more
			});
			this.#isDirty = false;
			return answer;
		} catch (cause) {
			const code = cause instanceof ApiError ? cause.code : null;
			if (cause instanceof ApiError && code === 'invalid_fields') {
				this.#askedFor = { ...this.#askedFor, ...cause.fields };
				this.errors = cause.fields;
			} else if (code === 'out_of_date') this.status = { kind: 'outdated' };
			else if (cause instanceof ApiError && (code === 'not_possible_now' || code === 'closed')) this.refusal = cause.message;
			else this.status = { kind: 'failed', message: `Não foi enviado. ${sentence(cause)}` };
			return null;
		} finally {
			this.isSending = false;
		}
	}
}

function sentence(cause: unknown): string {
	return cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
}
