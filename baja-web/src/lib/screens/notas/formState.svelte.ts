/**
 * A form being filled in: what is typed, what it showed when it opened, and
 * which problems are on the screen.
 */
import { formProblems, isChanged, toSent, valueProblem, type Form, type Sent, type Typed } from './scoreForm.ts';

export class FormState {
	typed = $state<Typed>({});
	/** What the form showed before the person typed. */
	shown = $state.raw<Typed>({});
	/** The version of the car on the screen. The server refuses a save made on an older one. */
	version = $state<number | null>(null);
	/** What is stored now, when it is not what the person is looking at: shown under each field. */
	storedNow = $state.raw<Record<string, string> | null>(null);

	#left = $state<Record<string, boolean>>({});
	#hasTriedToSave = $state(false);
	/** What the server refused, until the person changes that field. */
	#refused = $state.raw<Record<string, { problem: string; typed: string }>>({});

	constructor(readonly form: () => Form) {}

	open(typed: Typed, version: number | null, shown: Typed = typed): void {
		this.typed = { ...typed };
		this.shown = { ...shown };
		this.version = version;
		this.storedNow = null;
		this.#left = {};
		this.#hasTriedToSave = false;
		this.#refused = {};
	}

	/** The person's own save was stored while they went on typing: the base changes, the typing stays. */
	rebase(shown: Typed, version: number): void {
		this.shown = { ...shown };
		this.version = version;
		this.storedNow = null;
	}

	get sent(): Sent {
		return toSent(this.form(), this.typed);
	}

	get isChanged(): boolean {
		return isChanged(this.form(), this.typed, this.shown);
	}

	/** Problems to show now: of a field once the person left it, and of all after trying to save. */
	problems = $derived.by(() => {
		const sent = this.sent;
		const problems: Record<string, string> = {};
		for (const [code, { problem, typed }] of Object.entries(this.#refused)) if ((this.typed[code] ?? '') === typed) problems[code] = problem;
		if (this.#hasTriedToSave) return { ...problems, ...formProblems(this.form(), sent) };
		for (const field of this.form().fields) {
			const problem = this.#left[field.code] ? valueProblem(field, sent[field.code]) : null;
			if (problem !== null) problems[field.code] = problem;
		}
		return problems;
	});

	leave(code: string): void {
		this.#left[code] = true;
	}

	/** Shows everything that is missing or wrong. Returns whether the form may be saved. */
	check(): boolean {
		this.#hasTriedToSave = true;
		return Object.keys(formProblems(this.form(), this.sent)).length === 0;
	}

	refuse(errors: Record<string, string>): void {
		this.#refused = Object.fromEntries(Object.entries(errors).map(([code, problem]) => [code, { problem, typed: this.typed[code] ?? '' }]));
	}

	/** The person went on: the problems of a form nobody tried to save again go away. */
	settle(): void {
		this.#hasTriedToSave = false;
		this.#left = {};
		this.#refused = {};
	}
}
