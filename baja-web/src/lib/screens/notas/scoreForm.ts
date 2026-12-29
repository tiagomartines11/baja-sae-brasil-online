/**
 * The rules of the score form, in the browser: what each field accepts, which
 * fields are locked, and when the form may be saved.
 *
 * The server decides (Baja\Juiz\EntryValidator, which explains each rule).
 * These are the same rules, so that a judge sees a problem at once and also
 * without signal. Both are tested with one list of cases,
 * baja-php/tests/fixtures/score-form-cases.json: change a rule there first.
 *
 * Two shapes of a value:
 *
 *   typed   what is on the screen: "4,35", with a comma
 *   sent    what the server gets, as an HTML form would send it: "4.35", or
 *           a list for a field with several options
 */
import type { components } from '#lib/api/app-api.d.ts';

export type ScoreSheet = components['schemas']['ScoreSheet'];
export type ScoreField = components['schemas']['ScoreField'];
export type StoredScore = components['schemas']['StoredScore'];
export type ScoreEntry = components['schemas']['ScoreEntry'];

/** Field code to what is on the screen. A field with several options holds them joined with commas. */
export type Typed = Record<string, string>;
export type Sent = Record<string, string | string[]>;

/** The part of a sheet the rules need. */
export type Form = Pick<ScoreSheet, 'kind' | 'fields' | 'passes'>;

/** The fields the judge types; the others are the lap counting's. */
export function typedFields(form: Form): ScoreField[] {
	return form.fields.filter((field) => !field.counted);
}

// ---- Between the screen and the server --------------------------------------

/** A stored value as the screen shows it. */
export function toTyped(field: ScoreField, stored: string | null | undefined): string {
	if (stored === null || stored === undefined) return '';
	return field.type === 'number' ? stored.replace('.', ',') : stored;
}

export function typedFromStored(form: Form, values: Record<string, string>): Typed {
	return Object.fromEntries(typedFields(form).map((field) => [field.code, toTyped(field, values[field.code])]));
}

/** One value as text the server understands. A phone's keypad may give a comma, or a long minus sign. */
export function toSentText(field: ScoreField, typed: string): string {
	const text = typed.trim();
	if (field.type !== 'number') return text;
	const number = text.replace(/[−–]/, '-').replace(',', '.');
	// "12," is somebody about to type the decimals who had none to type.
	return /\d\.$/.test(number) ? number.slice(0, -1) : number;
}

/** The options chosen in a field with several. */
export function chosenOptions(field: ScoreField, typed: string): string[] {
	const chosen = typed === '' ? [] : typed.split(',');
	// In the order of the list, as a browser sends them.
	return [...field.options.map((option) => option.value).filter((value) => chosen.includes(value)), ...chosen.filter((value) => !field.options.some((option) => option.value === value))];
}

export function toSent(form: Form, typed: Typed): Sent {
	const sent: Sent = {};
	for (const field of typedFields(form)) {
		const value = typed[field.code] ?? '';
		if (!field.multiple) sent[field.code] = toSentText(field, value);
		// With nothing chosen, an HTML form does not send the field at all.
		else if (value !== '') sent[field.code] = chosenOptions(field, value);
	}
	return sent;
}

/** The other way: what the screen showed when this was sent. */
export function typedFromSent(form: Form, sent: Sent): Typed {
	return Object.fromEntries(
		typedFields(form).map((field) => {
			const value = sent[field.code] ?? '';
			return [field.code, Array.isArray(value) ? value.join(',') : toTyped(field, value)];
		})
	);
}

/** Whether the judge changed anything since the form showed `shown`. */
export function isChanged(form: Form, typed: Typed, shown: Typed): boolean {
	return JSON.stringify(toSent(form, typed)) !== JSON.stringify(toSent(form, shown));
}

/** A stored value as people read it: the option's name, a comma in a number. */
export function displayValue(field: ScoreField, stored: string | null | undefined): string {
	if (stored === null || stored === undefined || stored === '') return '';
	if (field.type !== 'enum') return toTyped(field, stored);
	const labels = (field.multiple ? stored.split(',') : [stored]).map((value) => field.options.find((option) => option.value === value)?.label ?? value);
	return labels.join(', ');
}

// ---- What one field accepts --------------------------------------------------

