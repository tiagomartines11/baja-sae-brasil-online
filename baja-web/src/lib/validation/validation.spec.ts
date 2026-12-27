/*
 * Tests for the checks made while somebody fills in a form.
 *
 * Each check exists twice: here, so that a person sees a mistake at once, and
 * on the server, because anybody can send it anything. If the two disagreed,
 * somebody would read that everything is right and then be refused. So the
 * cases are in one list, docs/validation-cases.json, and both test suites go
 * through all of it. A new rule is a new line there, not here.
 *
 * Everything in the list is invented.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { Checked } from './checked';
import { checkCpf } from './cpf';
import { checkEmail } from './email';
import { checkPersonName } from './personName';
import { checkPhone, showPhone, whatsappAddress } from './phone';
import { checkEventYear, checkGraduationYear } from './year';

interface Case {
	campo: 'cpf' | 'telefone' | 'email' | 'nome' | 'ano_formacao' | 'ano_evento';
	entrada: string;
	/** Only with a year. */
	concluida?: boolean;
	este_ano?: number;
	guardado: string | null;
	mostrado: string | null;
	erro: string | null;
	sugestao: string | null;
}

const cases = JSON.parse(readFileSync(new URL('../../../../docs/validation-cases.json', import.meta.url), 'utf8')) as Case[];

const checks: Record<Case['campo'], (typed: string, of: Case) => Checked> = {
	cpf: checkCpf,
	telefone: checkPhone,
	email: checkEmail,
	nome: checkPersonName,
	ano_formacao: (typed, of) => checkGraduationYear(typed, of.concluida === true, of.este_ano),
	ano_evento: (typed, of) => checkEventYear(typed, of.este_ano)
};

describe('the cases shared with the server', () => {
	it.each(cases)('$campo: "$entrada"', (of) => {
		const checked = checks[of.campo](of.entrada, of);
		expect(checked).toEqual({ stored: of.guardado, shown: of.mostrado, error: of.erro, suggestion: of.sugestao });
		// What we show can be sent back, and is the same value.
		if (checked.shown !== null) expect(checks[of.campo](checked.shown, of).stored).toBe(of.guardado);
	});

	it('are all there: a list that lost half of them would still pass', () => {
		expect(cases.length).toBeGreaterThan(90);
		for (const campo of Object.keys(checks)) {
			const some = cases.filter((of) => of.campo === campo);
			expect(some.some((of) => of.erro === null)).toBe(true);
			expect(some.some((of) => of.erro !== null)).toBe(true);
		}
	});
});

it('accepts exactly the 67 area codes there are', () => {
	const known = Array.from({ length: 90 }, (_, index) => String(index + 10)).filter((code) => checkPhone(`${code}999999999`).error === null);
	expect(known).toHaveLength(67);
});

it('shows an old number we could not read just as it was written', () => {
	expect(showPhone('19 3333')).toBe('19 3333');
});

it('opens WhatsApp with the country and digits only, and not for a phone that does not work', () => {
	// As it is stored, and as it is shown.
	for (const phone of ['+5519999999999', '(19) 99999-9999']) expect(whatsappAddress(phone)).toBe('https://api.whatsapp.com/send?phone=5519999999999');
	expect(whatsappAddress('+351 912 345 678')).toBe('https://api.whatsapp.com/send?phone=351912345678');
	for (const phone of [null, '', '19 3333', '9111-11', '(19) 3333-4444']) expect(whatsappAddress(phone)).toBeNull();
});
