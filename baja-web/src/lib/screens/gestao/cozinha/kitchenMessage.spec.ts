/**
 * The message that HR sends to whoever cooks. A cook reads it on a phone, and
 * cannot open the page to check: what it leaves out is lost.
 */
import { describe, expect, it } from 'vitest';
import type { KitchenList } from './kitchen.ts';
import { kitchenMessage } from './kitchenMessage.ts';

const round = { event_name: 'Nacional de Teste', name: 'Etapa presencial' };
const count = (people: number, days: number[], no_day = 0) => ({ people, days, no_day });
/** 18 March: eight eat. 19 March: one. One person has no day yet. */
const list = (changes: Partial<KitchenList> = {}): KitchenList => ({
	days: ['2027-03-18', '2027-03-19'],
	everybody: count(9, [8, 1], 1),
	restrictions: [{ name: 'Alergia a amendoim', count: count(1, [1, 0]) }, { name: 'Vegana', count: count(3, [3, 0]) }],
	unnamed: count(2, [2, 0]),
	untold: count(0, [0, 0]),
	silent: count(1, [0, 0], 1),
	unconfirmed: 0,
	...changes
});
// 15:05 in London is 12:05 in São Paulo, where the event's clock is.
const message = (changes?: Partial<KitchenList>) => kitchenMessage(round, list(changes), '2027-03-17T15:05:00Z');

describe('the message for the kitchen', () => {
	it('reads like this', () => {
		// The whole text, so that whoever changes it sees what a cook will read.
		expect(message()).toBe(`Restrições alimentares
Nacional de Teste: Etapa presencial
Copiado em 17/03 às 12:05

qui., 18/03: 8 pessoas
- Alergia a amendoim: 1
- Vegana: 3
- Escreveu algo, ainda vamos conferir: 2

sex., 19/03: 1 pessoa
- Nenhuma restrição

Ainda sem dia definido: 1 pessoa
- Não respondeu: 1

Ainda não sabemos tudo. No evento inteiro:
- 2 pessoas escreveram algo que ainda vamos conferir
- 1 pessoa não respondeu

Quem tem duas restrições conta nas duas.`);
	});

	it('never says "no restrictions" on a day when somebody’s answer is still unknown', () => {
		// The dangerous mistake: an allergy that nobody read yet, and a cook who was told that there is none.
		const text = message({ restrictions: [], everybody: count(2, [2, 0]), unnamed: count(0, [0, 0]), untold: count(1, [1, 0]), silent: count(0, [0, 0]) });
		expect(text).not.toContain('Nenhuma restrição');
		expect(text).toContain('- Marcou “Outra” sem dizer qual: 1');
		expect(text).toContain('- 1 pessoa marcou “Outra” e não escreveu qual');
	});

	it('when everything is known, it does not say that something is missing', () => {
		const none = count(0, [0, 0]);
		const text = message({ everybody: count(9, [8, 1]), unnamed: none, silent: none });
		expect(text).not.toContain('Ainda não sabemos');
		expect(text).not.toContain('Ainda sem dia');
	});

	it('a day when nobody works is there too, and says so', () => {
		expect(message({ everybody: count(8, [8, 0]) })).toContain('sex., 19/03: nenhuma pessoa\n\n');
	});
});
