import { describe, expect, it } from 'vitest';
import { areaValue, dayBars, isWantedLess, missingSince, ranWords, reasonGroups, totalsOf, whyWords, type RunOverview } from './overview.ts';

const day = (change: Partial<RunOverview['days'][number]>) => ({ day: '2099-03-18', could_come: 20, placed: 10, default: 0, asked: 10, missing: 0, ...change });

describe('the totals of a run', () => {
	// HR reads first how many people have a place, and how many the round takes.
	it('has the four results in the order HR reads them', () => {
		const totals = totalsOf({ counts: { selecionado: 42, lista_de_espera: 7, nao_elegivel: 3, decidir: 0 }, limit: 60 });
		expect(totals.map(({ name, people, note }) => `${name}: ${people} ${note}`.trim())).toEqual(['Com lugar: 42 de até 60', 'Lista de espera: 7', 'Não elegíveis: 3', 'Precisa de decisão: 0']);
	});
	// Old runs may not know who pressed the button.
	it('says when it ran, and who ran it if that is known', () => {
		expect(ranWords({ at: '2099-01-14T10:20:00-03:00', by: 'rh_teste' })).toBe('Rodou em 14/01 às 10:20, por rh_teste.');
		expect(ranWords({ at: null, by: null })).toBe('Rodou.');
	});
});

describe('whether each day could be filled', () => {
	// The same scale for all days: a long bar on Friday is more people than a short one on Thursday.
	it('draws every day on one scale', () => {
		const [thursday, friday] = dayBars([day({ could_come: 20, placed: 10, asked: 10 }), day({ could_come: 40, placed: 10, asked: 10 })]);
		expect(thursday.bars.map(({ percent }) => percent)).toEqual([50, 25, 25]);
		expect(friday.bars[0].percent).toBe(100);
	});
	it('a full day, and a day on which nobody was needed', () => {
		expect(dayBars([day({})])[0]).toMatchObject({ answer: 'Encheu', isShort: false });
		expect(dayBars([day({ asked: 0, placed: 0 })])[0]).toMatchObject({ answer: 'Nada pedido neste dia', isShort: false });
	});
	// Two different problems. With too few people HR has to invite more. With enough of them, a rule or a rank is in the way.
	it('tells too few people from people who did not fit', () => {
		expect(dayBars([day({ could_come: 6, asked: 10, missing: 4 })])[0].answer).toBe('Sobraram 4 vagas: menos gente que vagas');
		expect(dayBars([day({ could_come: 20, asked: 10, missing: 1 })])[0].answer).toBe('Sobrou 1 vaga, com gente que podia vir');
	});
	it('says apart who is on the default activity of the day', () => {
		expect([0, 1, 5].map((people) => dayBars([day({ default: people })])[0].besides)).toEqual(['', 'Mais 1 pessoa no lugar padrão do dia', 'Mais 5 pessoas no lugar padrão do dia']);
		expect(dayBars([day({ default: 5 })])[0].bars[1]).toMatchObject({ name: 'Colocados', people: 10 });
	});
	// A new event, before anybody signed up: no division by zero.
	it('nobody at all', () => expect(dayBars([day({ could_come: 0, placed: 0, asked: 0 })])[0].bars.map(({ percent }) => percent)).toEqual([0, 0, 0]));
});

describe('what people asked for, against what is needed', () => {
	const area = { id: 1, name: 'Projeto', order: 0, asked_for_it: 5, first_choice: 2, needs: 8, day: '2099-03-18' };
	it('sorts by each column', () => expect(['name', 'asked', 'first', 'needs'].map((column) => areaValue(area, column))).toEqual(['Projeto', 5, 2, 8]));
	it('marks an area that fewer people want than it needs', () => {
		expect(isWantedLess(area)).toBe(true);
		expect(isWantedLess({ asked_for_it: 8, needs: 8 })).toBe(false);
	});
});

describe('why somebody got no place', () => {
	// The commonest reason first: that is the one HR can do something about.
	it('puts the reasons under what became of the people', () => {
		const groups = reasonGroups([
			{ result: 'nao_elegivel', reason: 'vinculo', people: 1 },
			{ result: 'lista_de_espera', reason: 'dias', people: 2 },
			{ result: 'lista_de_espera', reason: 'ocupados', people: 9 }
		]);
		expect(groups.map(({ name, people }) => [name, people])).toEqual([['Lista de espera', 11], ['Não elegível', 1]]);
		expect(groups[0].reasons.map(({ people }) => people)).toEqual([9, 2]);
	});
	// A run from before this page existed: it kept no code, and the page does not guess one.
	it('says when a reason was not kept', () => expect(whyWords(null)).toBe('Motivo não registrado'));
});

describe('since the run before', () => {
	it('compares the open places', () => {
		expect(missingSince(9, 4)).toEqual({ text: '9 antes, 4 agora', change: '5 a menos' });
		expect(missingSince(4, 6).change).toBe('2 a mais');
		expect(missingSince(4, 4).change).toBe('igual');
	});
});
