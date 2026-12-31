/**
 * One card of the profile while somebody edits it.
 *
 *     const draft = new CardDraft(card);
 *     draft.write('phone', '19 99999-9999');
 *     draft.leave('phone');            // checks it, now that they are done with it
 *     await draft.save(privacyId);     // the saved card, or null when it was not saved
 *
 * ONLY WHAT CHANGED IS SENT. So an old value that is wrong, and was not
 * touched, does not get in the way of saving the rest.
 *
 * THE SAME CARD ON TWO DEVICES. The server refuses to save over something
 * newer. The draft then has it in `newer`, keeps everything that was typed,
 * and the person chooses: keepMine() or takeNewer().
 */
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import type { Checked } from '#lib/validation/checked.ts';
import { checkCpf } from '#lib/validation/cpf.ts';
import { checkPersonName } from '#lib/validation/personName.ts';
import { checkPhone, showPhone } from '#lib/validation/phone.ts';
import { checkGraduationYear } from '#lib/validation/year.ts';
import { TEAMS_QUESTION, toConfirm, type Card, type CardCode, type Education } from './cards.ts';

/** A course as it is being typed. */
export interface CourseRow {
	level: string;
	course: string;
	school: string;
	finished: boolean | null;
	year: string;
}
export type Value = string | boolean | string[] | CourseRow[] | null;
type Values = Record<string, Value>;

export const newCourse = (): CourseRow => ({ level: '', course: '', school: '', finished: null, year: '' });

/** What to say when something required was left blank, where no check says it (src/lib/validation). */
const MISSING: Record<string, string> = {
	level: 'Escolha o nível.',
	finished: 'Diga se você já concluiu.',
	school: 'Escreva o nome da escola.',
	year: 'Escreva o ano.',
	...TEAMS_QUESTION.missing,
	shirt: 'Escolha um tamanho.',
	photo: 'Envie uma foto sua.'
};

export class CardDraft {
	card = $state.raw() as Card;
	/** As typed. Read and written by path: "phone", "items.0.year". */
	#values = $state<Values>({});
	#start: Values = {};
	/** Path to what is wrong. */
	errors = $state<Record<string, string>>({});
	/** Path to what the person may have meant. */
	suggestions = $state<Record<string, string>>({});
	/** What was saved on another device since this card was opened. */
	newer = $state.raw<Card | null>(null);
	isSaving = $state(false);
	/** Why it was not saved, when that is not about one field. */
	failure = $state('');

	constructor(card: Card) {
		this.#open(card);
	}

