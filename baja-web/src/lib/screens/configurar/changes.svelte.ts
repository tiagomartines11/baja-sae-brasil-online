/**
 * What an editor of configs remembers of its own changes: for "Desfazer", and
 * to tell a press, which is answered at once, from typing, which waits.
 */
import { UndoStack } from './undo.ts';

export class Changes<Content> {
	/** How many can be undone. */
	length = $state(0);
	/** A press is answered at once; typing waits until it stops. */
	isPress = false;

	#undo = new UndoStack<Content>();
	/** What the editor knows. Something else was put there from outside: a backup, a copy, or another box of the page. */
	#known: Content;
	#isSame: (a: Content, b: Content) => boolean;

	constructor(start: Content, isSame: (a: Content, b: Content) => boolean) {
		this.#known = start;
		this.#isSame = isSame;
	}

	/** @param mark says which box; '' for a press, which is always undone alone */
	remember(before: Content, next: Content, mark: string): void {
		this.#undo.remember(before, mark);
		this.length = this.#undo.length;
		this.isPress = mark === '';
		this.#known = next;
	}

	/** Called with what is there now, whenever it changes: what came from outside can be undone too. */
	see(now: Content): void {
		if (this.#isSame(now, this.#known)) return;
		this.#undo.remember(this.#known, '');
		this.length = this.#undo.length;
		this.#known = now;
	}

	/** What there was before the last change; null when there is none. */
	undo(): Content | null {
		const before = this.#undo.undo();
		this.length = this.#undo.length;
		if (before === null) return null;
		this.isPress = true;
		this.#known = before;
		return before;
	}
}
