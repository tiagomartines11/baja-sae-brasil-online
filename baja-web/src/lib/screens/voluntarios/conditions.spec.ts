/*
 * Tests for conditions.ts: which questions are shown.
 *
 * The cases are in a file shared with the server's own test, because the
 * server decides the same thing again when the form is sent. If the two
 * disagreed, somebody could be asked for an answer they cannot see.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { HIDDEN_ANSWER, holds, type Condition } from './conditions';

interface Case {
	name: string;
	condition: Condition;
	/** Question code to [type, answer]. */
	answers: Record<string, [string, unknown]>;
	shown: boolean;
}

const { cases } = JSON.parse(readFileSync(new URL('../../../../../baja-php/tests/fixtures/so-se.json', import.meta.url), 'utf8')) as { cases: Case[] };

describe('holds, with the cases shared with the server', () => {
	it.each(cases)('$name', ({ condition, answers, shown }) => {
		expect(holds(condition, (code) => answers[code]?.[1] ?? null)).toBe(shown);
	});
});

describe('holds, when the answer is saved but never shown to the page', () => {
	const hidden = () => HIDDEN_ANSWER;

	it('knows that there is an answer', () => {
		expect(holds({ pergunta: 'restricao', respondida: true }, hidden)).toBe(true);
	});

	it('says it does not know, instead of guessing, when it depends on which answer', () => {
		expect(holds({ pergunta: 'restricao', um_de: ['outra'] }, hidden)).toBeNull();
	});

	it('still decides when another part is enough', () => {
		const other = { pergunta: 'x', igual: true };
		const answer = (code: string) => (code === 'x' ? true : HIDDEN_ANSWER);
		expect(holds({ qualquer: [other, { pergunta: 'restricao', um_de: ['outra'] }] }, answer)).toBe(true);
		expect(holds({ todas: [other, { pergunta: 'restricao', um_de: ['outra'] }] }, answer)).toBeNull();
	});
});
