/*
 * Tests for answers.ts: from what is on the screen to what is sent, and which
 * questions are shown meanwhile.
 */
import { describe, expect, it } from 'vitest';
import { answerLines, answersToSend, consentsAfter, describe as describeAnswer, fieldStates, isSettled, lacksConsent, problemWith, sharesConsent, shownSections, type Form, type Question } from './answers';

/** A question with nothing special, except what the test says. */
function question(code: string, type: Question['type'], more: Partial<Question> = {}): Question {
	return {
		code, type, text: `Pergunta ${code}`, help: null, required: false, show_if: null, min: null, max: null, whole_numbers: true,
		options: null, first_day: null, last_day: null, sensitive: false, agreement: null, is_cpf: false, is_parts: false, ...more
	};
}
function form(...sections: Question[][]): Form {
	return { version_id: 1, sections: sections.map((questions, i) => ({ title: `Parte ${i + 1}`, help: null, show_if: null, questions })) };
}

const TEAM = form(
	[question('foi-equipe', 'sim_nao'), question('equipe', 'texto_curto', { show_if: { pergunta: 'foi-equipe', igual: true } })],
	[question('cargo', 'texto_curto', { show_if: { pergunta: 'equipe', respondida: true } })]
);

describe('shownSections', () => {
	const codes = (states: ReturnType<typeof fieldStates>) => shownSections(TEAM, states).map((s) => s.questions.map((q) => q.code));

	it('opens a question when the one before it gets the right answer', () => {
		expect(codes(fieldStates(TEAM, {}, []))).toEqual([['foi-equipe']]);
		expect(codes(fieldStates(TEAM, { 'foi-equipe': true }, []))).toEqual([['foi-equipe', 'equipe']]);
	});

	it('closes everything that depended on an answer, also what was typed there', () => {
		// "Yes", a team and then "no": the team is still in the field, hidden.
		// It must not go on opening the next question.
		expect(codes(fieldStates(TEAM, { 'foi-equipe': false, equipe: 'Equipe Inventada' }, []))).toEqual([['foi-equipe']]);
	});

	it('does not send what is hidden', () => {
		expect(answersToSend(TEAM, fieldStates(TEAM, { 'foi-equipe': false, equipe: 'Equipe Inventada' }, []))).toEqual({ 'foi-equipe': false });
	});

	it('keeps the number of a section, whatever is hidden before it', () => {
		const second = form([question('a', 'texto_curto', { show_if: { pergunta: 'x', igual: true } })], [question('b', 'texto_curto')]);
		expect(shownSections(second, fieldStates(second, {}, [])).map((s) => s.number)).toEqual([2]);
	});
});

describe('answers saved before, which the page never sees', () => {
	const DIET = form([
		question('restricao', 'varias', { sensitive: true, options: [{ code: 'outra', label: 'Outra' }] }),
		question('qual', 'texto_curto', { sensitive: true, required: true, show_if: { pergunta: 'restricao', um_de: ['outra'] } })
	]);

	it('asks the server to keep them', () => {
		expect(answersToSend(DIET, fieldStates(DIET, {}, ['restricao', 'qual']))).toEqual({ restricao: { manter: true }, qual: { manter: true } });
	});

	it('shows a question it cannot decide about only when the server asks for it', () => {
		const states = fieldStates(DIET, {}, ['restricao']);
		const shown = (errors = {}) => shownSections(DIET, states, errors)[0].questions.map((q) => q.code);
		expect(shown()).toEqual(['restricao']);
		expect(shown({ qual: 'Responda esta pergunta.' })).toEqual(['restricao', 'qual']);
	});

	it('sends a new one with its consent', () => {
		const states = fieldStates(DIET, {}, []);
		states.restricao = { value: ['outra'], consent: true, keepsSaved: false };
		expect(answersToSend(DIET, states).restricao).toEqual({ valor: ['outra'], consentimento: true });
	});
});

describe('problemWith (what the page can already tell)', () => {
	const state = (value: string | boolean) => ({ value, consent: false, keepsSaved: false });

	it('asks for a required answer, unless we already have it', () => {
		const cpf = question('cpf', 'texto_curto', { required: true, is_cpf: true });
		expect(problemWith(cpf, state('  '), false)).toBe('Responda esta pergunta.');
		expect(problemWith(cpf, state(''), true)).toBeNull();
	});

	it('takes "no" for an answer, but not an unticked "I agree"', () => {
		expect(problemWith(question('x', 'sim_nao', { required: true }), state(false), false)).toBeNull();
		expect(problemWith(question('x', 'aceite', { required: true }), state(false), false)).toContain('aceitar');
	});

	it('understands 7,5 and 7.5, and refuses words', () => {
		const hours = question('horas', 'numero');
		expect(answersToSend(form([hours]), { horas: state('7,5') })).toEqual({ horas: 7.5 });
		expect(answersToSend(form([hours]), { horas: state('7.5') })).toEqual({ horas: 7.5 });
		expect(problemWith(hours, state('umas sete'), false)).toBe('Escreva só o número.');
	});

	it('asks for consent before a sensitive answer is sent', () => {
		expect(problemWith(question('dieta', 'texto_curto', { sensitive: true }), state('Vegana'), false)).toContain('concorda');
	});
});

