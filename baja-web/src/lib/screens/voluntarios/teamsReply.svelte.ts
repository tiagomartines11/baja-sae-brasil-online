/**
 * The answer about teams while somebody signs up: is what they said before
 * still true? Whoever never said anything answers now.
 */
import { TEAMS_QUESTION } from '#lib/screens/perfil/cards.ts';

/** Both null: they never answered. `has_tie` alone null: in words only, before there was a yes and a no. */
export interface TeamsBefore {
	has_tie: boolean | null;
	text: string | null;
}

export class TeamsReply {
	/** Null: they never answered. */
	readonly before: TeamsBefore | null;
	isSame = $state<boolean | null>(null);
	hasTie = $state<boolean | null>(null);
	text = $state('');
	error = $state('');

	constructor(before: TeamsBefore) {
		this.before = before.has_tie === null && before.text === null ? null : before;
		this.text = before.text ?? '';
		if (this.before === null) this.isSame = false;
	}
	get isDirty(): boolean {
		return this.isSame === false && (this.hasTie !== null || this.text !== (this.before?.text ?? ''));
	}
	/** Null: it is still the same. */
	get toSend(): { has_tie: boolean; text?: string } | null {
		if (this.isSame === true) return null;
		return this.hasTie === true ? { has_tie: true, text: this.text.trim() } : { has_tie: false };
	}
	check(): boolean {
		const { missing } = TEAMS_QUESTION;
		if (this.isSame === null) this.error = 'Diga se continua igual.';
		else if (this.isSame === false && this.hasTie === null) this.error = missing.has_tie;
		else if (this.isSame === false && this.hasTie === true && this.text.trim() === '') this.error = missing.text;
		else this.error = '';
		return this.error === '';
	}
	answer(isSame: boolean): void {
		this.isSame = isSame;
		this.error = '';
	}
	choose(hasTie: boolean): void {
		this.hasTie = hasTie;
		this.error = '';
	}
}
