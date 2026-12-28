/**
 * What may be a link of an event's page, said while the person types. The
 * server has the last word, with the same rules: baja-php/src/Baja/EventLinks/Link.php.
 * Both are tested with baja-php/tests/Unit/EventLinks/examples.json.
 */
export const LONGEST_NAME = 80;
const LONGEST_ADDRESS = 2000;

// The escapes are the control characters, which nobody sees and none may have.
/* eslint-disable no-control-regex */
/** https://, a name with a dot, perhaps a port, and then the rest. */
const ADDRESS = /^https:\/\/(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]*(?::\d{1,5})?(?:[/?#][^\s\\<>"\x00-\x1f\x7f]*)?$/i;
/** Control characters, and those that turn the direction of the text around. */
const NOT_IN_A_NAME = /[\x00-\x1f\x7f\u2028-\u202e\u2066-\u2069]/;
/* eslint-enable no-control-regex */

/** Counted as the server does: an emoji is one letter. */
const lengthOf = (text: string) => [...text].length;

/** What is wrong with it, or "" when nothing is. */
export function problemOfName(typed: string): string {
	const name = typed.trim();
	if (name === '') return 'Dê um nome ao link.';
	if (lengthOf(name) > LONGEST_NAME) return `Use até ${LONGEST_NAME} letras.`;
	if (NOT_IN_A_NAME.test(name)) return 'O nome tem um caractere invisível. Apague e digite de novo.';
	return '';
}

export function problemOfAddress(typed: string): string {
	const address = typed.trim();
	if (address === '') return 'Cole o endereço do link.';
	if (!/^https:\/\//i.test(address)) return 'O endereço precisa começar com https://.';
	if (lengthOf(address) > LONGEST_ADDRESS) return 'Este endereço é longo demais.';
	if (!ADDRESS.test(address)) return 'Este endereço não é válido. Abra a página e copie o endereço de novo.';
	return '';
}
