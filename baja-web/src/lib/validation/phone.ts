import { right, withoutMarks, wrong, type Checked } from './checked.ts';

/** The 67 area codes (DDD) of Brazil. */
const AREA_CODES = /^(1[1-9]|2[12478]|3[1-578]|4[1-9]|5[1345]|6[1-9]|7[134579]|8[1-9]|9[1-9])/;

/**
 * A mobile phone, stored with the country: +5519999999999.
 *
 * Without a "+" it is Brazilian, and must be mobile: during an event we send
 * messages. Of another country we only know that it has 8 to 15 digits.
 */
export function checkPhone(typed: string): Checked {
	const phone = withoutMarks(typed).replace(/[()]/g, '');
	if (phone === '') return wrong('Escreva o seu celular, com o DDD.');
	if (!/^\+?\d+$/.test(phone)) return wrong('O telefone só tem números. Confira o que você digitou.');
	if (phone.startsWith('+') && !phone.startsWith('+55')) {
		return /^\+[1-9]\d{7,14}$/.test(phone) ? right(phone) : wrong('Confira o telefone: com o código do país, ele tem de 8 a 15 números.');
	}
	// 55 is also an area code: without the "+", it is the country only when there are digits enough.
	const hasCountry = phone.startsWith('+') || (phone.startsWith('55') && phone.length >= 12);
	const digits = (hasCountry ? phone.replace('+', '').slice(2) : phone).replace(/^0/, '');

	const error = brazilianProblem(digits);
	return error === null ? right(`+55${digits}`, showPhone(`+55${digits}`)) : wrong(error);
}

function brazilianProblem(digits: string): string | null {
	if (digits.length > 11) return 'Há números a mais no telefone. Se ele é de outro país, comece com + e o código do país.';
	if (digits.length === 8 || digits.length === 9) return 'Falta o DDD: os 2 números da sua região, como em (11) 91234-5678.';
	if (digits.length < 8) return 'Faltam números no telefone. Escreva o DDD e o celular, como em (11) 91234-5678.';
	if (!AREA_CODES.test(digits)) return 'Este DDD não existe. Confira os 2 primeiros números.';
	if (digits.length === 10) {
		return digits[2] < '6' ? 'Este parece ser um telefone fixo. Precisamos de um celular.' : 'Falta 1 número no celular. Depois do DDD, ele começa com 9.';
	}
	return digits[2] === '9' ? null : 'Depois do DDD, o celular começa com 9. Confira os números.';
}

/**
 * Where a conversation with this phone opens, or null when there is none or it
 * is not one that works. The number goes only there: never in an address of ours.
 */
export function whatsappAddress(phone: string | null): string | null {
	const stored = phone === null ? null : checkPhone(phone).stored;
	return stored === null ? null : `https://api.whatsapp.com/send?phone=${stored.slice(1)}`;
}

/** "+5519999999999" to "(19) 99999-9999". Anything else stays as it is. */
export function showPhone(stored: string): string {
	return stored.replace(/^\+55(\d{2})(\d{5})(\d{4})$/, '($1) $2-$3');
}
