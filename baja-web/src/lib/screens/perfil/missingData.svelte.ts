/**
 * What is missing from somebody's profile, asked together on the page that
 * needs it: becoming a volunteer, or signing up for an event.
 *
 *     const asked = new MissingData(cards, missing);
 *     asked.groups                  what to draw, one group for each card
 *     asked.checkAll()              true when it may be sent
 *     asked.body()                  the cards, for the API
 *     asked.takeErrors(fields)      "contact.phone", to its place
 *     await asked.save(privacyId)   or: each card by itself, as in "Meu perfil"
 *
 * The fields are CardDraft's, the same as in "Meu perfil".
 */
import type { components } from '#lib/api/app-api.d.ts';
import { CardDraft } from './cardDraft.svelte.ts';
import { toConfirm, type Card, type CardCode } from './cards.ts';

export type Missing = components['schemas']['VolunteerRegistration']['missing'][number];

/** What is asked of one card. */
export class Group {
	readonly draft: CardDraft;
	/** The fields to ask. */
	only = $state<string[]>([]);
	/** The answer to `question`. */
	isSame = $state<boolean | null>(null);
	/** Said when it was not answered. */
	questionError = $state('');
	isSaved = $state(false);
	/** `question` as it was when it began to be saved. Once saved, the fields would open. */
	#held = $state.raw<{ question: string | null } | null>(null);

	constructor(card: Card) {
		this.draft = new CardDraft(card);
	}
	get code(): CardCode {
		return this.draft.card.code;
	}
	/** "Is this still right?" Null when there is no such question. */
	get question(): string | null {
		return this.#held === null ? toConfirm(this.draft.card) : this.#held.question;
	}
	/** Whether its fields are to be filled in, or only a question answered. */
	get isOpen(): boolean {
		return this.question === null || this.isSame === false;
	}
	async save(privacyId: number): Promise<void> {
		this.#held = { question: this.question };
		this.isSaved = (await this.draft.save(privacyId)) !== null;
		if (this.isSaved) return;
		this.#held = null;
		// "Continua igual", and something in it is wrong: they have to see it.
		if (Object.keys(this.draft.errors).length > 0) this.isSame = false;
	}
	answer(isSame: boolean): void {
		this.isSame = isSame;
		this.questionError = '';
	}
}

export class MissingData {
	groups = $state<Group[]>([]);
	#cards: Card[];

	/** @param isEverything also what is there already: HR asked for something, and it may be any of it */
	constructor(cards: Card[], missing: Missing[], isEverything = false) {
		this.#cards = cards;
		for (const { card, field } of missing) this.#ask(card, field);
		if (isEverything) for (const card of cards) for (const [field, { is_required }] of Object.entries(card.fields)) if (is_required) this.#ask(card.code, field);
	}

	/** "items.0.year" asks for "items": a list is filled in whole. */
	#ask(code: CardCode, path: string): Group | null {
		const card = this.#cards.find((other) => other.code === code);
		if (card === undefined) return null;
		let group = this.groups.find((other) => other.code === code);
		if (group === undefined) {
			group = new Group(card);
			const place = ({ code: one }: Group) => this.#cards.findIndex((other) => other.code === one);
			this.groups = [...this.groups, group].sort((one, other) => place(one) - place(other));
		}
		const field = path.split('.')[0];
		if (!group.only.includes(field)) group.only.push(field);
		return group;
	}

	get isDirty(): boolean {
		return this.groups.some((group) => (group.isSame !== null && !group.isSaved) || group.draft.changed.length > 0);
	}

	/** Checks all of it, so that everything wrong is said at once. */
	checkAll(): boolean {
		let isRight = true;
		for (const group of this.groups) {
			if (!group.isOpen) {
				group.questionError = group.isSame === null ? 'Diga se continua igual.' : '';
				if (group.isSame === null) isRight = false;
			} else if (group.draft.checkAll() !== null) isRight = false;
		}
		return isRight;
	}

	/** Saves each card. False: something is left, and it says what next to the field. */
	async save(privacyId: number): Promise<boolean> {
		if (!this.checkAll()) return false;
		for (const group of this.groups) {
			// Saved a moment ago, when another one was refused.
			if (group.isSaved && group.draft.changed.length === 0) continue;
			await group.save(privacyId);
		}
		return this.groups.every((group) => group.isSaved);
	}
	/** Why it was not saved, when that is not about one field. */
	get failure(): string {
		return this.groups.find(({ draft }) => draft.failure !== '')?.draft.failure ?? '';
	}

	body(): Partial<Record<CardCode, { version: string; data: Record<string, unknown> }>> {
		const cards = this.groups.map(({ code, draft }) => [code, { version: draft.card.version, data: draft.data() }] as const);
		return Object.fromEntries(cards.filter(([, { data }]) => Object.keys(data).length > 0));
	}

	/** Errors of the server. One about something that was not asked appears, to be answered. */
	takeErrors(fields: Record<string, string>): void {
		// First every group, so that each then takes all of its own at once.
		for (const key of Object.keys(fields)) {
			const [code, ...path] = key.split('.');
			const group = path.length === 0 ? null : this.#ask(code as CardCode, path[0]);
			if (group !== null && group.question !== null) group.isSame = false;
		}
		for (const { code, draft } of this.groups) {
			const own = Object.entries(fields).filter(([key]) => key.startsWith(`${code}.`));
			draft.takeErrors(Object.fromEntries(own.map(([key, message]) => [key.slice(code.length + 1), message])));
		}
	}

	/**
	 * Something was saved on another device meanwhile. Each card that changed
	 * asks which version stays; the others keep what was typed.
	 *
	 * @return whether there is something to choose
	 */
	takeNewer(cards: Card[]): boolean {
		this.#cards = cards;
		let hasChoice = false;
		for (const { code, draft } of this.groups) {
			const now = cards.find((card) => card.code === code);
			if (now === undefined || now.version === draft.card.version) continue;
			draft.newer = now;
			hasChoice = true;
		}
		return hasChoice;
	}
}
