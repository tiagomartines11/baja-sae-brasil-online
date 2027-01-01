import { describe, expect, it } from 'vitest';
import {
	allocationPages, asksFor, dayLine, dayOf, dayState, emailLine, FILTERS, fullness, hasProblem, isCalled, isIn, linesOf, mayBeSaved, messagesToSend, namesOf, needsReason, openingDay, untoldLine, willRead,
	type AllocatedPerson, type AllocationDay, type AllocationLine
} from './allocation.ts';

/**
 * What HR reads on the pages of the allocation. No browser here: only the
 * functions that choose and write the words. All names are invented.
 */
const [FRI, SAT] = ['2099-03-20', '2099-03-21'];
const line = (change: Partial<AllocationLine> = {}): AllocationLine => ({
	id: 1, kind: 'asked', day: FRI, from: '08:00', to: '12:00', activities: [{ id: 5, name: 'Suspensão' }], committee: false, rank: null, credential: null, note: null,
	is_closed: false, places: 4, missing: 1, placed: [], ...change
});
const on = (person: number, warnings: string[] = []) => ({ person, since: null, warnings, must_move: false });
const ana: AllocatedPerson = { id: 7, name: 'Ana Téste', nickname: 'Naná', role: 'Juiz', photo: null, phone: null, has_confirmed: true, included: null, free: [{ day: SAT, periods: [] }] };

describe('the pages of the allocation', () => {
	it('who only reads has the five that show something and change nothing', () => {
		expect(allocationPages(false).every(({ isToRead }) => isToRead)).toBe(true);
		expect(allocationPages(false).map(({ name }) => name)).toEqual(['Mapa', 'Dia', 'Pessoas', 'Seleção', 'Presença']);
		expect(allocationPages(false).map(({ name }) => name)).not.toContain('Avisos');
		expect(allocationPages(true).length).toBeGreaterThan(5);
	});
});

describe('how many people still have to be told', () => {
	it('says it for one, for several, and when nobody was told anything', () => {
		expect(untoldLine({ untold: 3, told: 100 })).toEqual({ text: '3 pessoas têm mudanças e ainda não foram avisadas.', link: 'Ver quem' });
		expect(untoldLine({ untold: 1, told: 100 }).text).toBe('1 pessoa tem mudanças e ainda não foi avisada.');
		// Before the first sending, "3 changed" would be false: they never read anything.
		expect(untoldLine({ untold: 3, told: 0 })).toEqual({ text: 'Ninguém foi avisado ainda.', link: 'Avisar as pessoas' });
	});
	it('has no link when there is nobody to see', () => {
		expect(untoldLine({ untold: 0, told: 100 })).toEqual({ text: 'Não há nada para avisar agora.', link: null });
		expect(untoldLine({ untold: 0, told: 0 }).text).toBe('Ninguém tem atividade ainda.');
	});
});

describe('the board', () => {
	it('opens on today during the event, and on the first day otherwise', () => {
		expect(openingDay({ days: [FRI, SAT], now: { day: SAT, time: '09:00' } })).toBe(SAT);
		expect(openingDay({ days: [FRI, SAT], now: { day: '2099-01-10', time: '09:00' } })).toBe(FRI);
		expect(openingDay({ days: [], now: { day: SAT, time: '09:00' } })).toBeNull(); // reports have no days
	});
	it('puts the default activity last, and an extra place right after what was asked for', () => {
		const lines = [
			line({ id: 1, kind: 'default', activities: [{ id: 1, name: 'Apoio' }], places: null }),
			line({ id: 2, kind: 'extra' }),
			line({ id: 3 }),
			line({ id: 4, from: '07:00' }),
			line({ id: 5, day: SAT }),
			line({ id: 6, is_closed: true }) // nobody needs it and nobody is there
		];
		expect(linesOf({ lines }, FRI).map(({ id }) => id)).toEqual([4, 3, 2, 1]);
	});
	it('says how full a place is. The default one is never "missing" people', () => {
		expect(fullness(line({ placed: [on(1), on(2), on(3)] }))).toBe('3 de 4');
		expect(fullness(line({ kind: 'extra', placed: [on(1)], places: 1 }))).toBe('lugar extra');
		expect(fullness(line({ kind: 'default', placed: [on(1)], places: null }))).toBe('1 pessoa');
		expect(fullness(line({ kind: 'default', placed: [on(1)], places: 20 }))).toBe('1 de até 20');
		expect(dayState({ lines: [line({ missing: 2 }), line({ missing: 1 }), line({ kind: 'default', missing: 0 })] }, FRI)).toBe('faltam 3');
		expect(dayState({ lines: [line({ missing: 0 })] }, FRI)).toBe('completo');
		expect(dayState({ lines: [] }, FRI)).toBe('sem demanda');
	});
	it('says what a place asks for', () => {
		expect(asksFor(line({ rank: { id: 1, name: 'Juiz', only: true }, credential: { id: 1, name: 'CNH' } }))).toBe('Só Juiz, Com CNH');
		expect(asksFor(line({ rank: { id: 1, name: 'Juiz', only: false } }))).toBe('Juiz ou acima');
	});
	it('finds a person by a part of the name, without accents', () => {
		expect([isCalled(ana, 'teste'), isCalled(ana, ' NANA '), isCalled(ana, 'bia')]).toEqual([true, true, false]);
	});
	it('says what somebody does on a day, or that they are free, or cannot come', () => {
		const board = { lines: [line({ placed: [on(7, ['Fora do horário'])] })] };
		expect(dayOf(board, ana, FRI).text).toBe('Suspensão');
		expect(dayOf(board, ana, SAT)).toEqual({ text: 'Livre', line: null, canCome: true });
		expect(dayOf(board, ana, '2099-03-19').text).toBe('Não pode vir');
		// HR included them, and nobody asked which days they can come.
		const included = { by: 'rh_teste', at: '2099-03-18T09:00:00-03:00', reason: 'Faltou alguém', must_complete: false };
		expect(dayOf(board, { ...ana, free: [], included }, '2099-03-19').text).toBe('Não disse se pode');
		expect(dayOf({ lines: [] }, { ...ana, free: [] }, '2099-03-19').text).toBe('Não disse se pode');
		// Ana signed up, and works on the only day she can come. She has no free day left, and she did say that she cannot come on the 19th.
		expect(dayOf(board, { ...ana, free: [] }, '2099-03-19').text).toBe('Não pode vir');
		expect(hasProblem(board.lines[0])).toBe(true);
	});
});

