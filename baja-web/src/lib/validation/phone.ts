import { blank, right, wrong, type Checked } from './checked.ts';

/** The 67 area codes (DDD) of Brazil: first digit, then the second digits it goes with. */
const AREA_CODES = /^(1[1-9]|2[12478]|3[1-578]|4[1-9]|5[1345]|6[1-9]|7[134579]|8[1-9]|9[1-9])/;
const EXAMPLE = '(19) 99999-9999';

/**
 * A mobile phone, stored with the country: +5519999999999.
 *
 * Without a "+" it is Brazilian. Brazilian numbers must be mobile, because
 * that is how we reach somebody during an event. Of other countries we only
 * know that a number has 8 to 15 digits.
 */
export function checkPhone(typed: string): Checked {
	const text = typed.trim();
	if (text === '') return blank;
	if (!/^\+?[\d\s().\-/]+$/.test(text)) return wrong('O telefone só tem números.');

	const digits = text.replace(/\D/g, '');
	if (text.startsWith('+')) return digits.startsWith('55') ? brazilian(digits.slice(2)) : foreign(digits);
	const national = digits.replace(/^0+/, '');
	// 55 is also the area code of Santa Maria: it is the country only when the number is too long.
	return brazilian(national.length > 11 && national.startsWith('55') ? national.slice(2) : national);
}

function foreign(digits: string): Checked {
	if (digits.length < 8) return wrong('Faltam números no telefone. Escreva com o código do país.');
	if (digits.length > 15) return wrong('Há números a mais no telefone.');
	return right(`+${digits}`);
}

function brazilian(withZeros: string): Checked {
	const digits = withZeros.replace(/^0+/, '');
	if (digits.length === 8 || digits.length === 9) return wrong(`Falta o DDD. Exemplo: ${EXAMPLE}.`);
	if (digits.length < 8) return wrong(`Faltam números no telefone. Exemplo: ${EXAMPLE}.`);
	if (digits.length > 11) return wrong('Há números a mais no telefone. De outro país? Comece com + e o código dele.');
	if (!AREA_CODES.test(digits)) return wrong(`O DDD ${digits.slice(0, 2)} não existe.`);
	if (digits.length === 10 || digits[2] !== '9') return wrong(`Escreva um celular, com o 9 depois do DDD: ${EXAMPLE}.`);
	return right(`+55${digits}`, showPhone(`+55${digits}`));
}

/** "+5519999999999" to "(19) 99999-9999". Anything else stays as it is. */
export function showPhone(stored: string): string {
	return stored.replace(/^\+55(\d{2})(\d{5})(\d{4})$/, '($1) $2-$3');
}
