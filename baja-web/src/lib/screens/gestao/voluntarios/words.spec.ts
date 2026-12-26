import { describe, expect, it } from 'vitest';
import { historyLine, ranksOf, standingLine, teamLine, type RegistrationItem } from './words.ts';

// The lines HR reads about a person. A wrong word here could decide against
// somebody, so the unusual cases are the ones tested.

describe('what somebody did', () => {
	const worked = { year: 2026, day: null, event: 'Nacional', activity: 'Projeto', certainty: 'confirmado', result: 'presente' } as const;

	it('says how sure we are', () => {
		expect(historyLine(worked)).toBe('2026, Nacional: Projeto (confirmado)');
		expect(historyLine({ ...worked, certainty: 'declarado', result: null })).toBe('2026, Nacional: Projeto (a pessoa contou)');
	});
	it('says when they did not come: that is not experience', () => {
		expect(historyLine({ ...worked, day: '2026-03-20', result: 'ausente' })).toBe('2026, Nacional, 20/03/2026: Projeto (confirmado, ausente)');
	});
	it('says that the event is not known, instead of leaving a hole', () => {
		expect(historyLine({ ...worked, event: null })).toBe('2026, evento não informado: Projeto (confirmado)');
	});
});

it('a tie to a team without an end is a tie today', () => {
	const tie = { kind: 'Orientador', team: 'Equipe Inventada', school: null, from: '2020-01-01', to: null };
	expect(teamLine(tie)).toBe('Orientador, Equipe Inventada, 2020 a hoje');
	expect(teamLine({ ...tie, from: null })).toBe('Orientador, Equipe Inventada');
});

it('a standing says since when and until when', () => {
	expect(standingLine({ state: 'regular', since: null, until: null, has_reason: false })).toBe('Regular');
	expect(standingLine({ state: 'suspenso', since: '2026-05-01', until: '2027-05-01', has_reason: true })).toBe('Suspenso, desde 01/05/2026, até 01/05/2027');
});

it('before approving many, how many get each rank: the one they have, or else the one suggested', () => {
	const item = (rank: string | null, suggested: string | null) =>
		({ rank: rank && { code: rank, name: rank }, suggested_rank: suggested && { id: 1, code: suggested, name: suggested } }) as RegistrationItem;
	expect(ranksOf([item(null, 'Assessor'), item('Juiz', 'Assessor'), item(null, 'Assessor')])).toEqual(['Assessor: 2 pessoas', 'Juiz: 1 pessoa']);
});