	#open(card: Card): void {
		this.card = card;
		this.#start = startValues(card);
		this.#values = startValues(card);
		// What is wrong on file is said from the start, next to the field. What
		// is only missing waits until they try to save.
		const isOnFile = (path: string) => !this.#isBlank(path) || path.includes('.') || (path === 'cpf' && card.code === 'identity' && card.data.cpf !== null);
		this.errors = toConfirm(card) === null ? Object.fromEntries(Object.entries(card.problems).filter(([path]) => isOnFile(path))) : {};
		this.suggestions = {};
		this.newer = null;
		this.failure = '';
	}

	/** The card was saved in another way, as a photo is (PhotoField.svelte). */
	replace(card: Card): void {
		this.#open(card);
	}

	// ---- Fields --------------------------------------------------------------

	read(path: string): Value {
		const [field, index, part] = path.split('.');
		if (part === undefined) return this.#values[field] ?? null;
		return (this.#values[field] as CourseRow[])[Number(index)]?.[part as keyof CourseRow] ?? null;
	}

	write(path: string, value: Value): void {
		const [field, index, part] = path.split('.');
		if (part === undefined) this.#values[field] = value;
		else Object.assign((this.#values[field] as CourseRow[])[Number(index)], { [part]: value });
		delete this.errors[path];
		delete this.suggestions[path];
		// Its field is closed now: what is in it could not be corrected.
		if (path === 'has_no_cpf' && value === true) this.write('cpf', '');
	}

	/** They are done with this field, for now. A blank one waits for "Salvar". */
	leave(path: string): void {
		if (!this.#isTouched(path)) return;
		const checked = this.#isBlank(path) ? null : this.#check(path);
		this.#say(this.errors, path, checked?.error ?? null);
		this.#say(this.suggestions, path, checked?.suggestion ?? null);
	}

	acceptSuggestion(path: string): void {
		const suggestion = this.suggestions[path];
		if (suggestion !== undefined) this.write(path, suggestion);
	}

	addCourse(): void {
		this.#values.items = [...(this.#values.items as CourseRow[]), newCourse()];
	}
	/** The errors of a list are by position, so they go too: the next check says them again. */
	removeCourse(index: number): void {
		this.#values.items = (this.#values.items as CourseRow[]).filter((_, other) => other !== index);
		this.errors = {};
	}

	#say(where: Record<string, string>, path: string, text: string | null): void {
		if (text === null) delete where[path];
		else where[path] = text;
	}

	#isBlank(path: string): boolean {
		const value = this.read(path);
		return value === null || (typeof value === 'string' && value.trim() === '');
	}

	/** Whether what is in the field is not what was there when the card was opened. */
	#isTouched(path: string): boolean {
		const [field, index, part] = path.split('.');
		const before = part === undefined ? this.#start[field] : (this.#start[field] as CourseRow[])[Number(index)]?.[part as keyof CourseRow];
		return JSON.stringify(before) !== JSON.stringify(this.read(path));
	}

	get changed(): string[] {
		return Object.keys(this.#values).filter((field) => this.#isTouched(field));
	}

	// ---- Checking ------------------------------------------------------------

	#check(path: string): Checked | null {
		const value = this.read(path);
		if (typeof value !== 'string') return null;
		if (path === 'phone') return checkPhone(value);
		if (path === 'name') return checkPersonName(value);
		if (path === 'cpf') return checkCpf(value);
		if (path.endsWith('.year')) {
			const finished = this.read(path.replace('.year', '.finished'));
			return finished === null ? null : checkGraduationYear(value, finished === true);
		}
		return null;
	}

	/** Checks the whole card, as it would be sent. Returns the first field that is wrong, or null. */
	checkAll(): string | null {
		const errors: Record<string, string> = {};
		for (const path of this.#paths()) {
			const isBlank = this.#isBlank(path);
			if (isBlank && this.#isRequired(path)) errors[path] = this.#check(path)?.error ?? MISSING[path.split('.').at(-1)!] ?? 'Preencha este campo.';
			else if (!isBlank && this.#isTouched(path)) {
				const error = this.#check(path)?.error ?? null;
				if (error !== null) errors[path] = error;
			}
			// Wrong on file since before, and we cannot do without it.
			else if (path in this.card.problems && this.#isRequired(path)) errors[path] = this.card.problems[path];
		}
		if (this.card.fields.items?.is_required && (this.#values.items as CourseRow[]).length === 0) errors.items = 'Conte pelo menos um curso.';
		this.errors = errors;
		return Object.keys(errors)[0] ?? null;
	}

	/** Every field of the card, in the order of the screen. */
	#paths(): string[] {
		if (this.card.code === 'teams') {
			// Answered before there was a "Não" and a "Sim": their words are enough.
			if (this.changed.length === 0 && this.card.data.text !== null) return [];
			return this.#values.has_tie === true ? ['has_tie', 'text'] : ['has_tie'];
		}
		const paths = Object.keys(this.#values).filter((field) => field in this.card.fields && field !== 'items');
		const courses = (this.#values.items ?? []) as CourseRow[];
		return [...paths, ...courses.flatMap((_, index) => ['level', 'course', 'school', 'finished', 'year'].map((part) => `items.${index}.${part}`))];
	}

	/** A course with a level that is not offered any more. It can stay, and needs no school. */
	isOldLevel(index: number): boolean {
		const level = this.read(`items.${index}.level`);
		return this.card.code === 'education' && this.card.data.old_levels.some(({ code }) => code === level);
	}

	#isRequired(path: string): boolean {
		if (this.card.code === 'teams') return true;
		if (path.startsWith('items.')) {
			const [, index, part] = path.split('.');
			return part === 'school' ? !this.isOldLevel(Number(index)) : part !== 'course';
		}
		// The CPF on file is masked and does not come back: blank means "keep it".
		if (path === 'cpf') return this.card.fields.cpf.is_required && this.#values.has_no_cpf !== true && (this.card.code !== 'identity' || this.card.data.cpf === null);
		return this.card.fields[path]?.is_required ?? false;
	}

	// ---- Saving --------------------------------------------------------------

	/** What to send: only what changed, in the API's format. */
	data(): Record<string, unknown> {
		const data: Record<string, unknown> = {};
		for (const field of this.changed) {
			const value = this.#values[field];
			if (field === 'cpf' && (value === '' || this.#values.has_no_cpf === true)) continue;
			// Unticking it says nothing by itself: the CPF typed next does.
			if (field === 'has_no_cpf' && value !== true) continue;
			data[field] = typeof value === 'string' ? (field === 'phone' ? (checkPhone(value).stored ?? value) : value.trim()) || null : value;
		}
		if (this.card.code === 'teams' && this.changed.length > 0) {
			const { has_tie, text } = this.#values;
			return has_tie === true ? { has_tie, text: String(text).trim() } : { has_tie };
		}
		// Always the whole list. The same one again means "it is still right".
		if (this.card.code === 'education') data.items = (this.#values.items as CourseRow[]).map(toEducation);
		return data;
	}

	/** Errors of the server, by path. */
	takeErrors(fields: Record<string, string>): void {
		this.errors = fields;
	}

	/** Saves the card. Returns it as it is now, or null when it was not saved: the draft then says why. */
	async save(privacyId: number): Promise<Card | null> {
		if (this.isSaving || this.checkAll() !== null) return null;
		if (this.card.code === 'photo') return this.card; // saved when it was chosen
		this.isSaving = true;
		this.failure = '';
		try {
			const { card } = await session.send<{ card: Card }>('PUT', cardAddress(this.card.code), { version: this.card.version, privacy_id: privacyId, data: this.data() });
			this.#open(card);
			return card;
		} catch (cause) {
			if (!(cause instanceof ApiError)) throw cause;
			if (cause.code === 'out_of_date') await this.#readNewer(cause);
			else if (Object.keys(cause.fields).length > 0) this.takeErrors(cause.fields);
			else this.failure = cause.message;
			return null;
		} finally {
			this.isSaving = false;
		}
	}

	async #readNewer(refused: ApiError): Promise<void> {
		try {
			this.newer = await session.get<Card>(cardAddress(this.card.code));
		} catch {
			this.failure = refused.message;
		}
	}

	/** Goes on with what was typed, on top of the newer version. What was not touched becomes the newer one's. */
	keepMine(): void {
		if (this.newer === null) return;
		const mine = Object.fromEntries(this.changed.map((field) => [field, $state.snapshot(this.#values[field]) as Value]));
		this.#open(this.newer);
		Object.assign(this.#values, mine);
	}

	takeNewer(): void {
		if (this.newer !== null) this.#open(this.newer);
	}
}

export const cardAddress = (code: CardCode): string => `/profile/card?card=${code}`;

/** What the fields hold when the card is opened. */
function startValues(card: Card): Values {
	switch (card.code) {
		case 'contact':
			return { phone: card.data.phone === null ? '' : (card.data.phone_shown ?? showPhone(card.data.phone)) };
		case 'identity':
			return { name: card.data.name, nickname: card.data.nickname ?? '', cpf: '', has_no_cpf: card.data.has_no_cpf };
		case 'education':
			return { items: card.data.items.map(toRow) };
		case 'work':
			return { company: card.data.company ?? '', city: card.data.city ?? '', areas: [...card.data.areas], other_areas: card.data.other_areas ?? '' };
		case 'teams':
			return { has_tie: card.data.has_tie, text: card.data.text ?? '' };
		case 'preferences':
			return { receives_invitations: card.data.receives_invitations, shirt: card.data.shirt ?? '' };
		case 'photo':
			return { photo: card.data.photo };
		case 'history':
			return {};
	}
}

const toRow = ({ level, course, school, finished, year }: Education): CourseRow => ({
	level, course: course ?? '', school: school ?? '', finished, year: year === null ? '' : String(year)
});
const toEducation = ({ level, course, school, finished, year }: CourseRow): Education => ({
	level, course: course.trim() || null, school: school.trim() || null, finished, year: year.trim() === '' ? null : Number(year)
});
