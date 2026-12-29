/*
 * Tests for formDraft.svelte.ts: saving while the person types, and "Enviar".
 * `session.send` is replaced by a stand-in that notes each call and answers
 * what the test says; the clock is the test's too.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import type { Question } from './answers';
import { FormDraft } from './formDraft.svelte.ts';

const question = (code: string, more: Partial<Question> = {}): Question => ({
	code, type: 'texto_curto', text: code, help: null, required: true, show_if: null, min: null, max: 100, whole_numbers: true,
	options: null, first_day: null, last_day: null, sensitive: false, agreement: null, is_cpf: false, is_parts: false, ...more
});
const NAME = question('nome');
const CPF = question('cpf', { is_cpf: true });
const PRIVACY = { id: 7, title: '', version: '1', url: null, body: null };

function open(cpf: string | null = null) {
	return new FormDraft(
		{ form: { version_id: 3, sections: [{ title: 'A', help: null, show_if: null, questions: [NAME, CPF] }] }, privacy: PRIVACY, answers: {}, saved: null, kept: [], cpf },
		'/x'
	);
}

const send = vi.spyOn(session, 'send');
const saved = (revision: number, notSaved = {}) => ({ saved_at: '2027-01-10T10:00:00-03:00', revision, not_saved: notSaved });

beforeEach(() => {
	vi.useFakeTimers();
	send.mockReset();
});
afterEach(() => void vi.useRealTimers());

describe('saving while the person types', () => {
	it('waits for a pause, instead of saving every letter', async () => {
		send.mockResolvedValue(saved(1));
		const draft = open();
		for (const text of ['A', 'An', 'Ana']) draft.set(NAME, text);
		await vi.advanceTimersByTimeAsync(2000);
		expect(send).toHaveBeenCalledTimes(1);
		expect(send).toHaveBeenCalledWith('PUT', '/x/draft', { answers: { nome: 'Ana' }, revision: null });
		expect(draft.hasUnsaved).toBe(false);
	});

	it('tells each save which one it follows, even when the first is slow', async () => {
		send.mockImplementationOnce(() => new Promise((done) => setTimeout(() => done(saved(1)), 5000)));
		send.mockResolvedValueOnce(saved(2));
		const draft = open();
		draft.set(NAME, 'Ana');
		await vi.advanceTimersByTimeAsync(2000);
		draft.set(NAME, 'Ana Teste');
		await vi.advanceTimersByTimeAsync(8000);
		expect(send.mock.calls.map((call) => call[2].revision)).toEqual([null, 1]);
	});

	it('keeps what was not saved, and saves it on the next try', async () => {
		send.mockRejectedValueOnce(new ApiError('Sem conexão.', 0, null));
		const draft = open();
		draft.set(NAME, 'Ana');
		await vi.advanceTimersByTimeAsync(2000);
		expect(draft.statusText).toBe('Não foi salvo. Sem conexão.');
		expect(draft.hasUnsaved).toBe(true);
		send.mockResolvedValueOnce(saved(1));
		await draft.save();
		expect(draft.status.kind).toBe('saved');
	});

	it('stops for good when another device is ahead', async () => {
		send.mockRejectedValueOnce(new ApiError('', 409, 'out_of_date'));
		const draft = open();
		draft.set(NAME, 'Ana');
		await vi.advanceTimersByTimeAsync(2000);
		draft.set(NAME, 'Ana Teste');
		await vi.advanceTimersByTimeAsync(2000);
		expect(send).toHaveBeenCalledTimes(1);
		expect(draft.status.kind).toBe('outdated');
	});
});

describe('leaving a field', () => {
	it('says what is wrong with it, and not that it is blank: they may come back', () => {
		const SEATS = question('lugares', { type: 'numero' });
		const draft = new FormDraft({ form: { version_id: 3, sections: [{ title: 'A', help: null, show_if: null, questions: [SEATS] }] }, privacy: PRIVACY, answers: {}, saved: null, kept: [] }, '/x');
		draft.leave(SEATS);
		expect(draft.errors).toEqual({});
		draft.set(SEATS, 'dois');
		draft.leave(SEATS);
		expect(draft.errors).toEqual({ lugares: 'Escreva só o número.' });
	});
});

describe('one box to agree, for two questions', () => {
	const TEXT = { id: 9, title: '', version: '1', url: null, body: null };
	const DIET = question('restricao', { sensitive: true, agreement: TEXT, required: false });
	const WHICH = question('qual', { sensitive: true, agreement: TEXT, show_if: { pergunta: 'restricao', respondida: true } });
	const openDiet = () => new FormDraft({ form: { version_id: 3, sections: [{ title: 'A', help: null, show_if: null, questions: [DIET, WHICH] }] }, privacy: null, answers: {}, saved: null, kept: [] }, '/x');

	it('sends the consent with each answer, also with one that opened after the box was ticked', async () => {
		send.mockResolvedValue({});
		const draft = openDiet();
		draft.setConsent(DIET, true);
		draft.set(DIET, 'outra');
		draft.set(WHICH, 'Pimenta');
		await draft.send();
		expect(send.mock.lastCall?.[2]).toMatchObject({ answers: { restricao: { valor: 'outra', consentimento: true }, qual: { valor: 'Pimenta', consentimento: true } } });
	});

	it('asks for it before sending, and one tick solves both', () => {
		const draft = openDiet();
		draft.set(DIET, 'outra');
		draft.set(WHICH, 'Pimenta');
		expect(draft.checkAll()).toBe(false);
		expect(Object.keys(draft.errors)).toEqual(['restricao', 'qual']);
		draft.setConsent(WHICH, true);
		expect(draft.errors).toEqual({});
		expect(draft.checkAll()).toBe(true);
	});

	it('does not complain when they leave the field: the box comes right after it', () => {
		const draft = openDiet();
		draft.set(DIET, 'outra');
		draft.leave(DIET);
		expect(draft.errors).toEqual({});
	});
});

describe('"Enviar"', () => {
	it('keeps a refusal that is not about one question, for the page to say whole', async () => {
		const draft = open('•••.456.789-••');
		draft.set(NAME, 'Ana');
		send.mockRejectedValue(new ApiError('Você já tem inscrição nesses dias.', 409, 'not_possible_now'));
		expect(await draft.send({ teams: null })).toBeNull();
		expect(draft.refusal).toBe('Você já tem inscrição nesses dias.');
		expect(draft.errors).toEqual({});
	});

	it('does not go to the server while something is missing, and says what', async () => {
		const draft = open();
		expect(await draft.send()).toBeNull();
		expect(send).not.toHaveBeenCalled();
		expect(Object.keys(draft.problems)).toEqual(['nome', 'cpf']);
	});

	it('sends the form without a CPF we already have', async () => {
		const draft = open('•••.456.789-••');
		draft.set(NAME, 'Ana');
		send.mockResolvedValue({ state: 'em_analise' });
		expect(await draft.send()).toEqual({ state: 'em_analise' });
		expect(send).toHaveBeenLastCalledWith('POST', '/x', { version_id: 3, privacy_id: 7, answers: { nome: 'Ana' } });
	});

	it('puts what the server refused next to its question, until it is answered again', async () => {
		const draft = open();
		draft.set(NAME, 'Ana');
		draft.set(CPF, '111');
		send.mockRejectedValue(new ApiError('', 422, 'invalid_fields', { cpf: 'CPF inválido: confira os números.' }));
		expect(await draft.send()).toBeNull();
		expect(draft.problems).toEqual({ cpf: 'CPF inválido: confira os números.' });
		draft.set(CPF, '222');
		expect(draft.problems).toEqual({});
	});
});
