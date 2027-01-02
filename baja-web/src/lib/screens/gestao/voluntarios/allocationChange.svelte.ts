/**
 * One change of the allocation, from the moment HR said what they want until
 * it is saved:
 *
 *   rehearse()   asks the server what would happen. Nothing is saved
 *     'until'    only when a place has started: until when did they work there?
 *     'review'   HR reads what changes, for whom, and what each person will read
 *   save()       saves exactly what was on the screen, telling people or not
 *     'done'     saved
 *     'old'      a colleague was faster. Nothing was saved
 *     'unknown'  no answer came: the signal went away. check() asks whether it
 *                was saved, before HR does it twice or not at all
 *
 * ChangeDialog.svelte draws it.
 */
import { ApiError } from '#lib/api/client.ts';
import type { components } from '#lib/api/app-api.d.ts';
import type { LedAllocationChange } from './ledAllocation.ts';
import { firstName, mayBeSaved, messagesToSend, namesOf, needsReason, offersReason, OTHER_REASON, type Allocation, type AllocationChange, type AllocationChanged, type AllocationTarget } from './allocation.ts';

/** Somebody who never signed up gets a place: see inclusion.ts. */
export type Inclusion = { kind: 'include' } & { who: components['schemas']['WhoIsIncluded']; teams: { has_ties: boolean; ties: string | null } | null; to: AllocationTarget };

/** What the server is asked to do: by HR, or by who leads an activity. */
type Wanted = AllocationChange | Inclusion | LedAllocationChange;
type WasSaved = components['schemas']['AllocationWasSaved'];
/** Sends to one of the addresses under round/allocation/. */
export type Post = <Answer>(path: 'change' | 'was-saved', body: Record<string, unknown>) => Promise<Answer>;

export class Change {
	step = $state<'choosing' | 'until' | 'review' | 'unknown' | 'old' | 'done'>('choosing');
	busy = $state<'' | 'rehearsing' | 'saving' | 'checking'>('');
	error = $state('');
	/** What would happen. */
	rehearsal = $state.raw<AllocationChanged | null>(null);
	/** Until when each one worked on the place they leave, and who did not work there at all. */
	until = $state<Record<number, string>>({});
	absent = $state<Record<number, boolean>>({});
	/** ONLY HR READS THESE TWO. */
	reason = $state('');
	otherReason = $state('');
	/** EACH PERSON READS THEIRS. */
	messages = $state<Record<number, string>>({});
	/** After it is saved: the board as it is now, and who was told. */
	board = $state.raw<Allocation | null>(null);
	told = $state.raw<readonly number[]>([]);
	/** What an inclusion has to say after it is saved. */
	notes = $state.raw<readonly string[]>([]);
	/** The server refused something that the board allowed: the board may be old. */
	boardMayBeOld = $state(false);

	/** What is wrong in each field, when the server says so. */
	fields = $state.raw<Readonly<Record<string, string>>>({});

	#wanted: Wanted | null = null;
	readonly #post: Post;
	readonly #alwaysReason: boolean;

	/** @param alwaysReason HR has to say why, also when nothing is unusual */
	constructor(post: Post, alwaysReason = false) {
		this.#post = post;
		this.#alwaysReason = alwaysReason;
	}

	readonly people = $derived(this.rehearsal?.people ?? []);
	readonly asksUntil = $derived(this.people.filter(({ worked_until }) => worked_until !== null));
	/** Who gets something new to read when they are told. */
	readonly tellable = $derived(this.people.filter(({ would_be_told }) => would_be_told));
	readonly untellable = $derived(this.people.filter(({ cannot_tell }) => cannot_tell !== null));
	/** Is there a box for the reason? */
	get asksReason() {
		return this.rehearsal !== null && (this.#alwaysReason || offersReason(this.rehearsal));
	}
	get mustSayWhy() {
		return this.rehearsal !== null && (this.#alwaysReason || needsReason(this.rehearsal));
	}
	readonly hasMessage = $derived(Object.keys(messagesToSend(this.messages, this.people.map(({ person }) => person))).length > 0);

	async rehearse(change: Wanted) {
		this.#wanted = change;
		[this.until, this.absent, this.messages, this.reason, this.otherReason] = [{}, {}, {}, '', ''];
		await this.#work('rehearsing', async () => {
			this.rehearsal = await this.#rehearse();
			this.notes = (this.rehearsal as { notes?: string[] }).notes ?? [];
			for (const { person, worked_until } of this.asksUntil) this.until[person] = worked_until ?? '';
			this.step = this.asksUntil.length > 0 ? 'until' : 'review';
		});
	}

