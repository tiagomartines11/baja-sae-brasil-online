import { describe, expect, it } from 'vitest';
import { answerName, goingLine, standing, totalLines, updated, type PersonItem, type RoundItem } from './items.ts';

const DEADLINE = '2099-02-20T23:59:59-03:00';
const item = (change: Partial<PersonItem> = {}): PersonItem => ({ id: 1, name: 'Camiseta e hotel', kind: 'perguntas', deadline: DEADLINE, is_done: false, is_late: false, cannot: false, document: null, mark: 'a', ...change });
const round = (change: Partial<RoundItem> = {}): RoundItem => ({ id: 1, name: 'Camiseta e hotel', kind: 'perguntas', deadline: DEADLINE, done: 12, missing: 148, late: 3, ...change });

describe('how an item is going', () => {
	it('says how many did it, how many did not, and who is late', () => {
		expect(goingLine(round())).toBe('12 de 160 já fizeram. Faltam 148, 3 com atraso. Prazo: 20/02 às 23:59.');
		expect(goingLine(round({ done: 1, missing: 1, late: 0, deadline: null }))).toBe('1 de 2 já fez. Falta 1. Sem prazo.');
		expect(goingLine(round({ missing: 0, late: 0 }))).toBe('12 de 12 já fizeram. Prazo: 20/02 às 23:59.');
		expect(goingLine(round({ kind: 'alocacao', done: 0, missing: 0, late: 0 }))).toBe('Ainda não pedimos isto a ninguém.');
	});
});

describe('the totals of an item', () => {
	it('keeps who did not confirm apart from who said nothing', () => {
		expect(totalLines({ name: 'Alimentação', answered: 120, unconfirmed: 25, silent: 1, is_for_kitchen: true, questions: [] })).toEqual(['120 pessoas responderam', '25 pessoas disseram na inscrição e ainda não confirmaram', '1 pessoa ainda não respondeu nada']);
		expect(totalLines({ name: 'Alimentação', answered: 1, unconfirmed: 1, silent: 0, is_for_kitchen: true, questions: [] })).toEqual(['1 pessoa respondeu', '1 pessoa disse na inscrição e ainda não confirmou', '0 pessoas ainda não responderam nada']);
		// About food, for who may not read the answers.
		expect(totalLines({ name: 'Alimentação', answered: 120, unconfirmed: null, silent: 26, is_for_kitchen: true, questions: null })).toEqual(['120 pessoas responderam', '26 pessoas ainda não responderam']);
	});
	it('names the answers that are not an option of the question', () => {
		expect(answerName({ kind: 'option', label: 'Sem glúten', people: 9 })).toBe('Sem glúten');
		expect(answerName({ kind: 'few', label: 'outros', people: 2 })).toBe('Outras, de poucas pessoas');
	});
});

describe('one item of one person', () => {
	it('says what is missing and until when', () => {
		expect(standing(item())).toBe('Falta responder. Prazo: 20/02 às 23:59');
		expect(standing(item({ kind: 'confirmacao', is_late: true }))).toBe('Falta confirmar. Atrasado: o prazo era 20/02 às 23:59');
		expect(standing(item({ is_done: true }))).toBe('Respondeu');
	});
	it('does not say "missing" of who answered that they cannot', () => {
		expect(standing(item({ kind: 'alocacao' }))).toBe('Falta confirmar. Prazo: 20/02 às 23:59');
		expect(standing(item({ kind: 'alocacao', is_done: true }))).toBe('Confirmou');
		expect(standing(item({ kind: 'alocacao', cannot: true }))).toBe('Respondeu que não pode em algum dia');
	});
	it('says where a document is', () => {
		const document = (state: 'pendente' | 'enviado' | 'assinado' | 'recusado') => standing(item({ kind: 'documento', deadline: null, is_done: state === 'assinado', document: { state, address: null, received_on: null } }));
		expect([document('pendente'), document('enviado'), document('recusado'), document('assinado')]).toEqual(['Falta enviar para assinar', 'Enviado, falta assinar', 'Recusou assinar', 'Assinado']);
	});
	it('stays where it was after a change, and no other item joins it', () => {
		const now = [item({ id: 3 }), item({ id: 2, is_done: true, mark: 'b' })];
		expect(updated([item({ id: 2 })], now)).toEqual([now[1]]);
	});
});
