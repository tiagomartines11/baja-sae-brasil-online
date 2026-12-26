/*
 * Tests for availability.ts: when somebody can work.
 *
 * The screen thinks in days ("Friday, except from 14:00 to 15:00") and the
 * API in periods. What a person saved and opens again must be what they had
 * touched, so most tests go there and back.
 */
import { describe, expect, it } from 'vitest';
import { availabilityProblem, describeDay, fromAvailability, newDay, toAvailability, type DayPlan } from './availability';

const DAYS = ['2027-03-18', '2027-03-19', '2027-03-20'];
const friday = (more: Partial<DayPlan> = {}): DayPlan => ({ ...newDay('2027-03-19'), ...more });

/** What the server stores: the periods with the exceptions already cut out of them. */
function asSaved(plans: DayPlan[]) {
	const { periodos, exceto = [] } = toAvailability(plans)!;
	return {
		periodos: periodos.flatMap(({ inicio, fim, nota }) => {
			let start = inicio;
			const pieces = [];
			for (const cut of exceto.filter((e) => e.inicio >= inicio && e.fim <= fim)) {
				if (cut.inicio > start) pieces.push({ inicio: start, fim: cut.inicio, nota });
				start = cut.fim;
			}
			if (start < fim) pieces.push({ inicio: start, fim, nota });
			return pieces;
		})
	};
}

describe('there and back', () => {
	it.each<[string, DayPlan]>([
		['a whole day', friday()],
		['only the morning', friday({ part: 'morning' })],
		['only the afternoon, with a note', friday({ part: 'afternoon', note: 'Chego de ônibus' })],
		['other hours', friday({ part: 'other', from: '09:30', to: '16:00' })],
		['until the end of the day, which a clock writes 00:00', friday({ part: 'other', from: '18:00', to: '00:00' })],
		['a day with an hour taken out', friday({ except: [{ from: '14:00', to: '15:00' }] })],
		['a day with two hours taken out', friday({ except: [{ from: '10:00', to: '11:00' }, { from: '14:00', to: '15:00' }], note: 'Aulas' })]
	])('%s', (_name, plan) => {
		expect(fromAvailability(asSaved([plan]), DAYS)).toEqual([plan]);
	});

	it('keeps the days apart when the server joined them in one period', () => {
		const joined = { periodos: [{ inicio: '2027-03-18 00:00:00', fim: '2027-03-20 12:00:00', nota: null }] };
		expect(fromAvailability(joined, DAYS)).toEqual([newDay('2027-03-18'), newDay('2027-03-19'), { ...newDay('2027-03-20'), part: 'morning' }]);
	});
});

describe('what goes to the server', () => {
	it('writes the end of a day as the start of the next', () => {
		expect(toAvailability([friday()])).toEqual({ periodos: [{ inicio: '2027-03-19 00:00', fim: '2027-03-20 00:00', nota: null }], exceto: [] });
	});

	it('has no answer while no day has its hours', () => {
		expect(toAvailability([])).toBeNull();
		expect(toAvailability([friday({ part: 'other', from: '09:00' })])).toBeNull();
	});
});

describe('availabilityProblem', () => {
	it('names the day that has no hours yet, or hours the wrong way round', () => {
		expect(availabilityProblem([friday({ part: 'other', from: '09:00' })])).toContain('19/03');
		expect(availabilityProblem([friday({ part: 'other', from: '16:00', to: '09:00' })])).toContain('19/03');
	});

	it('ignores an exception opened and left blank, but not one half filled in', () => {
		expect(availabilityProblem([friday({ except: [{ from: '', to: '' }] })])).toBeNull();
		expect(availabilityProblem([friday({ except: [{ from: '14:00', to: '' }] })])).toContain('não pode');
	});
});

it('describes a day in words', () => {
	expect(describeDay(friday({ except: [{ from: '14:00', to: '15:00' }], note: 'Aula' }))).toBe('sex., 19/03: dia todo, menos das 14:00 às 15:00 (Aula)');
});
