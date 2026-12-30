/*
 * Tests for texts.ts: what people read about a queue.
 *
 * The times are given in milliseconds, as the server sends them. They must be
 * shown on São Paulo's clock on any phone, also one set to another zone.
 */
import { describe, expect, it } from 'vitest';
import type { QueueChange } from '#lib/api/appClient.ts';
import type { Queue } from '#lib/api/types.ts';
import { historySentence, openingText, timeLeft } from './texts.ts';

const EIGHT = Date.parse('2027-03-31T08:00:00-03:00');
const HOUR = 3_600_000;

const queue = (values: Partial<Queue>): Queue => ({
	event: { id: '27BR', title: 'Nacional 2027', finished: false, test: false },
	id: 1,
	name: 'ICTS',
	open: false,
	opens_at_ms: null,
	closes_at_ms: null,
	allows_swap: true,
	allows_multiple: false,
	calls_while_waiting: true,
	wait_seconds: 120,
	...values
});

describe('openingText', () => {
	it('says whether the queue gives numbers now', () => {
		expect(openingText(queue({ open: true }), EIGHT)).toBe('Fila aberta');
		expect(openingText(queue({}), EIGHT)).toBe('Fila fechada');
	});

	it('says when it will change by itself', () => {
		expect(openingText(queue({ opens_at_ms: EIGHT }), EIGHT - HOUR)).toBe('Fila fechada. Abre: 08:00');
		expect(openingText(queue({ open: true, closes_at_ms: EIGHT + HOUR }), EIGHT)).toBe('Fila aberta até 09:00');
	});

	it('gives the day too when it is not today', () => {
		// "Abre: 08:00", read the evening before, would bring a team for nothing.
		expect(openingText(queue({ opens_at_ms: EIGHT }), EIGHT - 12 * HOUR)).toBe('Fila fechada. Abre: 31/03, 08:00');
	});

	it('says that the event is over', () => {
		expect(openingText(queue({ event: { id: '26BR', title: '', finished: true, test: false } }), EIGHT)).toBe('Evento encerrado');
	});
});

describe('timeLeft', () => {
	it('counts down to zero', () => {
		expect(timeLeft(EIGHT + 120_000, EIGHT)).toEqual({ text: '2:00', isOver: false });
		expect(timeLeft(EIGHT + 65_000, EIGHT)).toEqual({ text: '1:05', isOver: false });
	});

	it('does not say 0:00 while there is time', () => {
		expect(timeLeft(EIGHT + 200, EIGHT)).toEqual({ text: '0:01', isOver: false });
	});

	it('then counts how long ago it ended', () => {
		// The manager decides whether to go on waiting, so they need to know.
		expect(timeLeft(EIGHT, EIGHT)).toEqual({ text: '0:00', isOver: true });
		expect(timeLeft(EIGHT, EIGHT + 12_500)).toEqual({ text: '0:12', isOver: true });
	});

	it('shows hours when a queue lets cars take that long', () => {
		expect(timeLeft(EIGHT + 2 * HOUR, EIGHT)).toEqual({ text: '2:00:00', isOver: false });
	});
});

describe('historySentence', () => {
	const change = (values: Partial<QueueChange>): QueueChange => ({
		id: 1, at_ms: EIGHT, who: 'ana', action: 'status', number: 12, car: 7, from: 'waiting', to: 'attended', new_number: null, ...values
	});

	it('names who did it, and what', () => {
		expect(historySentence(change({}), 'bia')).toBe('ana atendeu a senha 12 (carro 7)');
	});

	it('says "Você" to the person who did it', () => {
		expect(historySentence(change({ to: 'at_door' }), 'ana')).toBe('Você pôs a senha 12 em espera na porta (carro 7)');
	});

	it('names both numbers of a swap', () => {
		expect(historySentence(change({ action: 'swapped', to: 'gave_up', new_number: 46 }), null)).toBe('ana trocou a senha 12 pela 46 (carro 7)');
	});

	it('works for something done without a name', () => {
		expect(historySentence(change({ who: null, action: 'configured', number: null, car: null }), null)).toBe('Alguém mudou a configuração da fila');
	});
});
