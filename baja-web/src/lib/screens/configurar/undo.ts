/**
 * "Desfazer": what the config was before, whichever view changed it: its text,
 * and for a resultado also its provas.
 *
 * Typing in one box is undone in one go, not letter by letter: changes with
 * the same mark that follow each other closely are kept as one.
 */
const TOGETHER_MS = 1200;
/** Of texts of some 20 KB: enough for a day's work, and no weight in memory. */
const MOST = 300;

export class UndoStack<Content> {
	#before: Content[] = [];
	#mark = '';
	#at = 0;

	/** @param mark says which box; '' for a change that is always undone alone */
	remember(before: Content, mark: string, now = Date.now()) {
		const goesOn = mark !== '' && mark === this.#mark && now - this.#at < TOGETHER_MS;
		this.#mark = mark;
		this.#at = now;
		if (goesOn) return;
		this.#before.push(before);
		if (this.#before.length > MOST) this.#before.shift();
	}

	/** What there was before the last change; null when there is none. */
	undo(): Content | null {
		this.#mark = '';
		return this.#before.pop() ?? null;
	}

	get length(): number {
		return this.#before.length;
	}
}
