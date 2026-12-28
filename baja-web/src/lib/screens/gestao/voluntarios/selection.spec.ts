import { beforeEach, describe, expect, it, vi } from 'vitest';
import { session } from '#lib/session/session.svelte.ts';
import { approvalLine, countsOf, defaultDayLine, fitsLine, gapLine, gapsLine, hasWhoFits, outcomeOf, placeLine, standingOf, wayOut, whoFits, whyLine, whyNotApprove, type Candidate, type SelectionRun } from './selection.ts';
import { SelectionList } from './selectionList.svelte.ts';

// The selection of a round: 160 places, three people of its list, and what HR
// reads about them. The server is replaced by answers written in each test.

const RUN = {
	id: 5, state: 'proposta', mark: 'a', at: '2099-01-14T10:20:00-03:00', by: 'rh', rules: { number: 3, is_published: true },
	counts: { selecionado: 160, lista_de_espera: 118, nao_elegivel: 8, decidir: 0 }, limit: 160, newcomers: { places: 0, taken: 0 }, gaps: [], default_days: [],
	approvals: [], approvals_needed: 2, approved_at: null, approved_by_me: false, out_of_date: [], days: [], activities: [], priorities: [], eligibility: []
} as SelectionRun;
const person = (id: number, name: string, change: Partial<Candidate> = {}) =>
	({ id, name, result: 'lista_de_espera', position: id, is_newcomer: false, reason: '', blocks: [], registration: id, places: [], decision: null, mark: `lista_de_espera:nobody`, ...change }) as Candidate;

describe('approving', () => {
	it('says the first thing that is in the way', () => {
		const why = (change: Partial<SelectionRun>, mayDecide = true) => whyNotApprove({ ...RUN, ...change }, mayDecide);
		expect(why({})).toBeNull();
		expect(why({}, false)).toBe('Quem aprova é o RH de voluntários.');
		expect(why({ counts: { ...RUN.counts, decidir: 1 }, out_of_date: ['A demanda mudou.'] })).toBe('Falta decidir sobre 1 pessoa.');
		expect(why({ rules: { number: 3, is_published: false } })).toBe('Publique as regras e rode de novo.');
		expect(why({ out_of_date: ['A demanda mudou.'] })).toBe('Rode de novo antes de aprovar.');
		expect(why({ approved_by_me: true })).toBe('Você já aprovou. Falta outra pessoa.');
	});

	// Somebody approved, and then the demand changed: "1 of 2" would be a lie.
	it('does not count an approval of another result', () => {
		const approval = { by: 'rh', at: RUN.at, counts: true };
		expect(approvalLine({ ...RUN, approvals: [approval] })).toBe('1 de 2 aprovações');
		expect(approvalLine({ ...RUN, approvals: [{ ...approval, counts: false }] })).toBe('0 de 2 aprovações: o resultado mudou depois');
	});
});

describe('what a line says', () => {
	it('the places nobody fills', () => {
		const gap = { line: 1, day: '2099-03-20', activities: ['Projeto'], people: 10, missing: 1, fit: [], fit_total: 0 };
		expect(gapsLine([])).toBe('Todas preenchidas');
		expect(gapsLine([gap])).toBe('Falta 1 pessoa, em 1 linha');
		expect(gapsLine([gap, { ...gap, line: 2, missing: 2 }])).toBe('Faltam 3 pessoas, em 2 linhas');
	});
	// The limit can leave a place of the demand empty while somebody waiting fits it. HR should not have to find that out alone.
	it('an empty place, and who on the waitlist fits it', () => {
		const gap = { line: 1, day: '2099-03-20', activities: ['Motor'], people: 2, missing: 1, fit: [], fit_total: 0 };
		const fit = ['Eva', 'Fábio', 'Gil', 'Hugo', 'Iara', 'João'].map((name, index) => ({ name, position: index + 4 }));
		const taken = { ...gap, line: 2, fit: fit.slice(0, 1), fit_total: 1 };
		expect(gapLine(gap)).toMatch(/20\/03, Motor: falta 1 de 2$/);
		expect([fitsLine([]), fitsLine([gap])]).toEqual(['Nenhum lugar específico ficou vazio.', 'Ninguém da lista de espera cabe nos lugares vazios.']);
		expect([hasWhoFits([gap]), hasWhoFits([gap, taken])]).toEqual([false, true]);
		expect(fitsLine([gap, taken])).toBe('Um lugar específico ficou vazio, e há quem caiba na lista de espera.');
		expect(fitsLine([taken, { ...taken, line: 3 }])).toContain('em 2 linhas da demanda');
		expect(whoFits(gap)).toBe('Ninguém da lista de espera cabe aqui.');
		expect(whoFits(taken)).toBe('Cabe: Eva (4º da espera).');
		// The server names at most 20, and here five are enough: the rest is a number.
		expect(whoFits({ ...gap, fit, fit_total: 31 })).toMatch(/^Cabem: Eva .*Iara \(8º da espera\) e mais 26\.$/);
	});
	it('the default activity of a day, apart from the demand', () => {
		expect(placeLine({ line: 1, day: '2099-03-22', activities: ['Enduro'], is_default: true })).toMatch(/Enduro \(padrão do dia\)$/);
		expect(placeLine({ line: 1, day: null, activities: ['Projeto', 'Final'], is_default: false })).toBe('Projeto ou Final');
		expect(defaultDayLine({ day: '2099-03-22', activity: 'Enduro', limit: null, people: 1 })).toMatch(/: Enduro, 1 pessoa$/);
		expect(defaultDayLine({ day: '2099-03-22', activity: 'Enduro', limit: 20, people: 12 })).toMatch(/12 pessoas de no máximo 20$/);
	});
	it('the place on the waitlist, or what the person was before a decision', () => {
		expect(standingOf(person(3, 'Ana'), undefined)).toBe('3º da espera');
		expect(standingOf(person(3, 'Ana'), 'selecionado')).toBe('Antes: selecionado');
		expect(standingOf(person(3, 'Ana'), 'lista_de_espera')).toBe('3º da espera');
	});
	it('the reason, without repeating the places and the decision', () => {
		const decision = { kind: 'espera', reason: 'Sem tempo', by: 'rh', at: RUN.at } as const;
		expect(whyLine({ reason: 'Prioridade 1, Comitê. Lugares: 20/03: Projeto; 21/03: Enduro.', decision: null })).toBe('Prioridade 1, Comitê.');
		expect(whyLine({ reason: 'Decisão de uma pessoa do RH: Sem tempo. Lugar 3 na lista de espera.', decision })).toBe('');
		// "Deixar concorrer": the decision does not say how the person got the place.
		expect(whyLine({ reason: 'Prioridade 1, Comitê.', decision: { ...decision, kind: 'concorrer' } })).toBe('Prioridade 1, Comitê.');
	});
	it('where to solve what is missing, only for whom it matters', () => {
		expect(wayOut(person(1, 'Ana', { result: 'decidir', blocks: ['cadastro', 'relacao'] }))).toBe('Avaliar o vínculo');
		expect(wayOut(person(1, 'Ana', { result: 'decidir', blocks: ['formatura'] }))).toBe('Abrir o cadastro');
		expect(wayOut(person(1, 'Ana', { result: 'nao_elegivel', blocks: ['regra'] }))).toBeNull();
		expect(wayOut(person(1, 'Ana', { result: 'decidir', blocks: ['formatura'], registration: null }))).toBeNull();
	});
	it('whoever signed up late is counted with those who wait', () => {
		expect(countsOf({ selected: 160, waitlist: 118, not_eligible: 8, refused: 0, no_result: 2 })).toEqual([
			{ name: 'Selecionados', count: 160, note: '' },
			{ name: 'Lista de espera', count: 120, note: '2 se inscreveram depois da seleção e vão para a espera' },
			{ name: 'Não elegíveis', count: 8, note: '' }
		]);
	});
});

