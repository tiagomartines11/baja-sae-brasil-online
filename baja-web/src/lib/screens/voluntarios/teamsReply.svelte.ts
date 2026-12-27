/**
 * The answer about teams while somebody signs up: is what they said before
 * still true? Whoever never said anything writes it now.
 */
export class TeamsReply {
	readonly before: string | null;
	isSame = $state<boolean | null>(null);
	text = $state('');
	error = $state('');

	constructor(before: string | null) {
		this.before = before;
		this.text = before ?? '';
		if (before === null) this.isSame = false;
	}
	get isDirty(): boolean {
		return this.isSame === false && this.text !== (this.before ?? '');
	}
	/** Null: it is still the same. */
	get toSend(): string | null {
		return this.isSame === true ? null : this.text.trim();
	}
	check(): boolean {
		if (this.isSame === null) this.error = 'Diga se continua igual.';
		else if (this.isSame === false && this.text.trim() === '') this.error = 'Escreva a sua ligação com equipes. Se não tem nenhuma, escreva "nenhuma".';
		else this.error = '';
		return this.error === '';
	}
	answer(isSame: boolean): void {
		this.isSame = isSame;
		this.error = '';
	}
}
