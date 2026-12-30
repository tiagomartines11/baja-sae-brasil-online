/*
 * Tests for teamView.ts: what a team reads about its place in line.
 *
 * A team decides by this whether there is still time to fix the car or
 * whether to run to the door. So it must never name a wrong place: when the
 * place is not known, it says that.
 */
import { describe, expect, it } from 'vitest';
import type { TeamNumber, TeamQueue } from '#lib/api/appClient.ts';
import type { QueueAnswer } from '#lib/api/types.ts';
import { endedText, isTeamUpToDate, numberView } from './teamView.ts';

const NOW = 1_000_000;
const own = (number: number, values: Partial<TeamNumber> = {}): TeamNumber => ({ number, status: 'waiting', seen: 1, until_ms: null, ...values });
const queue = (version: number, waiting: number[]): QueueAnswer => ({
	queue: {
		event: { id: '27BR', title: '', finished: false, test: false }, id: 1, name: 'ICTS', open: true, opens_at_ms: null, closes_at_ms: null,
		allows_swap: true, allows_multiple: false, calls_while_waiting: true, wait_seconds: 120
	},
	version, server_time_ms: NOW, called: null, at_door: [],
	waiting: waiting.map((number) => ({ number, car: 100 + number, team: null }))
});

describe('numberView', () => {
	it('counts the cars before', () => {
		expect(numberView(own(9), queue(5, [4, 6, 9, 12]), 5, NOW)).toMatchObject({ title: '3º da fila', detail: 'Faltam 2 carros antes de você.', isLast: false });
		expect(numberView(own(6), queue(5, [4, 6]), 5, NOW)).toMatchObject({ title: '2º da fila', detail: 'Falta 1 carro antes de você.', isLast: true });
	});

	it('says who is next', () => {
		expect(numberView(own(4), queue(5, [4, 6]), 5, NOW)).toMatchObject({ title: 'Você é o próximo' });
	});

	it('names no place while only the queue from before the press is known', () => {
		// They have just taken 12. The list that Cloudflare still hands out
		// (version 4) does not have it, and their own answer (version 5) does.
		expect(numberView(own(12), queue(4, [4, 6]), 5, NOW).detail).toBe('Vendo o seu lugar…');
		// Neither when it is there with another place than it will have.
		expect(numberView(own(6), queue(4, [4, 6]), 5, NOW).detail).toBe('Vendo o seu lugar…');
	});

	it('calls the team, with the time it has', () => {
		expect(numberView(own(4, { status: 'at_door', until_ms: NOW + 65_000 }), queue(5, []), 5, NOW)).toMatchObject({ title: 'É a sua vez!', detail: expect.stringContaining('1:05'), kind: 'door' });
	});

	it('does not say it is too late when the time ends, because the manager decides', () => {
		const view = numberView(own(4, { status: 'at_door', until_ms: NOW - 1 }), queue(5, []), 5, NOW);
		expect(view).toMatchObject({ title: 'Tempo esgotado', kind: 'late' });
		expect(view.detail).toContain('Venha já');
	});

	it('calls the team also in a queue without a time limit', () => {
		expect(numberView(own(4, { status: 'at_door' }), queue(5, []), 5, NOW)).toMatchObject({ title: 'É a sua vez!', kind: 'door' });
	});
});

describe('isTeamUpToDate (whether the page asks for its own numbers again)', () => {
	// The team of car 109, whose numbers were read at version 5.
	const team = (...numbers: TeamNumber[]): TeamQueue => ({
		queue: queue(5, []).queue, version: 5, server_time_ms: NOW, car: 109, team: 'Minuano', numbers, last_ended: null
	});
	const atDoor = (until_ms: number) => ({ ...queue(6, []), at_door: [{ number: 9, car: 109, team: null, called_at_ms: NOW, until_ms }] });

	it('does not ask when only other cars changed', () => {
		expect(isTeamUpToDate(team(own(9)), queue(8, [6, 9, 12]))).toBe(true);
		expect(isTeamUpToDate(team(), queue(8, [6, 12]))).toBe(true);
	});

	it('asks when the number was called, ended, or taken on another phone of the team', () => {
		expect(isTeamUpToDate(team(own(9)), atDoor(NOW))).toBe(false);
		expect(isTeamUpToDate(team(own(9)), queue(6, [12]))).toBe(false);
		expect(isTeamUpToDate(team(), queue(6, [9]))).toBe(false);
	});

	it('asks when it was called again, with another time to arrive', () => {
		expect(isTeamUpToDate(team(own(9, { status: 'at_door', until_ms: NOW })), atDoor(NOW))).toBe(true);
		expect(isTeamUpToDate(team(own(9, { status: 'at_door', until_ms: NOW })), atDoor(NOW + 1))).toBe(false);
	});

	it('believes its own answer more than an older one about the queue', () => {
		expect(isTeamUpToDate(team(own(9)), queue(4, []))).toBe(true);
	});
});

describe('endedText', () => {
	it.each([
		['attended', 'atendida'], ['absent', 'ninguém veio'], ['gave_up', 'desistiram'], ['cancelled', 'cancelada']
	] as const)('explains %s', (status, words) => {
		expect(endedText(own(4, { status }))).toContain(words);
	});

	it('has something for a team that never had a number', () => {
		expect(endedText(null)).toContain('ainda não têm senha');
	});
});