describe('deciding', () => {
	const send = vi.spyOn(session, 'send');
	beforeEach(() => void send.mockReset());

	// HR gives Bia a place, and that takes it from Ana. Both rows say so where
	// they are, and the next decision about Ana goes with her new mark.
	it('writes in the rows and leaves them in place', async () => {
		send.mockResolvedValueOnce({ items: [person(1, 'Ana', { result: 'selecionado', mark: 'selecionado:nobody' }), person(2, 'Bia'), person(3, 'Caio')], total: 3, page: 1, pages: 1 });
		const list = new SelectionList('BAJA', 7, RUN);
		let told: SelectionRun | null = null;
		list.onchanged = (run) => (told = run);
		await list.load();
		list.mark(2, true);
		expect(list.markedPeople.map(({ name }) => name)).toEqual(['Bia']);

		const now = { position: null, is_newcomer: false, reason: 'Decisão do RH.', places: [], decision: null };
		send.mockResolvedValueOnce({
			selection: { ...RUN, mark: 'b' },
			changed: [{ id: 1, name: 'Ana', from: 'selecionado', to: 'lista_de_espera' }, { id: 2, name: 'Bia', from: 'lista_de_espera', to: 'selecionado' }],
			people: [{ ...now, id: 1, result: 'lista_de_espera', mark: 'lista_de_espera:nobody' }, { ...now, id: 2, result: 'selecionado', mark: 'selecionado:9' }]
		});
		await list.decide(list.markedPeople, 'selecionar', 'Combinado', null);
		expect(send.mock.calls[1]).toEqual([
			'POST', '/manage/volunteers/round/selection/decide?prog=BAJA',
			{ round: 7, selection: 5, people: [{ id: 2, mark: 'lista_de_espera:nobody' }], decision: 'selecionar', reason: 'Combinado', rule: null }
		]);
		expect(list.current?.items.map(({ name, result, mark }) => [name, result, mark])).toEqual([['Ana', 'lista_de_espera', 'lista_de_espera:nobody'], ['Bia', 'selecionado', 'selecionado:9'], ['Caio', 'lista_de_espera', 'lista_de_espera:nobody']]);
		expect(list.before).toEqual({ 1: 'selecionado', 2: 'lista_de_espera' });
		expect([list.outcome, list.others.map(({ name }) => name), list.marked, told]).toEqual(['Guardado. Isso mudou o resultado de mais 1 pessoa.', ['Ana'], [], { ...RUN, mark: 'b' }]);
	});

	it('says when nobody else was touched', () => expect(outcomeOf([{ id: 1 }], [{ id: 1, name: 'Ana', from: 'decidir', to: 'selecionado' }]).others).toEqual([]));

	it('opens on whoever needs a decision, or on who has a place', () => {
		expect(new SelectionList('BAJA', 7, RUN).filters.result).toBe('selecionado');
		expect(new SelectionList('BAJA', 7, { ...RUN, counts: { ...RUN.counts, decidir: 2 } }).filters.result).toBe('decidir');
	});
});
