/**
 * "Show this only if...": the so_se of docs/voluntarios.md.
 *
 * The server decides again when the form is sent (Baja\Voluntario\Formulario\
 * Condicao). The same list of cases, baja-php/tests/fixtures/so-se.json, is
 * tested there and here, so the two cannot differ.
 */
export type Condition = Record<string, unknown> | null;

/** An answer that is saved but never sent back to the page: we know only that there is one. */
export const HIDDEN_ANSWER = Symbol('hidden answer');

/**
 * Does the condition hold? Null when it looks into an answer the page may not
 * see, and nobody here can tell.
 *
 * @param answer gives the answer of a question, by code; null when there is
 *   none, or when that question is not shown
 */
export function holds(condition: Condition, answer: (code: string) => unknown): boolean | null {
	if (condition === null) return true;
	if (Array.isArray(condition.todas)) {
		const parts = condition.todas.map((part) => holds(part, answer));
		return parts.includes(false) ? false : parts.includes(null) ? null : true;
	}
	if (Array.isArray(condition.qualquer)) {
		const parts = condition.qualquer.map((part) => holds(part, answer));
		return parts.includes(true) ? true : parts.includes(null) ? null : false;
	}
	const given = answer(String(condition.pergunta));
	if ('respondida' in condition) return (given !== null) === condition.respondida;
	if (given === null) return false;
	if (given === HIDDEN_ANSWER) return null;
	if ('um_de' in condition) {
		const wanted = condition.um_de as unknown[];
		return (Array.isArray(given) ? given : [given]).some((code) => wanted.includes(code));
	}
	if ('maior_que' in condition) return (given as number) > (condition.maior_que as number);
	if ('menor_que' in condition) return (given as number) < (condition.menor_que as number);
	return given === condition.igual;
}