/** What is wrong with the value of one field, or null. Short: it stands in the two lines under the field. */
export function valueProblem(field: ScoreField, sent: string | string[] | undefined): string | null {
	if (Array.isArray(sent)) {
		if (!field.multiple) return 'Aceita só um valor.';
		const unknown = sent.find((value) => value !== '' && !field.options.some((option) => option.value === value));
		return unknown === undefined ? null : `"${unknown}" não é uma das opções.`;
	}
	if (sent === undefined || sent === '') return null;
	if (field.type === 'enum') return field.options.some((option) => option.value === sent) ? null : `"${sent}" não é uma das opções.`;
	if (field.type === 'time') return timeProblem(sent);
	return numberProblem(field, sent);
}

function timeProblem(sent: string): string | null {
	const found = /^([01]\d|2[0-3]):[0-5]\d(?::([0-5]\d)(?:\.(\d{1,3}))?)?$/.exec(sent);
	if (!found) return 'Não é uma hora. Use hh:mm.';
	return Number(found[2] ?? 0) !== 0 || Number(found[3] ?? 0) !== 0 ? 'Só horas e minutos, sem segundos.' : null;
}

function numberProblem(field: ScoreField, sent: string): string | null {
	const found = /^-?(\d*)(?:\.(\d+))?(?:[eE]([-+]?\d+))?$/.exec(sent);
	if (!found || (found[1] === '' && found[2] === undefined)) return 'Não é um número.';
	const number = Number(sent);
	if (!Number.isFinite(number)) return 'Número grande demais.';
	if (field.negative && number > 0) return 'Só zero ou negativo. Toque em ± para trocar o sinal.';
	if (!field.negative && number < 0) return 'Não aceita valor negativo.';

	// Counted on the digits: 0.1 is not exact as a number.
	const digits = (found[1] + (found[2] ?? '')).replace(/^0+/, '');
	const significant = digits.replace(/0+$/, '');
	const decimals = (found[2] ?? '').length - Number(found[3] ?? 0) - (digits.length - significant.length);
	if (significant === '' || decimals <= field.precision) return null;
	if (field.precision === 0) return 'Só número inteiro.';
	return field.precision === 1 ? 'No máximo 1 casa decimal.' : `No máximo ${field.precision} casas decimais.`;
}

// ---- The form as a whole -------------------------------------------------------

function hasValue(sent: Sent, code: string): boolean {
	const value = sent[code];
	return value !== undefined && (Array.isArray(value) ? value.join(',') : value) !== '';
}

interface Situation {
	fields: ScoreField[];
	filled: Record<string, boolean>;
	/** The letters ("xor") with a value: their other fields are locked. */
	lettersInUse: Set<string>;
	/** Per pass, its fields without a value that are not locked by another. */
	missing: Map<string, string[]>;
}

function look(form: Form, sent: Sent): Situation {
	const fields = typedFields(form);
	const filled = Object.fromEntries(fields.map((field) => [field.code, hasValue(sent, field.code)]));
	const lettersInUse = new Set(fields.filter((field) => field.xor !== null && filled[field.code]).map((field) => field.xor!));
	const missing = new Map<string, string[]>();
	for (const field of fields) {
		if (!form.passes.includes(field.pass)) continue;
		const list = missing.get(field.pass) ?? [];
		if (!filled[field.code] && !(field.xor !== null && lettersInUse.has(field.xor))) list.push(field.code);
		missing.set(field.pass, list);
	}
	return { fields, filled, lettersInUse, missing };
}

/** The fields of one repetition of a repeated group. */
function repetitionFields(fields: ScoreField[], group: number, number: number): ScoreField[] {
	return fields.filter((field) => field.repetition?.group === group && field.repetition.number === number);
}

function isRepetitionComplete({ fields, filled, lettersInUse }: Situation, group: number, number: number): boolean {
	return repetitionFields(fields, group, number).every((field) => filled[field.code] || (field.xor !== null && lettersInUse.has(field.xor)));
}

/**
 * The fields that cannot be filled in now, and why. Only EMPTY ones are ever
 * locked: a value the judge cannot reach could not be corrected either.
 */
