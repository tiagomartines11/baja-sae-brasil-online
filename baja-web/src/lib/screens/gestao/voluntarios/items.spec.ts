import { describe, expect, it } from 'vitest';
import { goingLine, standing, updated, type PersonItem, type RoundItem } from './items.ts';

const DEADLINE = '2099-02-20T23:59:59-03:00';
const item = (change: Partial<PersonItem> = {}): PersonItem => ({ id: 1, name: 'Camiseta e hotel', kind: 'perguntas', deadline: DEADLINE, is_done: false, is_late: false, document: null, mark: 'a', ...change });
const round = (change: Partial<RoundItem> = {}): RoundItem => ({ id: 1, name: 'Camiseta e hotel', kind: 'perguntas', deadline: DEADLINE, done: 12, missing: 148, late: 3, ...change });

describe('how an item is going', () => {
	it('says how many did it, how many did not, and who is late', () => {
		expect(goingLine(round())).toBe('12 de 160 já fizeram. Faltam 148, 3 com atraso. Prazo: 20/02 às 23:59.');
		expect(goingLine(round({ done: 1, missing: 1, late: 0, deadline: null }))).toBe('1 de 2 já fez. Falta 1. Sem prazo.');
		expect(goingLine(round({ missing: 0, late: 0 }))).toBe('12 de 12 já fizeram. Prazo: 20/02 às 23:59.');
	});
});

describe('one item of one person', () => {
	it('says what is missing and until when', () => {
		expect(standing(item())).toBe('Falta responder. Prazo: 20/02 às 23:59');
		expect(standing(item({ kind: 'confirmacao', is_late: true }))).toBe('Falta confirmar. Atrasado: o prazo era 20/02 às 23:59');
		expect(standing(item({ is_done: true }))).toBe('Respondeu');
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