describe('a change', () => {
	it('asks for a reason only for an extra place, or when something is not right', () => {
		expect([needsReason({ is_extra: false, confirm: [] }), needsReason({ is_extra: true, confirm: [] }), needsReason({ is_extra: false, confirm: ['Fora do horário'] })]).toEqual([false, true, true]);
	});
	it('writes a day as the person reads it', () => {
		expect(dayLine({ day: FRI, from: '10:42', to: '12:00', activities: ['Motor'], done: [] })).toBe('Motor, das 10:42 às 12:00');
		expect(dayLine(null)).toBe('Nenhuma atividade');
	});
	// The server refuses a message for somebody who is sent nothing, and then nothing is saved.
	it('sends a message only to who is told, and never an empty one', () => {
		expect(messagesToSend({ 7: ' Leve sapato fechado. ', 8: 'Oi', 9: '  ' }, [7, 9])).toEqual({ 7: 'Leve sapato fechado.' });
	});
	it('knows when a change may have been saved although no answer came', () => {
		expect([0, 502, 409, 422].map(mayBeSaved)).toEqual([true, true, false, false]);
	});
	it('names people', () => {
		expect([namesOf(['Ana']), namesOf(['Ana', 'Bruno']), namesOf(['Ana', 'Bruno', 'Caio'])]).toEqual(['Ana', 'Ana e Bruno', 'Ana, Bruno e Caio']);
	});
});

describe('"Avisos"', () => {
	it('shows under "Falta avisar" also who said that they cannot, when something changed for them', () => {
		const said = { situation: 'cannot', is_untold: true, email: null } as const;
		expect(FILTERS.filter(({ value }) => isIn(said, value)).map(({ value }) => value)).toEqual(['avisar', 'cannot', 'todos']);
	});

	it('says what became of each e-mail, and what HR can do', () => {
		const at = '2099-03-10T14:32:00-03:00';
		expect(emailLine({ state: 'queued', at: null, why: null })).toEqual({ text: 'E-mail na fila', isBad: false });
		expect(emailLine({ state: 'queued', at: null, why: 'refused' }).text).toContain('vamos tentar de novo');
		expect(emailLine({ state: 'sent', at, why: null })).toEqual({ text: 'E-mail enviado, 10/03 às 14:32', isBad: false });
		expect(emailLine({ state: 'unsure', at: null, why: null })).toEqual({ text: 'Não sabemos se o e-mail chegou. Confirme com a pessoa.', isBad: true });
		expect(emailLine({ state: 'failed', at: null, why: 'bad_address' })).toEqual({ text: 'O e-mail não foi enviado: o endereço não existe ou não recebe mensagens. Peça outro à pessoa.', isBad: true });
	});

	it('shows together everybody whose e-mail did not arrive, or may not have', () => {
		const told = { situation: 'no_answer', is_untold: false } as const;
		const states = ['queued', 'sent', 'unsure', 'failed'] as const;
		expect(states.filter((state) => isIn({ ...told, email: { state, at: null, why: null } }, 'sem_email'))).toEqual(['unsure', 'failed']);
	});
});

describe('what a person will read, when HR changed things before without telling them', () => {
	const WED = '2099-03-18';
	const THU = '2099-03-19';
	const at = (activity: string) => ({ activities: [activity], from: '08:00', to: '18:00', done: [] }) as unknown as AllocationDay;
	it('the same day twice: only the end of it, against what they were last told', () => {
		// She was told Projeto. Yesterday HR moved her to Final and told nobody. Now she goes to Segurança. "Final" would only confuse her.
		const person = { earlier_changes: [{ day: WED, before: at('Projeto'), now: at('Final') }], changes: [{ day: WED, before: at('Final'), now: at('Segurança') }] };
		expect(willRead(person)).toEqual([{ day: WED, before: at('Projeto'), now: at('Segurança'), isEarlier: false }]);
	});
	it('back to where she was told to be: nothing new to read', () => {
		expect(willRead({ earlier_changes: [{ day: WED, before: at('Projeto'), now: at('Final') }], changes: [{ day: WED, before: at('Final'), now: at('Projeto') }] })).toEqual([]);
	});
	it('another day from before goes along, marked, and the days are in order', () => {
		const read = willRead({ earlier_changes: [{ day: WED, before: null, now: at('Final') }], changes: [{ day: THU, before: null, now: at('Projeto') }] });
		expect(read.map(({ day, isEarlier }) => [day, isEarlier])).toEqual([[WED, true], [THU, false]]);
	});
});