export function lockedFields(form: Form, sent: Sent): Record<string, string> {
	const situation = look(form, sent);
	const { fields, filled, lettersInUse, missing } = situation;
	const locked: Record<string, string> = {};
	for (const field of fields) {
		if (filled[field.code]) continue;
		if (field.xor !== null && lettersInUse.has(field.xor)) {
			const other = fields.find((candidate) => candidate.xor === field.xor && filled[candidate.code])!;
			locked[field.code] = `Travado: "${other.name}" está preenchido.`;
		} else if (field.pass === '2' && (missing.get('1')?.length ?? 0) > 0) {
			locked[field.code] = 'Travado até os campos do começo estarem preenchidos.';
		} else if (form.kind !== 'rolling' && field.repetition !== null && field.repetition.number > 1 && !isRepetitionComplete(situation, field.repetition.group, field.repetition.number - 1)) {
			const before = repetitionFields(fields, field.repetition.group, field.repetition.number - 1)[0]?.repetition?.title;
			locked[field.code] = `Travado até "${before}" estar completa.`;
		}
	}
	return locked;
}

/**
 * Everything that keeps the form from being saved: field code to why. The
 * code "" is about the form. Empty when it may be saved.
 */
export function formProblems(form: Form, sent: Sent): Record<string, string> {
	const situation = look(form, sent);
	const { fields, filled, missing } = situation;
	const problems: Record<string, string> = {};
	for (const field of fields) {
		const problem = valueProblem(field, sent[field.code]);
		if (problem !== null) problems[field.code] = problem;
	}

	// Two filled in where only one may be. It takes a crafted value, or two
	// people: the screen locks the second.
	for (const field of fields) {
		const together = fields.filter((other) => field.xor !== null && other.xor === field.xor && filled[other.code]);
		if (filled[field.code] && together.length > 1) problems[field.code] ??= `Preencha só um: ${together.map((other) => other.name).join(' ou ')}.`;
	}

	const secondHasValues = form.passes.includes('2') && fields.some((field) => field.pass === '2' && filled[field.code]);
	if (secondHasValues) for (const code of missing.get('1') ?? []) problems[code] ??= 'Preencha este antes dos campos seguintes.';

	if (form.kind !== 'rolling') {
		for (const field of fields) {
			const place = field.repetition;
			if (place === null || place.number === 1 || !filled[field.code] || isRepetitionComplete(situation, place.group, place.number - 1)) continue;
			problems[field.code] ??= 'Complete a anterior primeiro.';
		}
	}

	// At least one group has to be complete.
	const groups = form.passes.filter((pass) => missing.has(pass));
	if (groups.some((pass) => missing.get(pass)!.length === 0)) return problems;
	if (groups.length === 0) return { ...problems, '': 'Esta prova não tem campos para salvar.' };
	const started = groups.find((pass) => fields.some((field) => field.pass === pass && filled[field.code]));
	for (const code of missing.get(started ?? groups[0])!) problems[code] ??= 'Falta preencher.';
	return problems;
}

/** Whether the car has everything the form asks for. */
export function isComplete(form: Form, values: Record<string, string>): boolean {
	const { fields, filled, lettersInUse } = look(form, values);
	return fields.length > 0 && fields.every((field) => filled[field.code] || (field.xor !== null && lettersInUse.has(field.xor)));
}

// ---- Repeated groups ------------------------------------------------------------

export type RepetitionState = 'complete' | 'partial' | 'empty' | 'locked';

/** The state of each repetition of one group, in order: the numbered buttons over its fields. */
export function repetitionStates(form: Form, sent: Sent, group: number): RepetitionState[] {
	const situation = look(form, sent);
	const total = situation.fields.find((field) => field.repetition?.group === group)?.repetition?.total ?? 0;
	return Array.from({ length: total }, (_, index) => {
		const number = index + 1;
		const some = repetitionFields(situation.fields, group, number).some((field) => situation.filled[field.code]);
		if (some) return isRepetitionComplete(situation, group, number) ? 'complete' : 'partial';
		return number === 1 || isRepetitionComplete(situation, group, number - 1) ? 'empty' : 'locked';
	});
}

/**
 * The form in the order it is drawn: single fields, and each repeated group
 * as one block.
 */
export type FormPart = { kind: 'field'; field: ScoreField } | { kind: 'group'; group: number; repetitions: ScoreField[][] };

export function formParts(form: Form): FormPart[] {
	const parts: FormPart[] = [];
	for (const field of form.fields) {
		const place = field.repetition;
		if (place === null) {
			parts.push({ kind: 'field', field });
			continue;
		}
		let block = parts.find((part) => part.kind === 'group' && part.group === place.group);
		if (!block) parts.push((block = { kind: 'group', group: place.group, repetitions: Array.from({ length: place.total }, () => []) }));
		if (block.kind === 'group') block.repetitions[place.number - 1].push(field);
	}
	return parts;
}
