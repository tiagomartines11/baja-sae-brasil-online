/**
 * What a check says about something typed.
 *
 * The server has the same checks (Baja\Validacao) and the last word: the page
 * only says it sooner. docs/validation-cases.json holds both to the same
 * answers, so a rule or a sentence changes there first.
 */
export interface Checked {
	/** As it is saved, or null when it is wrong. */
	stored: string | null;
	/** As people write it, or null when it is wrong. */
	shown: string | null;
	/** What is wrong and how to fix it, in Portuguese. A blank value is wrong too: whoever calls knows whether it is required. */
	error: string | null;
	/** Something the person may have meant. Never applied by itself. */
	suggestion: string | null;
}

export const wrong = (error: string): Checked => ({ stored: null, shown: null, error, suggestion: null });
export const right = (stored: string, shown = stored, suggestion: string | null = null): Checked => ({ stored, shown, error: null, suggestion });

/** A zero-width space comes along when somebody copies from a page, and \s does not have it. */
const SPACES = /[\s\u200B]+/gu;
export const withoutSpaces = (typed: string): string => typed.replace(SPACES, '');
/** No spaces at the ends, and one at a time in the middle. */
export const tidy = (typed: string): string => typed.replace(SPACES, ' ').trim();
/** The marks people write between digits, with every kind of dash a phone's keyboard has. */
export const withoutMarks = (typed: string): string => withoutSpaces(typed).replace(/[.\-\u2010-\u2015]/g, '');
