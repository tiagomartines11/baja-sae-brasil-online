/**
 * What a check says about something typed.
 *
 * The server has the same rules (Baja\Validacao) and has the last word: the
 * page only says it sooner. docs/validation-cases.json holds both to the same
 * answers.
 */
export interface Checked {
	/** As it is saved, or null when it is blank or wrong. */
	stored: string | null;
	/** As the page writes it, or null when it is blank or wrong. */
	shown: string | null;
	/** What is wrong and how to fix it, in Portuguese. */
	error: string | null;
	/** Something the person may have meant. Never applied by itself. */
	suggestion: string | null;
}

export const blank: Checked = { stored: null, shown: null, error: null, suggestion: null };
export const wrong = (error: string): Checked => ({ ...blank, error });
export const right = (stored: string, shown = stored, suggestion: string | null = null): Checked => ({ stored, shown, error: null, suggestion });

/** The typed text without spaces at the ends or repeated in the middle. */
export const tidy = (typed: string): string => typed.trim().replace(/\s+/g, ' ');