	/** After the hours: once more, because what the person reads depends on them. */
	async giveHours() {
		if (this.asksUntil.some(({ person }) => !this.absent[person] && !/^\d{2}:\d{2}$/.test(this.until[person] ?? ''))) {
			this.error = 'Escreva a hora assim: 12:30.';
			return;
		}
		await this.#work('rehearsing', async () => {
			this.rehearsal = await this.#rehearse();
			this.step = 'review';
		});
	}

	async save(tell: boolean) {
		const rehearsal = this.rehearsal;
		if (rehearsal === null || this.busy !== '') return;
		const reason = this.reason === OTHER_REASON ? this.otherReason.trim() : this.reason;
		if (this.mustSayWhy && reason === '') {
			this.error = this.reason === OTHER_REASON ? 'Escreva o motivo.' : 'Escolha o motivo.';
			return;
		}
		await this.#work('saving', async () => {
			const answer = await this.#post<AllocationChanged>('change', {
				change: this.#wanted, rehearsal: false, mark: rehearsal.mark, worked_until: this.#workedUntil(), tell, reason: this.asksReason ? reason : '', confirmed: rehearsal.confirm.length > 0,
				// HR read who these are, and why: they are changed all the same, and nobody tells them now.
				without_telling: tell ? this.untellable.map(({ person }) => person) : [],
				messages: tell ? messagesToSend(this.messages, this.tellable.map(({ person }) => person)) : {}
			});
			if (!answer.saved) {
				this.rehearsal = answer;
				this.error = `Nada foi salvo: ${namesOf(this.untellable.map(({ name }) => firstName(name)))} ${this.untellable.length === 1 ? 'não pode' : 'não podem'} receber o aviso agora. Veja acima.`;
				return;
			}
			this.notes = (answer as { notes?: string[] }).notes ?? [];
			this.#finish(answer.board, answer.people.filter(({ told }) => told).map(({ person }) => person));
		});
		// Outside #work: it is another request, with its own words.
		if (this.step === 'unknown') await this.check();
	}

	/** Was it saved? */
	async check() {
		await this.#work('checking', async () => {
			const answer = await this.#post<WasSaved>('was-saved', { since: this.rehearsal?.at ?? '', people: this.people.map(({ person }) => person) });
			if (answer.saved) {
				this.#finish(answer.board, answer.told_people);
				return;
			}
			this.step = 'review';
			this.error = 'A conexão caiu e nada foi salvo. Tente de novo.';
		});
	}

	#finish(board: Allocation | null, told: number[]) {
		[this.board, this.told, this.step] = [board, told, 'done'];
	}

	#rehearse() {
		return this.#post<AllocationChanged>('change', { change: this.#wanted, rehearsal: true, worked_until: this.#workedUntil() });
	}

	#workedUntil(): Record<number, string | false> {
		return Object.fromEntries(this.asksUntil.map(({ person }) => [person, this.absent[person] ? false : this.until[person]]));
	}

	async #work(what: 'rehearsing' | 'saving' | 'checking', work: () => Promise<void>) {
		this.busy = what;
		this.error = '';
		this.fields = {};
		try {
			await work();
		} catch (cause) {
			this.#fail(what, cause);
		} finally {
			this.busy = '';
		}
	}

	#fail(what: 'rehearsing' | 'saving' | 'checking', cause: unknown) {
		const known = cause instanceof ApiError ? cause : new ApiError('Não deu certo. Tente de novo em instantes.', 0, null);
		if (what === 'saving' && mayBeSaved(known.httpStatus)) {
			this.step = 'unknown';
			return;
		}
		this.fields = known.fields;
		this.error = Object.values(known.fields).join(' ') || known.message;
		if (known.httpStatus !== 409) return;
		this.boardMayBeOld = true;
		// It was possible a moment ago, when HR saw what would happen. So somebody else changed it, whatever the refusal is called.
		if (what === 'saving') this.step = 'old';
	}
}
