import { describe, expect, it } from 'vitest';
import { defaultLine, earlierLine, changeLine, chooseRound, effectsOf, requestsLine, roundAddress, stepsOf, type RoundHead, type RoundOverview } from './rounds.ts';

const HEAD: RoundHead = { id: 7, name: 'Competição', event: 3, event_name: 'Nacional 2099', is_draft: false, kind: 'presenca', from: '2099-03-18', to: '2099-03-19', linked_event: '99BR', published_at: null };
const EMPTY: RoundOverview = {
	...HEAD, hours: null, limit: null, demand: { lines: 0, days: [{ day: '2099-03-18', people: 0 }, { day: '2099-03-19', people: 0 }] },
	requests: { count: 0, limit: null }, rules: { draft: null, published: null }, selection: null, missing: []
};
const step = (name: string, change: Partial<RoundOverview>) => stepsOf({ ...EMPTY, ...change }).find((s) => s.name === name);

describe('which round a page opens on', () => {
	const published = { ...HEAD, id: 8, published_at: '2099-01-20T10:00:00-03:00' };

	// The newest event is first in the list. Its reports are done, and the competition is what HR works on now.
	it('the newest that has no result yet', () => {
		expect(chooseRound([published, HEAD], null)?.id).toBe(7);
		expect(chooseRound([published], null)?.id).toBe(8);
	});
	// In October HR copies the event to have next year's ready. In the other pages they still work on this year's.
	it('not one that is still being set up, unless there is nothing else', () => {
		const next = { ...HEAD, id: 9, is_draft: true };
		expect(chooseRound([next, published, HEAD], null)?.id).toBe(7);
		expect(chooseRound([next, published], null)?.id).toBe(8);
		expect(chooseRound([next], null)?.id).toBe(9);
	});
	// An address somebody sent must never open another round without a word.
	it('the one in the address, or none', () => {
		expect(chooseRound([published, HEAD], '8')?.id).toBe(8);
		expect(chooseRound([published, HEAD], '99')).toBeUndefined();
	});
	it('has addresses with a number, and no name', () => expect(roundAddress('BAJA', 7, 'regras')).toBe('/gestao/voluntarios/selecao/regras?prog=BAJA&rodada=7'));
});

describe('where each step stands', () => {
	it('says what to fill in', () => {
		expect(step('Ajustes', {})?.text).toBe('Informe as horas de um dia normal e o limite de pessoas.');
		expect(step('Ajustes', { hours: { from: '08:00', to: '18:00' } })?.text).toBe('Informe o limite de pessoas.');
		expect(step('Ajustes', { hours: { from: '08:00', to: '18:00' }, limit: 160 })).toMatchObject({ flag: 'ok', text: 'Dia normal das 08:00 às 18:00. Até 160 pessoas.' });
	});
	// Whoever reads reports does it at home, in their own time.
	it('asks no hours of a round of reports', () => expect(step('Ajustes', { kind: 'entrega', limit: 45 })).toMatchObject({ flag: 'ok', text: 'Até 45 pessoas.' }));

	// 171 places on Thursday and room for 160 people: HR has to notice it here.
	it('compares the fullest day with the limit', () => {
		const demand = { lines: 9, days: [{ day: '2099-03-18', people: 152 }, { day: '2099-03-19', people: 171 }] };
		expect(step('Demanda', { demand, limit: 160 })).toMatchObject({ flag: 'warn', state: 'Acima do limite', text: '9 linhas. Dia mais cheio: qui., 19/03, com 171 lugares, 11 acima do limite.' });
		expect(step('Demanda', { demand, limit: 171 })?.flag).toBe('ok');
		expect(step('Demanda', { demand, limit: null })?.flag).toBe('ok');
	});

	// While a draft exists, every run uses it: it must never look as if the published one were all there is.
	it('shows a draft even when another version applies', () => {
		const draft = { number: 3, updated_at: '2099-01-14T10:20:00-03:00' };
		const published = { number: 2, published_at: '2099-01-10T09:00:00-03:00' };
		expect(step('Regras', { rules: { draft, published } })).toMatchObject({ state: 'Rascunho', text: 'Versão 3, de 14/01 às 10:20, ainda não publicada. Vale a versão 2.' });
		expect(step('Regras', { rules: { draft: null, published } })).toMatchObject({ state: 'Publicadas', flag: 'ok' });
	});
	it('says what a request of a head judge is worth', () => {
		expect(requestsLine(null, false)).toContain('vão dizer');
		expect(requestsLine(null, true)).toContain('não mudam nada');
		expect(requestsLine(1, true)).toContain('vale 1 pedido,');
		expect(requestsLine(5, true)).toContain('valem até 5 pedidos');
	});
});

