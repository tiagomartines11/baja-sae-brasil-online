import { right, withoutMarks, wrong, type Checked } from './checked.ts';

const LENGTH = 11;

/** A CPF ends in two digits worked out from the others, so most typing mistakes show. */
export function checkCpf(typed: string): Checked {
	const cpf = withoutMarks(typed);
	if (cpf === '') return wrong('Escreva o seu CPF.');
	if (!/^\d+$/.test(cpf)) return wrong('O CPF só tem números. Confira o que você digitou.');

	const missing = LENGTH - cpf.length;
	if (missing === 1) return wrong('Falta 1 número no CPF.');
	if (missing > 1) return wrong(`Faltam ${missing} números no CPF.`);
	if (missing === -1) return wrong('Há 1 número a mais no CPF.');
	if (missing < -1) return wrong(`Há ${-missing} números a mais no CPF.`);

	// 111.111.111-11 passes the sum, and is nobody's.
	const isRepeated = /^(\d)\1+$/.test(cpf);
	if (isRepeated || lastDigits(cpf.slice(0, 9)) !== cpf.slice(9)) return wrong('Este CPF não existe. Confira se algum número está trocado.');
	return right(cpf, cpf.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4'));
}

/** The two check digits: each is a weighted sum of all the digits before it. */
function lastDigits(firstNine: string): string {
	let digits = firstNine;
	for (let round = 0; round < 2; round++) {
		const sum = [...digits].reduce((total, digit, index) => total + Number(digit) * (digits.length + 1 - index), 0);
		digits += ((sum * 10) % 11) % 10;
	}
	return digits.slice(9);
}