/*
 * "Você tem restrição alimentar?" and "Qual?" are about the same thing, and
 * have the same text to agree with. People read it twice before, and had to
 * tick two boxes. Now the text comes once, after the last of the two.
 */
describe('one consent for questions in a row', () => {
	const text = (id: number) => ({ id, title: '', version: '1', url: null, body: null });
	const about = (code: string, id: number, more: Partial<Question> = {}) => question(code, 'texto_curto', { sensitive: true, agreement: text(id), ...more });
	const codes = (questions: Question[]) => questions.map(({ code }) => code);
	/** Where each box is, and for which questions: { "after this one": [these] }. */
	const boxes = (of: Form, answers: Record<string, unknown> = {}, kept: string[] = []) => {
		const states = fieldStates(of, answers, kept);
		return Object.fromEntries(shownSections(of, states).flatMap((section) => [...consentsAfter(of, states, section.questions)].map(([after, together]) => [after, codes(together)])));
	};

	const DIET = form([
		question('restricao', 'varias', { sensitive: true, agreement: text(1), options: [{ code: 'gluten', label: 'Sem glúten' }, { code: 'outra', label: 'Outra' }] }),
		about('qual', 1, { required: true, show_if: { pergunta: 'restricao', um_de: ['outra'] } })
	]);

	it('comes after the only question on the screen, and after "Qual?" once that opens', () => {
		expect(boxes(DIET)).toEqual({ restricao: ['restricao'] });
		expect(boxes(DIET, { restricao: ['outra'] })).toEqual({ qual: ['restricao', 'qual'] });
	});

	it('is another one for another text, in another section, or after a question that is not sensitive', () => {
		expect(boxes(form([about('a', 1), about('b', 2)]))).toEqual({ a: ['a'], b: ['b'] });
		expect(boxes(form([about('a', 1)], [about('b', 1)]))).toEqual({ a: ['a'], b: ['b'] });
		expect(boxes(form([about('a', 1), question('nome', 'texto_curto'), about('b', 1)]))).toEqual({ a: ['a'], b: ['b'] });
		expect(boxes(form([question('nome', 'texto_curto')]))).toEqual({});
	});

	it('is not asked again for an answer we have already', () => {
		expect(boxes(DIET, {}, ['restricao'])).toEqual({});
	});

	it('knows the questions that are hidden too', () => {
		expect(codes(sharesConsent(DIET, DIET.sections[0].questions[0]))).toEqual(['restricao', 'qual']);
	});

	it('is missing only where something was answered', () => {
		const [diet, which] = DIET.sections[0].questions;
		const states = fieldStates(DIET, { restricao: ['outra'] }, []);
		expect([lacksConsent(diet, states.restricao), lacksConsent(which, states.qual)]).toEqual([true, false]);
		states.restricao.consent = true;
		expect(lacksConsent(diet, states.restricao)).toBe(false);
	});
});

describe('reading an answer', () => {
	it('shows names, not codes, and numbers the preferences', () => {
		const order = question('pref', 'ordem', { options: [{ code: 'box', label: 'Boxes' }, { code: 'pista', label: 'Pista' }] });
		expect(answerLines(order, { value: ['pista', 'box'], consent: false, keepsSaved: false })).toEqual(['1. Pista', '2. Boxes']);
	});

	it('does not say that a hidden answer was given: it may have been left blank', () => {
		expect(describeAnswer('varias', null)).toEqual(['Por segurança, esta resposta não aparece aqui.']);
	});

	it('writes days and dates the Brazilian way', () => {
		expect(describeAnswer('dias', ['2027-03-19'])).toEqual(['sex., 19/03']);
		expect(describeAnswer('data', '2027-03-19')).toEqual(['19/03/2027']);
		expect(describeAnswer('disponibilidade', { periodos: [{ inicio: '2027-03-19 12:00:00', fim: '2027-03-20 00:00:00', nota: null }] })).toEqual(['sex., 19/03: tarde']);
	});
});

describe('which parts of the event', () => {
	const parts = (...codes: string[]) => question('rodadas', 'varias', { is_parts: true, required: true, options: codes.map((code) => ({ code, label: code })) });
	const when = question('quando', 'texto_curto', { show_if: { pergunta: 'rodadas', um_de: ['presencial'] } });

	it('is not asked when there is only one, and what depends on it is open', () => {
		const event = form([parts('presencial'), when]);
		// A draft from when there was another part, now gone.
		const states = fieldStates(event, { rodadas: ['relatorios'] }, []);
		expect(isSettled(event.sections[0].questions[0])).toBe(true);
		expect(answersToSend(event, states)).toEqual({ rodadas: ['presencial'] });
		expect(shownSections(event, states)[0].questions.map((q) => q.code)).toContain('quando');
	});

	it('is asked when there are two, and a single box to tick is still theirs to tick', () => {
		const event = form([parts('presencial', 'relatorios')]);
		expect(answersToSend(event, fieldStates(event, {}, []))).toEqual({});
		expect(isSettled(question('maior', 'varias', { required: true, options: [{ code: 'sim', label: 'Tenho mais de 18 anos' }] }))).toBe(false);
	});
});
