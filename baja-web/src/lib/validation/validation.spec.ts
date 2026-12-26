/*
 * Tests for the checks made while somebody fills in a form.
 *
 * The answers the server must give too are in docs/validation-cases.json.
 * Here is only what those cases do not say: the arithmetic of a CPF, the
 * area codes, and the years. Every number here is invented.
 */
import { describe, expect, it } from 'vitest';
import { checkCpf } from './cpf';
import { checkEmail } from './email';
import { checkPersonName } from './personName';
import { checkPhone, showPhone } from './phone';
import { checkGraduationYear } from './year';

describe('nothing typed', () => {
	it('is never wrong: whether a field is required is another question', () => {
		for (const check of [checkCpf, checkEmail, checkPersonName, checkPhone]) expect(check('  ')).toMatchObject({ stored: null, error: null });
	});
});

describe('CPF', () => {
	it.each(['529.982.247-25', '52998224725', ' 529 982 247 25 '])('accepts %s', (typed) => {
		expect(checkCpf(typed)).toMatchObject({ stored: '52998224725', shown: '529.982.247-25', error: null });
	});

	it('says how many digits are missing, or are too many', () => {
		expect(checkCpf('529.982.247').error).toBe('Faltam 2 números no CPF.');
		expect(checkCpf('529.982.247-2').error).toBe('Falta 1 número no CPF.');
		expect(checkCpf('529.982.247-255').error).toBe('Há 1 número a mais no CPF.');
	});

	it.each(['529.982.247-26', '111.111.111-11'])('refuses %s, whose last digits do not match or that is nobody’s', (typed) => {
		expect(checkCpf(typed).error).toContain('não existe');
	});
});

describe('phone', () => {
	it.each([
		'(19) 99999-9999',
		'19999999999',
		'(019) 99999-9999',
		'+55 19 99999-9999',
		'5519999999999'
	])('reads %s as the same number', (typed) => {
		expect(checkPhone(typed)).toMatchObject({ stored: '+5519999999999', shown: '(19) 99999-9999', error: null });
	});

	it('knows that 55 can also be an area code', () => {
		expect(checkPhone('55 99999-9999').stored).toBe('+5555999999999');
	});

	it('accepts exactly 67 area codes', () => {
		const known = Array.from({ length: 100 }, (_, code) => String(code).padStart(2, '0')).filter((code) => code[0] !== '0' && checkPhone(`${code}999999999`).error === null);
		expect(known).toHaveLength(67);
	});

	it('says what is missing', () => {
		expect(checkPhone('99999-9999').error).toContain('Falta o DDD');
		expect(checkPhone('(20) 99999-9999').error).toBe('O DDD 20 não existe.');
		expect(checkPhone('(19) 3333-3333').error).toContain('com o 9 depois do DDD');
		expect(checkPhone('liga no fixo').error).toBe('O telefone só tem números.');
	});

	it('takes a number of another country as it is', () => {
		expect(checkPhone('+351 912 345 678')).toMatchObject({ stored: '+351912345678', error: null });
		expect(checkPhone('+351 912').error).not.toBeNull();
	});

	it('shows an old number we could not read just as it was written', () => {
		expect(showPhone('19 3333')).toBe('19 3333');
	});
});

describe('e-mail', () => {
	it('suggests, and never changes what was typed', () => {
		expect(checkEmail('ana@gmial.com')).toEqual({ stored: 'ana@gmial.com', shown: 'ana@gmial.com', error: null, suggestion: 'ana@gmail.com' });
		expect(checkEmail('ana@example.com').suggestion).toBeNull();
	});

	it.each(['ana', 'ana@', '@example.com', 'ana@example', 'ana b@example.com', 'a@b@example.com'])('refuses %s', (typed) => {
		expect(checkEmail(typed).error).not.toBeNull();
	});
});

describe('name', () => {
	it('suggests capitals only when all the letters have the same size', () => {
		expect(checkPersonName('ANA MARIA DOS SANTOS E SILVA').suggestion).toBe('Ana Maria dos Santos e Silva');
		expect(checkPersonName("joana d'ávila").suggestion).toBe("Joana D'Ávila");
		expect(checkPersonName('Ana de Souza').suggestion).toBeNull();
	});

	it('wants the family name too', () => {
		expect(checkPersonName('Ana').error).toContain('sobrenome');
		expect(checkPersonName('Ana 2').error).toContain('números');
	});
});

describe('year of graduation', () => {
	const in2027 = (typed: string, isFinished: boolean) => checkGraduationYear(typed, isFinished, 2027).error;

	it('goes with what was said about the course', () => {
		expect(in2027('2027', true)).toBeNull();
		expect(in2027('2027', false)).toBeNull();
		expect(in2027('2028', true)).toContain('ainda não chegou');
		expect(in2027('2026', false)).toContain('já passou');
	});

	it('refuses a year nobody means', () => {
		expect(in2027('27', true)).toContain('4 números');
		expect(in2027('1027', true)).not.toBeNull();
		expect(in2027('2077', false)).not.toBeNull();
	});
});
