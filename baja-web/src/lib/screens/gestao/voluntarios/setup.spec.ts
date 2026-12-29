import { describe, expect, it } from 'vitest';
import { notFoundLine } from './rounds.ts';
import { closingLine, deadlineLine, openingLine, partOf, readReminders, solvedAt, type SetupNote } from './setup.ts';

const now = new Date('2027-01-05T10:00:00-03:00');

describe('what HR reads before opening or closing', () => {
	const dates = { opens_at: '2027-01-07T09:00:00-03:00', closes_at: '2027-01-19T23:59:59-03:00' };
	// Two days before the date, pressing the button does not start anything yet. It must say so.
	it('before the date, it opens by itself', () => expect(openingLine(dates, now)).toBe('Abrem sozinhas em 07/01 às 09:00. Até lá ninguém consegue se inscrever. Fecham sozinhas em 19/01 às 23:59.'));
	it('after the date, or without one, it opens now', () => {
		expect(openingLine(dates, new Date('2027-01-08T10:00:00-03:00'))).toMatch(/^Abrem agora/);
		expect(openingLine({ opens_at: null, closes_at: null }, now)).toBe('Abrem agora, assim que você confirmar. Não há data para fechar.');
	});
	// Whoever is half way through loses the chance to send: HR has to know how many they are.
	it('says who is left half way', () => {
		expect(closingLine({ started: 1 })).toContain('1 pessoa começou e não enviou: ela não vai mais poder enviar.');
		expect(closingLine({ started: 0 })).toContain('Ninguém está no meio de uma inscrição.');
	});
});

describe('where each thing that is missing is solved', () => {
	const at = (about: SetupNote['about'], round: number | null = null) => solvedAt({ about, round, text: '' }, 'BAJA', 3);
	it('leads to the page', () => {
		expect(at('dates')).toBe('/gestao/voluntarios/preparar/datas?prog=BAJA&evento=3');
		expect(at('emails')).toBe('/gestao/voluntarios/preparar/textos?prog=BAJA&evento=3');
		expect(at('confirmation', 12)).toBe('/gestao/voluntarios/preparar/parte?prog=BAJA&evento=3&rodada=12');
		expect(at('notes', 12)).toBe('/gestao/voluntarios/selecao/alocacao/grupos?prog=BAJA&rodada=12');
	});
	// The questions still change only with the file: a link would lead nowhere useful.
	it('or says it is not on screen', () => expect([at('form'), at('program')]).toEqual([null, null]));
});

describe('the deadline of an item', () => {
	it('in words', () => {
		expect(deadlineLine({ deadline: '2027-02-10T23:59', reminders: '7,3,1' })).toBe('Até 10/02/2027 às 23:59. Lembretes 7, 3 e 1 dia antes.');
		expect(deadlineLine({ deadline: '2027-02-10T18:00', reminders: '5' })).toBe('Até 10/02/2027 às 18:00. Lembretes 5 dias antes.');
		expect(deadlineLine({ deadline: '2027-02-10T18:00', reminders: null })).toBe('Até 10/02/2027 às 18:00. Sem lembretes.');
		expect(deadlineLine({ deadline: null, reminders: null })).toBe('Sem prazo.');
	});
	// People write a list in many ways. The API takes only one.
	it.each([['7, 3, 1', '7,3,1'], ['1 3 7', '7,3,1'], ['7, 3 e 1', '7,3,1'], ['', null], ['uma semana', undefined], ['100', undefined]])('reads "%s"', (typed, days) => expect(readReminders(typed)).toBe(days));
});

it('says which activities found no prova or queue in the event of the site', () => {
	expect(notFoundLine([])).toBe('');
	expect(notFoundLine([{ activity: 'Suspensão', kind: 'prova', name_before: 'SUSP' }, { activity: 'Freios', kind: null, name_before: null }])).toContain('Suspensão (prova SUSP); Freios.');
});

// On a phone the list of parts is narrow: the name of the event, which is written above it, would leave no room for what matters.
it('says only what sets a sign-up apart', () => {
	expect(partOf('Nacional 2027, comissários', 'Nacional 2027')).toBe('comissários');
	expect(partOf('Nacional 2027', 'Nacional 2027')).toBe('Nacional 2027');
	expect(partOf('Comissários', 'Nacional 2027')).toBe('Comissários');
});