// On an ordinary day HR looks at the whole event. In the middle of it, they need to know who is where now.
describe('where "Alocação" leads', () => {
	const published = '2099-01-20T10:00:00-03:00';
	const pageOn = (today: string, change: Partial<RoundOverview> = {}) => stepsOf({ ...EMPTY, published_at: published, ...change }, today).find(({ name }) => name === 'Alocação')?.page;
	it('during the event, to the day of today', () => {
		expect(pageOn('2099-03-18')).toBe('alocacao/dia');
		expect(pageOn('2099-03-19')).toBe('alocacao/dia');
		expect(pageOn('2099-03-18', { requests: null, rules: null })).toBe('alocacao/dia'); // also for who only reads
	});
	it('before and after it, to the map of all days', () => {
		expect(pageOn('2099-03-17')).toBe('alocacao');
		expect(pageOn('2099-03-20')).toBe('alocacao');
	});
	// Reports are read at home, and have no day. And before the result nobody is anywhere.
	it('never for reports, nor before the result', () => {
		expect(pageOn('2099-03-18', { kind: 'entrega' })).toBe('alocacao');
		expect(pageOn('2099-03-18', { published_at: null })).toBe('alocacao');
	});
});

// SAE's staff change nothing: the server sends them no requests and no rules, and no step may tell them to do something.
describe('the steps of who only reads', () => {
	const read = (change: Partial<RoundOverview>) => stepsOf({ ...EMPTY, requests: null, rules: null, ...change });
	it('has no settings, no requests and no rules', () => {
		expect(read({}).map(({ name }) => name)).toEqual(['Demanda', 'Seleção', 'Publicação', 'Alocação', 'Lista de espera', 'Pendências', 'Pessoas da rodada']);
	});
	it('says what each page shows, before and after the result', () => {
		const states = (published_at: string | null) => read({ published_at }).filter(({ page }) => ['alocacao', 'espera', 'pendencias'].includes(page)).map(({ state }) => state);
		expect(states(null)).toEqual(Array(3).fill('Depois da publicação'));
		expect(states('2099-01-20T10:00:00-03:00')).toEqual(Array(3).fill('Em uso'));
	});
});

describe('before a setting is saved', () => {
	it('says how many lines change, and that an approval stops counting', () => {
		expect(effectsOf({ lines_with_normal_hours: 12, has_approval: true }, 'hours')).toEqual(['Muda 12 linhas da demanda, que não têm horas próprias.', expect.stringContaining('deixa de valer')]);
		expect(effectsOf({ lines_with_normal_hours: 12, has_approval: false }, 'limit')).toEqual([]);
	});
	it('writes the history in words', () => {
		const change = { by: 'rh', at: '2099-01-14T10:20:00-03:00' };
		expect(changeLine({ ...change, field: 'horas', from: '08:00-18:00', to: '07:00-18:00' })).toBe('Horas de um dia normal: de 08:00 às 18:00 para 07:00 às 18:00');
		expect(changeLine({ ...change, field: 'limite_pessoas', from: null, to: '160' })).toBe('Limite de pessoas: 160');
	});
});

describe('the default activity of a day', () => {
	const enduro = { activity: 7, name: 'Enduro', limit: null };
	it('says which one, its limit and who is there', () => {
		expect(defaultLine({ current: null, people: 0 })).toBe('Nenhuma');
		expect(defaultLine({ current: enduro, people: 0 })).toBe('Enduro, sem máximo');
		expect(defaultLine({ current: { ...enduro, limit: 20 }, people: 12 })).toBe('Enduro, até 20 pessoas. 12 estão lá.');
	});
	it('says who stayed in the one of before, because a change moves nobody', () => {
		expect(earlierLine([])).toBeNull();
		expect(earlierLine([{ name: 'Motor', people: 3 }, { name: 'Final', people: 1 }])).toBe('Ainda em Motor: 3 pessoas; Final: 1 pessoa.');
	});
});
